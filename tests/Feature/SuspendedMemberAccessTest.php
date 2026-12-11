<?php

namespace Tests\Feature;

use App\Models\Item;
use App\Models\Location;
use App\Models\TrustRelationship;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Issue #236: a member suspended at a location must not be able to read its data,
 * directly or through the location's trust relationships.
 *
 * Setup: Jo is an inventory manager at Team Alpha and has been suspended there.
 * Alpha trusts Beta and may browse Beta's inventory.
 */
class SuspendedMemberAccessTest extends TestCase
{
    use RefreshDatabase;

    private User $jo;

    private Location $alpha;

    private Location $beta;

    private Item $alphaItem;

    protected function setUp(): void
    {
        parent::setUp();

        $this->alpha = Location::factory()->create(['name' => 'Team Alpha']);
        $this->beta = Location::factory()->create(['name' => 'Team Beta']);

        $this->jo = User::factory()->create();
        $this->alpha->addUser($this->jo, 'inventory_manager');

        TrustRelationship::create([
            'requester_location_id' => $this->alpha->id,
            'requested_location_id' => $this->beta->id,
            'status' => 'approved',
            'balance' => 0,
            'requested_allow_inventory_browsing' => true,
        ]);

        $this->alphaItem = $this->alpha->items()->create([
            'name' => 'Alpha Widget',
            'sku' => 'ALPHA-001',
            'quantity_on_hand' => 10,
            'consumable' => false,
        ]);
        $this->beta->items()->create([
            'name' => 'Beta Widget',
            'sku' => 'BETA-001',
            'quantity_on_hand' => 5,
            'consumable' => false,
        ]);
    }

    private function suspendJo(): void
    {
        $this->alpha->suspendUser($this->jo, User::factory()->create(['is_admin' => true]));
    }

    public static function locationPages(): array
    {
        return [
            'location overview' => ['locations.show'],
            'item list' => ['locations.items.index'],
            'item detail' => ['locations.items.show'],
            'members' => ['locations.users.index'],
            'categories' => ['locations.categories.index'],
            'checkouts' => ['locations.checkouts.index'],
            'robots' => ['locations.robots.index'],
            'vendors' => ['locations.vendors.index'],
        ];
    }

    private function urlFor(string $routeName): string
    {
        return $routeName === 'locations.items.show'
            ? route($routeName, [$this->alpha, $this->alphaItem])
            : route($routeName, $this->alpha);
    }

    #[DataProvider('locationPages')]
    public function test_suspended_member_is_turned_away_from_location_pages(string $routeName): void
    {
        $this->suspendJo();

        $response = $this->actingAs($this->jo)->get($this->urlFor($routeName));

        $response->assertRedirect(route('dashboard'));
        $response->assertSessionHas('error', fn (string $message) => str_contains($message, 'suspended'));
    }

    #[DataProvider('locationPages')]
    public function test_active_member_can_open_location_pages(string $routeName): void
    {
        $this->actingAs($this->jo)->get($this->urlFor($routeName))->assertOk();
    }

    public function test_suspended_member_gets_403_on_json_requests(): void
    {
        $this->suspendJo();

        $this->actingAs($this->jo)
            ->getJson(route('locations.items.index', $this->alpha))
            ->assertForbidden()
            ->assertJson(['message' => 'Your access to this location has been suspended.']);
    }

    public function test_suspended_member_cannot_browse_trusted_inventory_through_the_location(): void
    {
        $this->actingAs($this->jo)->get(route('trusted-inventory.index', $this->beta))->assertOk();

        $this->suspendJo();

        $this->actingAs($this->jo)->get(route('trusted-inventory.index', $this->beta))->assertForbidden();
    }

    public function test_global_search_skips_locations_where_member_is_suspended(): void
    {
        $this->actingAs($this->jo)
            ->getJson(route('search.items', ['query' => 'Widget']))
            ->assertOk()
            ->assertJsonCount(2, 'results');

        $this->suspendJo();

        $this->actingAs($this->jo)
            ->getJson(route('search.items', ['query' => 'Widget']))
            ->assertOk()
            ->assertJsonCount(0, 'results');
    }

    public function test_dashboard_and_shared_props_leave_out_the_suspended_location(): void
    {
        $this->suspendJo();

        $this->actingAs($this->jo)->get(route('dashboard'))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->component('Dashboard')
                ->where('stats.total_locations', 0)
                ->where('stats.total_items', 0)
                ->has('dashboardLocations', 0)
                ->has('locations', 0)
                ->has('trustedLocations', 0)
            );
    }

    public function test_suspension_at_one_location_does_not_affect_another(): void
    {
        $this->beta->addUser($this->jo, 'member');
        $this->suspendJo();

        $this->actingAs($this->jo)->get(route('locations.items.index', $this->beta))->assertOk();
        $this->actingAs($this->jo)->get(route('locations.items.index', $this->alpha))->assertRedirect(route('dashboard'));
    }

    public function test_access_returns_when_member_is_unsuspended(): void
    {
        $this->suspendJo();
        $this->alpha->unsuspendUser($this->jo);

        $this->actingAs($this->jo)->get(route('locations.items.index', $this->alpha))->assertOk();
        $this->actingAs($this->jo)->get(route('trusted-inventory.index', $this->beta))->assertOk();
    }

    public function test_global_admin_is_not_affected_by_suspension_rules(): void
    {
        $admin = User::factory()->create(['is_admin' => true]);

        $this->actingAs($admin)->get(route('locations.items.index', $this->alpha))->assertOk();
    }

    /**
     * Review on #331: suspension at the browsed location must not block browsing it through
     * another location where the member is active and which may browse it.
     */
    public function test_member_suspended_at_target_can_still_browse_it_through_active_location(): void
    {
        $this->beta->addUser($this->jo, 'member');
        $this->beta->suspendUser($this->jo, User::factory()->create(['is_admin' => true]));

        // Beta's own pages stay closed...
        $this->actingAs($this->jo)->get(route('locations.items.index', $this->beta))->assertRedirect(route('dashboard'));

        // ...but Alpha's trust relationship still lets Jo browse Beta, like any Alpha manager.
        $this->actingAs($this->jo)->get(route('trusted-inventory.index', $this->beta))->assertOk();

        $this->actingAs($this->jo)
            ->getJson(route('search.items', ['query' => 'Widget']))
            ->assertOk()
            ->assertJsonCount(2, 'results');

        $this->actingAs($this->jo)->get(route('dashboard'))
            ->assertInertia(fn ($page) => $page
                ->has('trustedLocations', 1)
                ->where('trustedLocations.0.id', $this->beta->id)
            );
    }

    public function test_locations_list_shows_suspended_location_locked_and_last(): void
    {
        $this->beta->addUser($this->jo, 'member');
        $this->suspendJo();

        $this->actingAs($this->jo)->get(route('locations.index'))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->component('Locations/Index')
                ->has('userLocations', 2)
                ->where('userLocations.0.id', $this->beta->id)
                ->where('userLocations.0.suspended', false)
                ->where('userLocations.0.role', 'member')
                ->where('userLocations.1.id', $this->alpha->id)
                ->where('userLocations.1.name', 'Team Alpha')
                ->where('userLocations.1.suspended', true)
                ->where('userLocations.1.role', null)
                ->where('userLocations.1.users_count', null)
                ->where('userLocations.1.description', null)
            );
    }
}
