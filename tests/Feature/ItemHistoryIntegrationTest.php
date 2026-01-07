<?php

namespace Tests\Feature;

use App\Models\Item;
use App\Models\ItemCheckout;
use App\Models\ItemHistory;
use App\Models\Location;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ItemHistoryIntegrationTest extends TestCase
{
    use RefreshDatabase;

    public function test_item_history_log_method_creates_entry(): void
    {
        $user = User::factory()->create();
        $location = Location::factory()->create();
        $location->addUser($user, 'admin');

        $item = $location->items()->create([
            'name' => 'Test Item',
            'quantity_on_hand' => 10,
            'sku' => 'TEST-001',
            'consumable' => false,
        ]);

        // Manually log history (as controllers should do)
        ItemHistory::log($item, 'created', $user);

        // Verify history was logged
        $history = ItemHistory::where('item_id', $item->id)
            ->where('event_type', 'created')
            ->first();

        $this->assertNotNull($history);
        $this->assertEquals($user->id, $history->user_id);
        $this->assertEquals($location->id, $history->location_id);
    }

    public function test_item_quantity_adjustment_logs_history(): void
    {
        $user = User::factory()->create();
        $location = Location::factory()->create();
        $location->addUser($user, 'admin');

        $item = $location->items()->create([
            'name' => 'Test Item',
            'quantity_on_hand' => 10,
            'consumable' => false,
        ]);

        // Adjust quantity
        $this->actingAs($user)->post(route('locations.items.adjust', [$location, $item]), [
            'amount' => 5,
            'reason' => 'Restock',
        ]);

        // Verify history was logged
        $history = ItemHistory::where('item_id', $item->id)
            ->where('event_type', 'stock_adjustment')
            ->first();

        $this->assertNotNull($history);
        $this->assertEquals(5, $history->quantity_change);
        $this->assertEquals('Restock', $history->notes);
        $this->assertEquals($user->id, $history->user_id);
    }

    public function test_item_checkout_logs_history(): void
    {
        $user = User::factory()->create();
        $location = Location::factory()->create();
        $location->addUser($user, 'admin');

        $item = $location->items()->create([
            'name' => 'Test Item',
            'quantity_on_hand' => 10,
            'consumable' => false,
        ]);

        // Checkout item
        $this->actingAs($user)->post(route('locations.items.checkout', [$location, $item]), [
            'quantity' => 2,
            'expected_return_at' => now()->addDays(7)->toDateTimeString(),
            'notes' => 'Test checkout',
        ]);

        // Verify history was logged
        $history = ItemHistory::where('item_id', $item->id)
            ->where('event_type', 'checkout')
            ->first();

        $this->assertNotNull($history);
        $this->assertEquals(-2, $history->quantity_change);
        $this->assertEquals($user->id, $history->user_id);
    }

    public function test_item_checkin_logs_history(): void
    {
        $user = User::factory()->create();
        $location = Location::factory()->create();
        $location->addUser($user, 'admin');

        $item = $location->items()->create([
            'name' => 'Test Item',
            'quantity_on_hand' => 10,
            'consumable' => false,
        ]);

        // Create a checkout
        $checkout = $item->checkouts()->create([
            'user_id' => $user->id,
            'quantity' => 2,
            'checked_out_at' => now(),
            'expected_return_at' => now()->addDays(7),
        ]);

        // Checkin item
        $this->actingAs($user)->post(route('locations.items.checkin', [$location, $item, $checkout]), [
            'quantity' => 2,
            'notes' => 'Returned',
        ]);

        // Verify history was logged
        $history = ItemHistory::where('item_id', $item->id)
            ->where('event_type', 'checkin')
            ->first();

        $this->assertNotNull($history);
        $this->assertEquals(2, $history->quantity_change);
        $this->assertEquals($user->id, $history->user_id);
    }

    public function test_item_history_can_log_updates(): void
    {
        $user = User::factory()->create();
        $location = Location::factory()->create();
        $location->addUser($user, 'admin');

        $item = $location->items()->create([
            'name' => 'Original Name',
            'quantity_on_hand' => 10,
            'consumable' => false,
        ]);

        // Manually log update (as controllers could do)
        ItemHistory::log($item, 'updated', $user, null, 'Name changed');

        // Verify history was logged
        $history = ItemHistory::where('item_id', $item->id)
            ->where('event_type', 'updated')
            ->first();

        $this->assertNotNull($history);
        $this->assertEquals($user->id, $history->user_id);
        $this->assertEquals('Name changed', $history->notes);
    }

    public function test_item_history_can_log_deletions(): void
    {
        $user = User::factory()->create();
        $location = Location::factory()->create();
        $location->addUser($user, 'admin');

        $item = $location->items()->create([
            'name' => 'To Delete',
            'quantity_on_hand' => 10,
            'consumable' => false,
        ]);

        $itemId = $item->id;

        // Manually log deletion (as controllers could do)
        ItemHistory::log($item, 'deleted', $user);

        // Verify history was logged
        $history = ItemHistory::where('item_id', $itemId)
            ->where('event_type', 'deleted')
            ->first();

        $this->assertNotNull($history);
        $this->assertEquals($user->id, $history->user_id);
    }

    public function test_complete_item_lifecycle_has_full_audit_trail(): void
    {
        $user = User::factory()->create();
        $location = Location::factory()->create();
        $location->addUser($user, 'admin');

        // Create item
        $item = $location->items()->create([
            'name' => 'Lifecycle Item',
            'quantity_on_hand' => 10,
        ]);

        ItemHistory::log($item, 'created', $user);

        // Adjust quantity
        ItemHistory::log($item, 'adjustment', $user, 5, 'Added stock');

        // Checkout
        ItemHistory::log($item, 'checkout', $user, -2, 'Checked out');

        // Checkin
        ItemHistory::log($item, 'checkin', $user, 2, 'Returned');

        // Update
        ItemHistory::log($item, 'updated', $user, null, 'Updated details');

        // Verify complete audit trail
        $history = ItemHistory::where('item_id', $item->id)
            ->orderBy('created_at')
            ->get();

        $this->assertCount(5, $history);
        $this->assertEquals('created', $history[0]->event_type);
        $this->assertEquals('adjustment', $history[1]->event_type);
        $this->assertEquals('checkout', $history[2]->event_type);
        $this->assertEquals('checkin', $history[3]->event_type);
        $this->assertEquals('updated', $history[4]->event_type);

        // All should have user_id
        foreach ($history as $entry) {
            $this->assertEquals($user->id, $entry->user_id);
        }
    }

    public function test_global_admin_can_view_transaction_history_without_location_role(): void
    {
        $globalAdmin = User::factory()->create(['is_admin' => true]);
        $locationAdmin = User::factory()->create();
        $location = Location::factory()->create();
        $location->addUser($locationAdmin, 'admin');

        $item = $location->items()->create([
            'name' => 'Test Item',
            'quantity_on_hand' => 10,
            'consumable' => false,
        ]);

        // Create some history
        ItemHistory::log($item, 'created', $locationAdmin);
        ItemHistory::log($item, 'stock_adjustment', $locationAdmin, 5, 'Restock');

        // Global admin (not a member of this location) should see transaction history
        $response = $this->actingAs($globalAdmin)->get(route('locations.items.show', [$location, $item]));

        $response->assertOk();
        $response->assertInertia(fn ($page) => $page
            ->component('Locations/Items/Show')
            ->where('canViewHistory', true)
            ->has('history')
            ->has('history.data', 2)
        );
    }

    public function test_inventory_manager_can_view_transaction_history(): void
    {
        $inventoryManager = User::factory()->create();
        $location = Location::factory()->create();
        $location->addUser($inventoryManager, 'inventory_manager');

        $item = $location->items()->create([
            'name' => 'Test Item',
            'quantity_on_hand' => 10,
            'consumable' => false,
        ]);

        // Create some history
        ItemHistory::log($item, 'created', $inventoryManager);

        // Inventory manager should see transaction history
        $response = $this->actingAs($inventoryManager)->get(route('locations.items.show', [$location, $item]));

        $response->assertOk();
        $response->assertInertia(fn ($page) => $page
            ->component('Locations/Items/Show')
            ->where('canViewHistory', true)
            ->has('history')
        );
    }

    public function test_regular_member_cannot_view_transaction_history(): void
    {
        $member = User::factory()->create();
        $location = Location::factory()->create();
        $location->addUser($member, 'member');

        $item = $location->items()->create([
            'name' => 'Test Item',
            'quantity_on_hand' => 10,
            'consumable' => false,
        ]);

        // Create some history
        ItemHistory::log($item, 'created', $member);

        // Regular member should NOT see transaction history
        $response = $this->actingAs($member)->get(route('locations.items.show', [$location, $item]));

        $response->assertOk();
        $response->assertInertia(fn ($page) => $page
            ->component('Locations/Items/Show')
            ->where('canViewHistory', false)
            ->where('history', null)
        );
    }
}

