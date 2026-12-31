<?php

namespace Tests\Feature;

use App\Models\Item;
use App\Models\Location;
use App\Models\PurchaseOrder;
use App\Models\ShoppingListItem;
use App\Models\Transfer;
use App\Models\TrustRelationship;
use App\Models\User;
use App\Models\Vendor;
use App\Services\PackConversionService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Requesting a trusted location's items from the shopping list (#222).
 */
class TrustedShoppingListTest extends TestCase
{
    use RefreshDatabase;

    private User $manager;

    private Location $team;

    private Location $source;

    private TrustRelationship $trust;

    private Item $item;

    protected function setUp(): void
    {
        parent::setUp();

        $this->manager = User::factory()->create();
        $this->team = Location::factory()->create();
        $this->source = Location::factory()->create(['name' => 'Central Supply']);
        $this->team->addUser($this->manager, 'inventory_manager');
        $this->trust = $this->trust($this->team, $this->source);
        $this->item = $this->sourceItem('Bearing', 10);
    }

    private function trust(Location $a, Location $b): TrustRelationship
    {
        return TrustRelationship::create([
            'requester_location_id' => $a->id,
            'requested_location_id' => $b->id,
            'status' => 'approved',
            'requested_at' => now(),
            'responded_at' => now(),
            'balance' => 0,
            'requester_allow_inventory_browsing' => true,
            'requested_allow_inventory_browsing' => true,
        ]);
    }

    private function sourceItem(string $name, int $quantity, ?Location $location = null): Item
    {
        return ($location ?? $this->source)->items()->create(['name' => $name, 'quantity_on_hand' => $quantity, 'consumable' => true]);
    }

    private function line(Item $item, int $quantity, ?Location $team = null): ShoppingListItem
    {
        return ShoppingListItem::factory()->create([
            'location_id' => ($team ?? $this->team)->id,
            'trusted_location_id' => $item->location_id,
            'trusted_item_id' => $item->id,
            'item_name' => $item->name,
            'quantity' => $quantity,
            'added_by' => $this->manager->id,
        ]);
    }

    private function setQuantity(int $quantity, ?Location $team = null, ?User $user = null)
    {
        return $this->actingAs($user ?? $this->manager)->put(
            route('locations.shopping-list.trusted-items.update', [$team ?? $this->team, $this->item]),
            ['quantity' => $quantity]
        );
    }

    private function openRequest(ShoppingListItem ...$lines)
    {
        return $this->actingAs($this->manager)->get(route('locations.transfers.create', [
            'location' => $this->team->id,
            'shopping_list_items' => collect($lines)->pluck('id')->implode(','),
        ]));
    }

    /** @param array<int, array{Item, int}> $items */
    private function send(array $lines, array $items, array $overrides = [])
    {
        return $this->actingAs($this->manager)->post(route('locations.transfers.store', $this->team), [
            'direction' => 'incoming',
            'other_location_id' => $this->source->id,
            'shopping_list_item_ids' => collect($lines)->pluck('id')->all(),
            'items' => array_map(fn ($i) => ['item_id' => $i[0]->id, 'quantity' => $i[1], 'transfer_type' => $i[2] ?? 'permanent'], $items),
            ...$overrides,
        ]);
    }

    // ---- Adding ----

    public function test_setting_a_quantity_adds_updates_and_removes_one_line(): void
    {
        $this->setQuantity(2)->assertRedirect();
        $this->setQuantity(5)->assertRedirect();

        $line = ShoppingListItem::sole();
        $this->assertSame(5, $line->quantity);
        $this->assertSame('Bearing', $line->item_name);
        $this->assertSame($this->source->id, $line->trusted_location_id);
        $this->assertSame($this->manager->id, $line->added_by);
        $this->assertNull($line->item_id);
        $this->assertNull($line->vendor_id);

        $this->setQuantity(0)->assertRedirect();
        $this->assertDatabaseCount('shopping_list_items', 0);
    }

    public function test_member_can_browse_and_add_items(): void
    {
        $member = User::factory()->create();
        $this->team->addUser($member, 'member');

        $this->actingAs($member)->get(route('trusted-inventory.index', $this->source))->assertOk()
            ->assertInertia(fn ($page) => $page
                ->where('currentUserLocations.0.id', $this->team->id)
                ->where('trustedLocations.0.id', $this->source->id));

        $this->setQuantity(2, user: $member)->assertRedirect();
        $this->assertSame($member->id, ShoppingListItem::sole()->added_by);
    }

    public function test_a_line_for_a_deleted_item_can_only_be_removed(): void
    {
        $line = $this->line($this->item, 4);
        $this->item->delete();

        $this->actingAs($this->manager)->get(route('trusted-inventory.index', $this->source))
            ->assertInertia(fn ($page) => $page->where('shoppingListLines.0.available', false));

        $this->setQuantity(5)->assertNotFound();
        $this->assertSame(4, $line->fresh()->quantity);

        $this->setQuantity(0)->assertRedirect();
        $this->assertModelMissing($line);
    }

    public function test_two_teams_keep_separate_lines_for_the_same_item(): void
    {
        $other = Location::factory()->create();
        $other->addUser($this->manager, 'inventory_manager');
        $this->trust($other, $this->source);

        $this->setQuantity(2);
        $this->setQuantity(3, $other);

        $this->assertSame(2, $this->team->shoppingListItems()->sole()->quantity);
        $this->assertSame(3, $other->shoppingListItems()->sole()->quantity);
    }

    public function test_cannot_add_for_a_team_the_source_does_not_trust(): void
    {
        $untrusted = Location::factory()->create();
        $untrusted->addUser($this->manager, 'admin');

        $this->setQuantity(1, $untrusted)->assertForbidden();
        $this->assertDatabaseCount('shopping_list_items', 0);
    }

    public function test_cannot_add_without_access_to_browse_or_to_the_team(): void
    {
        $this->setQuantity(1, user: User::factory()->create())->assertForbidden();

        $suspended = User::factory()->create();
        $this->team->addUser($suspended, 'member');
        $this->team->users()->updateExistingPivot($suspended->id, ['suspended_at' => now()]);
        // Suspended members are redirected by the location.not-suspended middleware.
        $this->setQuantity(1, user: $suspended)->assertRedirect(route('dashboard'));
        $this->assertDatabaseCount('shopping_list_items', 0);

        $this->trust->update(['requested_allow_inventory_browsing' => false]);
        $this->setQuantity(1)->assertForbidden();

        $this->assertDatabaseCount('shopping_list_items', 0);
    }

    public function test_trusted_inventory_page_has_only_this_sources_lines_for_the_users_teams(): void
    {
        $this->line($this->item, 4);
        $otherSource = Location::factory()->create();
        $this->line($this->sourceItem('Elsewhere', 5, $otherSource), 1);
        $this->line($this->item, 9, Location::factory()->create());

        $this->actingAs($this->manager)->get(route('trusted-inventory.index', $this->source))
            ->assertInertia(fn ($page) => $page
                ->has('shoppingListLines', 1)
                ->where('shoppingListLines.0', [
                    'location_id' => $this->team->id,
                    'trusted_item_id' => $this->item->id,
                    'item_name' => 'Bearing',
                    'quantity' => 4,
                    'available' => true,
                ]));
    }

    // ---- Shopping list page ----

    public function test_list_shows_the_trusted_location_as_the_source(): void
    {
        $this->line($this->item, 4);
        $member = User::factory()->create();
        $this->team->addUser($member, 'member');

        $this->actingAs($member)->get(route('locations.shopping-list.index', $this->team))
            ->assertInertia(fn ($page) => $page
                ->where('shoppingListItems.0.trusted_location', ['id' => $this->source->id, 'name' => 'Central Supply'])
                ->where('shoppingListItems.0.trusted_item_available', true)
                ->where('shoppingListItems.0.vendor', null)
                ->where('hasUnspecifiedVendorItems', false));

        $this->item->delete();

        $this->actingAs($member)->get(route('locations.shopping-list.index', $this->team))
            ->assertInertia(fn ($page) => $page->where('shoppingListItems.0.trusted_item_available', false));
    }

    // ---- Opening the transfer form ----

    public function test_transfer_form_is_filled_in_and_lines_stay_on_the_list(): void
    {
        $line = $this->line($this->item, 4);

        $this->openRequest($line)->assertOk()->assertInertia(fn ($page) => $page
            ->where('preselectedDirection', 'incoming')
            ->where('preselectedOtherLocationId', $this->source->id)
            ->where('shoppingListItemIds', [$line->id])
            ->where('preselectedCartItems', json_encode([
                ['item_id' => $this->item->id, 'item_name' => 'Bearing', 'quantity' => 4],
            ])));

        $this->assertModelExists($line);
    }

    public function test_transfer_form_rejects_lines_that_cannot_go_on_one_request(): void
    {
        $list = route('locations.shopping-list.index', $this->team);
        $line = $this->line($this->item, 1);
        $vendorLine = ShoppingListItem::factory()->create(['location_id' => $this->team->id]);
        $otherSource = Location::factory()->create();
        $this->trust($this->team, $otherSource);
        $otherLine = $this->line($this->sourceItem('Elsewhere', 5, $otherSource), 1);
        $foreignLine = $this->line($this->item, 1, Location::factory()->create());

        $this->openRequest($line, $vendorLine)->assertRedirect($list)->assertSessionHas('error');
        $this->openRequest($line, $otherLine)->assertRedirect($list)->assertSessionHas('error');
        $this->openRequest($foreignLine)->assertRedirect($list)->assertSessionHas('error');

        $this->trust->update(['status' => 'revoked', 'revoked_at' => now()]);
        $this->openRequest($line)->assertRedirect($list)->assertSessionHas('error');
    }

    public function test_member_cannot_open_or_send_a_request(): void
    {
        $line = $this->line($this->item, 1);
        $this->manager = User::factory()->create();
        $this->team->addUser($this->manager, 'member');

        $this->openRequest($line)->assertForbidden();
        $this->send([$line], [[$this->item, 1]])->assertForbidden();
        $this->assertModelExists($line);
    }

    // ---- Sending ----

    public function test_sending_removes_requested_lines_and_keeps_the_rest(): void
    {
        $gear = $this->sourceItem('Gear', 10);
        $full = $this->line($this->item, 4);
        $notRequested = $this->line($gear, 2);

        $this->send([$full, $notRequested], [[$this->item, 4]])->assertSessionHasNoErrors();

        $this->assertSame(1, Transfer::count());
        $this->assertModelMissing($full);
        $this->assertSame(2, $notRequested->fresh()->quantity);
    }

    public function test_a_partly_requested_line_keeps_the_remainder(): void
    {
        $line = $this->line($this->item, 15);

        // The same item can be on the transfer twice, as permanent and as a loan.
        $this->send([$line], [[$this->item, 6], [$this->item, 3, 'loan']])->assertSessionHasNoErrors();

        $this->assertSame(6, $line->fresh()->quantity);
    }

    public function test_a_failed_send_leaves_the_list_alone(): void
    {
        $line = $this->line($this->item, 4);

        $this->send([$line], [[$this->item, 99]])->assertSessionHasErrors();

        $this->assertSame(0, Transfer::count());
        $this->assertSame(4, $line->fresh()->quantity);
    }

    public function test_sending_never_touches_another_teams_or_sources_lines(): void
    {
        $foreign = $this->line($this->item, 4, Location::factory()->create());
        $unlisted = $this->line($this->item, 4);

        $this->send([$foreign], [[$this->item, 4]])->assertSessionHasNoErrors();

        $this->assertModelExists($foreign);
        $this->assertModelExists($unlisted);
    }

    // ---- Other code that uses list lines ----

    public function test_purchase_orders_ignore_trusted_lines(): void
    {
        $line = $this->line($this->item, 4);

        $this->actingAs($this->manager)
            ->get(route('locations.purchase-orders.create', ['location' => $this->team->id, 'shopping_list_items' => $line->id]))
            ->assertInertia(fn ($page) => $page->has('selectedItems', 0));

        $this->actingAs($this->manager)->post(route('locations.purchase-orders.store', $this->team), [
            'vendor_id' => Vendor::factory()->create()->id,
            'order_date' => now()->format('Y-m-d'),
            'items' => [['item_name' => 'Bearing', 'quantity_ordered' => 4, 'packs_ordered' => 4]],
            'shopping_list_item_ids' => [$line->id],
        ])->assertSessionHasNoErrors();

        $this->assertSame(1, PurchaseOrder::count());
        $this->assertModelExists($line);
    }

    public function test_converting_a_pack_item_converts_other_teams_requests_for_it(): void
    {
        $line = $this->line($this->item, 2);

        $result = app(PackConversionService::class)->apply($this->item, 25, null, true, null);

        $this->assertTrue($result['applied'], json_encode($result['plan']['blockers']));
        $this->assertSame(50, $line->fresh()->quantity);
    }

    public function test_merging_a_pack_item_moves_requests_to_the_singles_item(): void
    {
        $singles = $this->sourceItem('Bearing (single)', 5);
        $other = Location::factory()->create();
        $moved = $this->line($this->item, 2);
        $combined = $this->line($this->item, 1, $other);
        $existing = $this->line($singles, 3, $other);

        $result = app(PackConversionService::class)->applyMerge($this->item, $singles, 25, null, true, null);

        $this->assertTrue($result['applied'], json_encode($result['plan']['blockers']));
        $this->assertSame($singles->id, $moved->fresh()->trusted_item_id);
        $this->assertSame(50, $moved->fresh()->quantity);
        $this->assertModelMissing($combined);
        $this->assertSame(28, $existing->fresh()->quantity);
    }
}
