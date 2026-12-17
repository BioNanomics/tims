<?php

namespace Tests\Feature;

use App\Models\Location;
use App\Models\TrustRelationship;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Log;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class RefineryTrustRelationshipTest extends TestCase
{
    use RefreshDatabase;

    private Location $refinery;

    protected function setUp(): void
    {
        parent::setUp();

        $this->refinery = Location::factory()->create(['name' => 'The REFINERY']);
        config(['tims.refinery_location_id' => $this->refinery->id]);
    }

    /**
     * Create a location through the controller, as a team admin would.
     */
    private function createTeam(User $creator, string $name = 'Team 1234'): Location
    {
        $this->actingAs($creator)
            ->post(route('locations.store'), ['name' => $name])
            ->assertRedirect();

        return Location::where('name', $name)->firstOrFail();
    }

    private function refineryRelationshipFor(Location $team): TrustRelationship
    {
        return TrustRelationship::betweenLocations($team, $this->refinery)->firstOrFail();
    }

    public function test_creating_a_location_creates_one_active_refinery_relationship_with_the_defaults(): void
    {
        $creator = User::factory()->create();

        $team = $this->createTeam($creator);

        $this->assertSame(1, TrustRelationship::betweenLocations($team, $this->refinery)->count());

        $relationship = $this->refineryRelationshipFor($team);
        $this->assertSame($team->id, $relationship->requester_location_id);
        $this->assertSame($this->refinery->id, $relationship->requested_location_id);
        $this->assertTrue(TrustRelationship::active()->whereKey($relationship->id)->exists());
        $this->assertTrue($relationship->isRefineryRelationship());

        // Charge setting: always, on both sides.
        $this->assertSame('always', $relationship->getChargeSettingForSender($team->id));
        $this->assertSame('always', $relationship->getChargeSettingForSender($this->refinery->id));

        // Auto-approve incoming transfers: off on both sides.
        $this->assertFalse($relationship->requester_auto_approve_incoming);
        $this->assertFalse($relationship->requested_auto_approve_incoming);

        // Teams can browse The REFINERY; The REFINERY can't browse teams.
        $this->assertTrue($relationship->getAllowInventoryBrowsingForLocation($this->refinery->id));
        $this->assertFalse($relationship->getAllowInventoryBrowsingForLocation($team->id));

        $this->assertDatabaseHas('trust_relationship_transactions', [
            'trust_relationship_id' => $relationship->id,
            'type' => 'audit',
            'performed_by_user_id' => $creator->id,
            'performed_by_location_id' => $team->id,
        ]);
    }

    public function test_neither_side_admin_can_revoke_the_refinery_relationship(): void
    {
        $teamAdmin = User::factory()->create();
        $team = $this->createTeam($teamAdmin);
        $relationship = $this->refineryRelationshipFor($team);

        $refineryAdmin = User::factory()->create();
        $this->refinery->addUser($refineryAdmin, 'admin');

        $this->actingAs($teamAdmin)
            ->delete(route('locations.trust-relationships.destroy', [$team, $relationship]))
            ->assertForbidden();

        $this->actingAs($refineryAdmin)
            ->delete(route('locations.trust-relationships.destroy', [$this->refinery, $relationship]))
            ->assertForbidden();

        $relationship->refresh();
        $this->assertSame('approved', $relationship->status);
        $this->assertNull($relationship->revoked_at);
    }

    public function test_a_global_admin_can_revoke_the_refinery_relationship(): void
    {
        $team = $this->createTeam(User::factory()->create());
        $relationship = $this->refineryRelationshipFor($team);

        $globalAdmin = User::factory()->create(['is_admin' => true]);

        $this->actingAs($globalAdmin)
            ->delete(route('locations.trust-relationships.destroy', [$team, $relationship]))
            ->assertRedirect();

        $this->assertSame('revoked', $relationship->fresh()->status);
    }

    public function test_other_trust_relationships_can_still_be_revoked(): void
    {
        $admin = User::factory()->create();
        $team = $this->createTeam($admin);
        $other = Location::factory()->create();

        $relationship = TrustRelationship::create([
            'requester_location_id' => $team->id,
            'requested_location_id' => $other->id,
            'status' => 'approved',
            'responded_at' => now(),
        ]);

        $this->assertFalse($relationship->isRefineryRelationship());

        $this->actingAs($admin)
            ->delete(route('locations.trust-relationships.destroy', [$team, $relationship]))
            ->assertRedirect();

        $this->assertSame('revoked', $relationship->fresh()->status);
    }

    public function test_team_can_browse_the_refinery_but_the_refinery_cannot_browse_the_team(): void
    {
        $teamAdmin = User::factory()->create();
        $team = $this->createTeam($teamAdmin);

        $refineryAdmin = User::factory()->create();
        $this->refinery->addUser($refineryAdmin, 'admin');

        $this->actingAs($teamAdmin)
            ->get(route('trusted-inventory.index', $this->refinery))
            ->assertOk();

        $this->actingAs($refineryAdmin)
            ->get(route('trusted-inventory.index', $team))
            ->assertForbidden();
    }

    public function test_trust_pages_mark_the_refinery_relationship_and_hide_revoke(): void
    {
        $teamAdmin = User::factory()->create();
        $team = $this->createTeam($teamAdmin);
        $relationship = $this->refineryRelationshipFor($team);

        $this->actingAs($teamAdmin)
            ->get(route('locations.trust-relationships.index', $team))
            ->assertInertia(fn (Assert $page) => $page
                ->where('relationships.0.id', $relationship->id)
                ->where('relationships.0.is_refinery', true));

        $this->actingAs($teamAdmin)
            ->get(route('locations.trust-relationships.show', [$team, $relationship]))
            ->assertInertia(fn (Assert $page) => $page
                ->where('isRefineryRelationship', true)
                ->where('can.manageTrustRelationshipLifecycle', true)
                ->where('can.revoke', false));
    }

    public function test_the_refinery_gets_no_relationship_with_itself(): void
    {
        $this->assertNull(app(\App\Services\RefineryTrustService::class)->connect($this->refinery));

        $this->assertSame(0, TrustRelationship::betweenLocations($this->refinery, $this->refinery)->count());
    }

    public function test_location_creation_still_works_and_warns_when_the_refinery_is_not_configured(): void
    {
        config(['tims.refinery_location_id' => null]);
        Log::spy();

        $team = $this->createTeam(User::factory()->create());

        $this->assertSame(0, TrustRelationship::betweenLocations($team, $this->refinery)->count());
        Log::shouldHaveReceived('warning')
            ->withArgs(fn (string $message) => str_contains($message, 'TIMS_REFINERY_LOCATION_ID'))
            ->once();
    }

    public function test_location_creation_still_works_and_logs_an_error_when_the_refinery_does_not_exist(): void
    {
        config(['tims.refinery_location_id' => 999999]);
        Log::spy();

        $team = $this->createTeam(User::factory()->create());

        $this->assertSame(0, TrustRelationship::where('requester_location_id', $team->id)->count());
        Log::shouldHaveReceived('error')
            ->withArgs(fn (string $message) => str_contains($message, 'TIMS_REFINERY_LOCATION_ID'))
            ->once();
    }

    public function test_the_refinery_is_identified_by_id_not_name(): void
    {
        $lookalike = Location::factory()->create(['name' => 'The REFINERY']);

        $this->assertTrue($this->refinery->isRefinery());
        $this->assertFalse($lookalike->isRefinery());
        $this->assertTrue(Location::refinery()->is($this->refinery));
    }
}
