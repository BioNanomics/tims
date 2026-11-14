<?php

namespace Tests\Feature;

use App\Models\Item;
use App\Models\ItemCheckout;
use App\Models\Location;
use App\Models\PurchaseOrder;
use App\Models\PurchaseOrderItem;
use App\Models\StockMovement;
use App\Models\StorageLocation;
use App\Models\Transfer;
use App\Models\TransferItem;
use App\Models\TrustRelationship;
use App\Models\User;
use App\Models\Vendor;
use App\Notifications\LowStockBatchNotification;
use App\Notifications\LowStockNotification;
use App\Notifications\WeeklyLowStockSummaryNotification;
use App\Queries\RobotAllocationQuery;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class ItemSplitStorageLocationTest extends TestCase
{
    use RefreshDatabase;

    private function makeLocationWithStorage(): array
    {
        $admin = User::factory()->create();
        $location = Location::factory()->create(['storage_location_mode' => 'hierarchy']);
        $location->addUser($admin, 'admin');

        $pit = $location->storageLocations()->create(['name' => 'Pit', 'sort_order' => 0]);
        $backstock = $location->storageLocations()->create(['name' => 'Backstock', 'sort_order' => 1]);
        $robot = $location->storageLocations()->create(['name' => 'Robot 2024', 'type' => 'robot', 'sort_order' => 2]);

        return [$admin, $location, $pit, $backstock, $robot];
    }

    public function test_item_can_be_created_with_quantity_split_across_locations(): void
    {
        [$admin, $location, $pit, $backstock] = $this->makeLocationWithStorage();

        $response = $this->actingAs($admin)->post(route('locations.items.store', $location), [
            'name' => 'Spare Belt',
            'quantity_on_hand' => 5,
            'consumable' => false,
            'storage_location_ids' => [$pit->id, $backstock->id],
            'quantity_split_by_location' => true,
            'storage_location_quantities' => [
                $pit->id => 1,
                $backstock->id => 4,
            ],
        ]);

        $response->assertRedirect();

        $item = Item::where('name', 'Spare Belt')->firstOrFail();
        $this->assertTrue($item->quantity_split_by_location);
        $this->assertEquals(5, $item->quantity_on_hand);
        $this->assertDatabaseHas('item_storage_location', [
            'item_id' => $item->id,
            'storage_location_id' => $pit->id,
            'quantity' => 1,
        ]);
        $this->assertDatabaseHas('item_storage_location', [
            'item_id' => $item->id,
            'storage_location_id' => $backstock->id,
            'quantity' => 4,
        ]);
    }

    public function test_split_quantities_must_sum_to_quantity_on_hand(): void
    {
        [$admin, $location, $pit, $backstock] = $this->makeLocationWithStorage();

        $response = $this->actingAs($admin)->post(route('locations.items.store', $location), [
            'name' => 'Spare Belt',
            'quantity_on_hand' => 5,
            'consumable' => false,
            'storage_location_ids' => [$pit->id, $backstock->id],
            'quantity_split_by_location' => true,
            'storage_location_quantities' => [
                $pit->id => 1,
                $backstock->id => 1,
            ],
        ]);

        $response->assertSessionHasErrors('storage_location_quantities');
        $this->assertDatabaseMissing('items', ['name' => 'Spare Belt']);
    }

    public function test_move_quantity_between_storage_locations(): void
    {
        [$admin, $location, $pit, $backstock] = $this->makeLocationWithStorage();

        $item = $location->items()->create([
            'name' => 'Spare Belt',
            'quantity_on_hand' => 5,
            'consumable' => false,
            'quantity_split_by_location' => true,
        ]);
        $item->storageLocations()->attach([
            $pit->id => ['quantity' => 1],
            $backstock->id => ['quantity' => 4],
        ]);

        $response = $this->actingAs($admin)->post(route('locations.items.move-quantity', [$location, $item]), [
            'from_storage_location_id' => $backstock->id,
            'to_storage_location_id' => $pit->id,
            'quantity' => 2,
        ]);

        $response->assertRedirect(route('locations.items.show', [$location, $item]));

        $this->assertDatabaseHas('item_storage_location', [
            'item_id' => $item->id,
            'storage_location_id' => $pit->id,
            'quantity' => 3,
        ]);
        $this->assertDatabaseHas('item_storage_location', [
            'item_id' => $item->id,
            'storage_location_id' => $backstock->id,
            'quantity' => 2,
        ]);
        $this->assertEquals(5, $item->fresh()->quantity_on_hand);

        $this->assertDatabaseHas('item_history', [
            'item_id' => $item->id,
            'event_type' => 'location_transfer',
        ]);
    }

    public function test_move_quantity_fails_when_insufficient_at_source(): void
    {
        [$admin, $location, $pit, $backstock] = $this->makeLocationWithStorage();

        $item = $location->items()->create([
            'name' => 'Spare Belt',
            'quantity_on_hand' => 5,
            'consumable' => false,
            'quantity_split_by_location' => true,
        ]);
        $item->storageLocations()->attach([
            $pit->id => ['quantity' => 1],
            $backstock->id => ['quantity' => 4],
        ]);

        $response = $this->actingAs($admin)->post(route('locations.items.move-quantity', [$location, $item]), [
            'from_storage_location_id' => $pit->id,
            'to_storage_location_id' => $backstock->id,
            'quantity' => 10,
        ]);

        $response->assertSessionHasErrors('quantity');
        $this->assertDatabaseHas('item_storage_location', [
            'item_id' => $item->id,
            'storage_location_id' => $pit->id,
            'quantity' => 1,
        ]);
    }

    public function test_move_quantity_rejects_same_location(): void
    {
        [$admin, $location, $pit] = $this->makeLocationWithStorage();

        $item = $location->items()->create([
            'name' => 'Spare Belt',
            'quantity_on_hand' => 5,
            'consumable' => false,
            'quantity_split_by_location' => true,
        ]);
        $item->storageLocations()->attach([$pit->id => ['quantity' => 5]]);

        $response = $this->actingAs($admin)->post(route('locations.items.move-quantity', [$location, $item]), [
            'from_storage_location_id' => $pit->id,
            'to_storage_location_id' => $pit->id,
            'quantity' => 1,
        ]);

        $response->assertSessionHasErrors();
    }

    public function test_checkout_from_specific_location_reduces_that_locations_availability(): void
    {
        [$admin, $location, $pit, $backstock] = $this->makeLocationWithStorage();

        $item = $location->items()->create([
            'name' => 'Spare Belt',
            'quantity_on_hand' => 5,
            'consumable' => false,
            'quantity_split_by_location' => true,
        ]);
        $item->storageLocations()->attach([
            $pit->id => ['quantity' => 1],
            $backstock->id => ['quantity' => 4],
        ]);

        $response = $this->actingAs($admin)->post(route('locations.items.checkout', [$location, $item]), [
            'quantity' => 1,
            'storage_location_id' => $pit->id,
        ]);

        $response->assertRedirect(route('locations.items.show', [$location, $item]));

        $item->refresh();
        $this->assertEquals(0, $item->availableQuantityAt($pit));
        $this->assertEquals(4, $item->availableQuantityAt($backstock));
        // Total quantity_on_hand is unaffected by a checkout (mirrors legacy behavior).
        $this->assertEquals(5, $item->quantity_on_hand);
    }

    public function test_checkout_requires_storage_location_when_item_is_split(): void
    {
        [$admin, $location, $pit] = $this->makeLocationWithStorage();

        $item = $location->items()->create([
            'name' => 'Spare Belt',
            'quantity_on_hand' => 5,
            'consumable' => false,
            'quantity_split_by_location' => true,
        ]);
        $item->storageLocations()->attach([$pit->id => ['quantity' => 5]]);

        $response = $this->actingAs($admin)->post(route('locations.items.checkout', [$location, $item]), [
            'quantity' => 1,
        ]);

        $response->assertSessionHasErrors('storage_location_id');
    }

    public function test_checkin_to_different_location_moves_quantity(): void
    {
        [$admin, $location, $pit, $backstock] = $this->makeLocationWithStorage();

        $item = $location->items()->create([
            'name' => 'Spare Belt',
            'quantity_on_hand' => 5,
            'consumable' => false,
            'quantity_split_by_location' => true,
        ]);
        $item->storageLocations()->attach([
            $pit->id => ['quantity' => 1],
            $backstock->id => ['quantity' => 4],
        ]);

        $checkout = $item->checkouts()->create([
            'user_id' => $admin->id,
            'storage_location_id' => $backstock->id,
            'quantity' => 2,
            'checked_out_at' => now(),
        ]);

        $response = $this->actingAs($admin)->post(
            route('locations.items.checkin', [$location, $item, $checkout]),
            ['return_storage_location_id' => $pit->id]
        );

        $response->assertRedirect(route('locations.items.show', [$location, $item]));

        $this->assertNotNull($checkout->fresh()->returned_at);
        $this->assertDatabaseHas('item_storage_location', [
            'item_id' => $item->id,
            'storage_location_id' => $pit->id,
            'quantity' => 3,
        ]);
        $this->assertDatabaseHas('item_storage_location', [
            'item_id' => $item->id,
            'storage_location_id' => $backstock->id,
            'quantity' => 2,
        ]);
        $this->assertDatabaseHas('item_history', [
            'item_id' => $item->id,
            'event_type' => 'location_transfer',
        ]);
    }

    public function test_checkin_to_same_location_does_not_create_move_history(): void
    {
        [$admin, $location, $pit] = $this->makeLocationWithStorage();

        $item = $location->items()->create([
            'name' => 'Spare Belt',
            'quantity_on_hand' => 5,
            'consumable' => false,
            'quantity_split_by_location' => true,
        ]);
        $item->storageLocations()->attach([$pit->id => ['quantity' => 5]]);

        $checkout = $item->checkouts()->create([
            'user_id' => $admin->id,
            'storage_location_id' => $pit->id,
            'quantity' => 2,
            'checked_out_at' => now(),
        ]);

        $this->actingAs($admin)->post(
            route('locations.items.checkin', [$location, $item, $checkout]),
            ['return_storage_location_id' => $pit->id]
        );

        $this->assertDatabaseMissing('item_history', [
            'item_id' => $item->id,
            'event_type' => 'location_transfer',
        ]);
        $this->assertDatabaseHas('item_storage_location', [
            'item_id' => $item->id,
            'storage_location_id' => $pit->id,
            'quantity' => 5,
        ]);
    }

    public function test_per_location_restock_threshold_triggers_low_stock(): void
    {
        [$admin, $location, $pit, $backstock] = $this->makeLocationWithStorage();

        $item = $location->items()->create([
            'name' => 'Spare Belt',
            'quantity_on_hand' => 5,
            'consumable' => false,
            'quantity_split_by_location' => true,
        ]);
        $item->storageLocations()->attach([
            $pit->id => ['quantity' => 1, 'restock_threshold' => 2],
            $backstock->id => ['quantity' => 4, 'restock_threshold' => null],
        ]);

        $item->refresh();
        $item->load('storageLocations');

        $this->assertTrue($item->isLowStock());
        $this->assertCount(1, $item->lowStockLocations());
        $this->assertEquals($pit->id, $item->lowStockLocations()->first()->id);
    }

    public function test_adjust_stock_at_specific_location_for_split_item(): void
    {
        [$admin, $location, $pit, $backstock] = $this->makeLocationWithStorage();

        $item = $location->items()->create([
            'name' => 'Spare Belt',
            'quantity_on_hand' => 5,
            'consumable' => false,
            'quantity_split_by_location' => true,
        ]);
        $item->storageLocations()->attach([
            $pit->id => ['quantity' => 1],
            $backstock->id => ['quantity' => 4],
        ]);

        $response = $this->actingAs($admin)->post(route('locations.items.adjust', [$location, $item]), [
            'amount' => 3,
            'storage_location_id' => $pit->id,
        ]);

        $response->assertRedirect(route('locations.items.show', [$location, $item]));

        $item->refresh();
        $this->assertEquals(8, $item->quantity_on_hand);
        $this->assertDatabaseHas('item_storage_location', [
            'item_id' => $item->id,
            'storage_location_id' => $pit->id,
            'quantity' => 4,
        ]);
        $this->assertDatabaseHas('item_storage_location', [
            'item_id' => $item->id,
            'storage_location_id' => $backstock->id,
            'quantity' => 4,
        ]);
    }

    /**
     * Item split across Pit and a robot (with optional backstock), pivot rows attached directly.
     *
     * @param  array<int, array<string, mixed>>  $pivots  storage location id => pivot attributes
     */
    private function makeSplitItem(Location $location, array $pivots, array $attributes = []): Item
    {
        $item = $location->items()->create(array_merge([
            'name' => 'Spare Belt',
            'quantity_on_hand' => collect($pivots)->sum(fn ($pivot) => $pivot['quantity'] ?? 0),
            'consumable' => false,
            'quantity_split_by_location' => true,
            'cost' => 12.50,
        ], $attributes));
        $item->storageLocations()->attach($pivots);

        return $item->fresh();
    }

    public function test_quantity_at_robot_location_counts_toward_on_hand_but_not_available_on_create(): void
    {
        [$admin, $location, $pit, , $robot] = $this->makeLocationWithStorage();

        $response = $this->actingAs($admin)->post(route('locations.items.store', $location), [
            'name' => 'Spare Belt',
            'quantity_on_hand' => 5,
            'consumable' => false,
            'storage_location_ids' => [$pit->id, $robot->id],
            'quantity_split_by_location' => true,
            'storage_location_quantities' => [
                $pit->id => 4,
                $robot->id => 1,
            ],
        ]);

        $response->assertRedirect();

        $item = Item::where('name', 'Spare Belt')->firstOrFail();
        $this->assertEquals(5, $item->quantity_on_hand);
        $this->assertEquals(1, $item->deployed_quantity);
        $this->assertEquals(4, $item->spare_quantity);
        $this->assertEquals(4, $item->available_quantity);
    }

    public function test_create_rejects_on_hand_that_leaves_out_robot_quantity(): void
    {
        [$admin, $location, $pit, , $robot] = $this->makeLocationWithStorage();

        $response = $this->actingAs($admin)->post(route('locations.items.store', $location), [
            'name' => 'Spare Belt',
            'quantity_on_hand' => 4,
            'consumable' => false,
            'storage_location_ids' => [$pit->id, $robot->id],
            'quantity_split_by_location' => true,
            'storage_location_quantities' => [
                $pit->id => 4,
                $robot->id => 1,
            ],
        ]);

        $response->assertSessionHasErrors('storage_location_quantities');
        $this->assertDatabaseMissing('items', ['name' => 'Spare Belt']);
    }

    public function test_single_robot_location_forces_split_tracking_with_nothing_available(): void
    {
        [$admin, $location, , , $robot] = $this->makeLocationWithStorage();

        $response = $this->actingAs($admin)->post(route('locations.items.store', $location), [
            'name' => 'Mounted Only Belt',
            'quantity_on_hand' => 1,
            'consumable' => false,
            'storage_location_ids' => [$robot->id],
            'storage_location_quantities' => [
                $robot->id => 1,
            ],
        ]);

        $response->assertRedirect();

        $item = Item::where('name', 'Mounted Only Belt')->firstOrFail();
        $this->assertTrue($item->quantity_split_by_location);
        $this->assertEquals(1, $item->quantity_on_hand);
        $this->assertEquals(0, $item->available_quantity);
    }

    public function test_moving_quantity_onto_robot_keeps_on_hand_and_reduces_available(): void
    {
        [$admin, $location, $pit, , $robot] = $this->makeLocationWithStorage();
        $item = $this->makeSplitItem($location, [
            $pit->id => ['quantity' => 5],
            $robot->id => ['quantity' => 0],
        ]);

        $response = $this->actingAs($admin)->post(route('locations.items.move-quantity', [$location, $item]), [
            'from_storage_location_id' => $pit->id,
            'to_storage_location_id' => $robot->id,
            'quantity' => 2,
        ]);

        $response->assertRedirect(route('locations.items.show', [$location, $item]));

        $item->refresh();
        $this->assertEquals(5, $item->quantity_on_hand);
        $this->assertEquals(3, $item->available_quantity);
        $this->assertEquals(2, $item->deployed_quantity);
        $this->assertDatabaseHas('item_history', [
            'item_id' => $item->id,
            'event_type' => 'location_transfer',
            'quantity_change' => 0,
        ]);
        $this->assertDatabaseHas('stock_movements', [
            'item_id' => $item->id,
            'from_storage_location_id' => $pit->id,
            'to_storage_location_id' => $robot->id,
            'quantity' => 2,
            'unit_cost' => 12.50,
            'type' => StockMovement::TYPE_MOVE,
            'user_id' => $admin->id,
        ]);
    }

    public function test_moving_quantity_off_robot_makes_it_available_again(): void
    {
        [$admin, $location, $pit, , $robot] = $this->makeLocationWithStorage();
        $item = $this->makeSplitItem($location, [
            $pit->id => ['quantity' => 3],
            $robot->id => ['quantity' => 2],
        ]);

        $this->actingAs($admin)->post(route('locations.items.move-quantity', [$location, $item]), [
            'from_storage_location_id' => $robot->id,
            'to_storage_location_id' => $pit->id,
            'quantity' => 2,
        ])->assertSessionHasNoErrors();

        $item->refresh();
        $this->assertEquals(5, $item->quantity_on_hand);
        $this->assertEquals(5, $item->available_quantity);
    }

    public function test_cannot_move_stock_that_is_checked_out_from_the_source(): void
    {
        [$admin, $location, $pit, $backstock] = $this->makeLocationWithStorage();
        $item = $this->makeSplitItem($location, [
            $pit->id => ['quantity' => 3],
            $backstock->id => ['quantity' => 0],
        ]);
        $item->checkouts()->create([
            'user_id' => $admin->id,
            'storage_location_id' => $pit->id,
            'quantity' => 2,
            'checked_out_at' => now(),
        ]);

        $this->actingAs($admin)->post(route('locations.items.move-quantity', [$location, $item]), [
            'from_storage_location_id' => $pit->id,
            'to_storage_location_id' => $backstock->id,
            'quantity' => 2,
        ])->assertSessionHasErrors('quantity');

        $this->assertDatabaseHas('item_storage_location', ['item_id' => $item->id, 'storage_location_id' => $pit->id, 'quantity' => 3]);
    }

    public function test_adjusting_quantity_at_robot_location_changes_on_hand_but_not_available(): void
    {
        [$admin, $location, $pit, , $robot] = $this->makeLocationWithStorage();
        $item = $this->makeSplitItem($location, [
            $pit->id => ['quantity' => 4],
            $robot->id => ['quantity' => 1],
        ]);

        $response = $this->actingAs($admin)->post(route('locations.items.adjust', [$location, $item]), [
            'amount' => 1,
            'storage_location_id' => $robot->id,
        ]);

        $response->assertRedirect(route('locations.items.show', [$location, $item]));

        $item->refresh();
        $this->assertEquals(6, $item->quantity_on_hand);
        $this->assertEquals(4, $item->available_quantity);
        $this->assertDatabaseHas('item_storage_location', [
            'item_id' => $item->id,
            'storage_location_id' => $robot->id,
            'quantity' => 2,
        ]);
        $this->assertDatabaseHas('item_history', [
            'item_id' => $item->id,
            'event_type' => 'stock_adjustment',
            'quantity_change' => 1,
        ]);
        $this->assertDatabaseHas('stock_movements', [
            'item_id' => $item->id,
            'from_storage_location_id' => null,
            'to_storage_location_id' => $robot->id,
            'quantity' => 1,
            'type' => StockMovement::TYPE_ADJUSTMENT,
        ]);
    }

    public function test_bulk_inventory_count_includes_robot_location_in_on_hand_total(): void
    {
        [$admin, $location, $pit, , $robot] = $this->makeLocationWithStorage();
        $item = $this->makeSplitItem($location, [
            $pit->id => ['quantity' => 4],
            $robot->id => ['quantity' => 1],
        ]);

        $response = $this->actingAs($admin)->post(route('locations.items.inventory.store', $location), [
            'location_counts' => [
                $item->id => [
                    $pit->id => 6,
                    $robot->id => 2,
                ],
            ],
        ]);

        $response->assertRedirect();

        $item->refresh();
        $this->assertEquals(8, $item->quantity_on_hand);
        $this->assertEquals(6, $item->available_quantity);
        $this->assertEquals(2, StockMovement::where('item_id', $item->id)->count());
    }

    public function test_bulk_inventory_count_keeps_stock_checked_out_from_a_location(): void
    {
        [$admin, $location, $pit, $backstock] = $this->makeLocationWithStorage();
        $item = $this->makeSplitItem($location, [
            $pit->id => ['quantity' => 5],
            $backstock->id => ['quantity' => 3],
        ]);
        $item->checkouts()->create([
            'user_id' => $admin->id,
            'storage_location_id' => $pit->id,
            'quantity' => 2,
            'checked_out_at' => now(),
        ]);

        // 3 physically in the Pit (2 more are checked out from it).
        $this->actingAs($admin)->post(route('locations.items.inventory.store', $location), [
            'location_counts' => [$item->id => [$pit->id => 3]],
        ])->assertSessionHasNoErrors();

        $item->refresh();
        $this->assertDatabaseHas('item_storage_location', ['item_id' => $item->id, 'storage_location_id' => $pit->id, 'quantity' => 5]);
        $this->assertEquals(8, $item->quantity_on_hand);
    }

    public function test_bulk_inventory_count_rejects_a_single_total_for_a_split_item(): void
    {
        [$admin, $location, $pit, $backstock] = $this->makeLocationWithStorage();
        $item = $this->makeSplitItem($location, [
            $pit->id => ['quantity' => 5],
            $backstock->id => ['quantity' => 3],
        ]);

        $this->actingAs($admin)->post(route('locations.items.inventory.store', $location), [
            'counts' => [$item->id => 10],
        ])->assertSessionHasErrors('counts');

        $this->assertEquals(8, $item->fresh()->quantity_on_hand);
    }

    public function test_cannot_check_out_from_a_robot_location(): void
    {
        [$admin, $location, $pit, , $robot] = $this->makeLocationWithStorage();
        $item = $this->makeSplitItem($location, [
            $pit->id => ['quantity' => 4],
            $robot->id => ['quantity' => 2],
        ]);

        $this->actingAs($admin)->post(route('locations.items.checkout', [$location, $item]), [
            'quantity' => 1,
            'storage_location_id' => $robot->id,
            'confirm_overbook' => true,
        ])->assertSessionHasErrors('storage_location_id');

        $this->assertEquals(0, $item->activeCheckouts()->count());
    }

    public function test_adjust_quantity_without_location_takes_from_spares_with_most_stock_first(): void
    {
        [, $location, $pit, $backstock, $robot] = $this->makeLocationWithStorage();
        $item = $this->makeSplitItem($location, [
            $pit->id => ['quantity' => 2],
            $backstock->id => ['quantity' => 5],
            $robot->id => ['quantity' => 3],
        ]);

        $item->adjustQuantity(-6, 'Transferred out');

        $this->assertEquals(4, $item->fresh()->quantity_on_hand);
        $this->assertDatabaseHas('item_storage_location', ['item_id' => $item->id, 'storage_location_id' => $backstock->id, 'quantity' => 0]);
        $this->assertDatabaseHas('item_storage_location', ['item_id' => $item->id, 'storage_location_id' => $pit->id, 'quantity' => 1]);
        $this->assertDatabaseHas('item_storage_location', ['item_id' => $item->id, 'storage_location_id' => $robot->id, 'quantity' => 3]);
        $this->assertDatabaseHas('stock_movements', ['item_id' => $item->id, 'from_storage_location_id' => $backstock->id, 'quantity' => 5, 'reason' => 'Transferred out']);
        $this->assertDatabaseHas('stock_movements', ['item_id' => $item->id, 'from_storage_location_id' => $pit->id, 'quantity' => 1]);
    }

    public function test_receiving_a_purchase_order_adds_split_stock_to_the_fullest_spare_location(): void
    {
        [$admin, $location, $pit, $backstock, $robot] = $this->makeLocationWithStorage();
        $item = $this->makeSplitItem($location, [
            $pit->id => ['quantity' => 2],
            $backstock->id => ['quantity' => 5],
            $robot->id => ['quantity' => 9],
        ]);
        $vendor = Vendor::factory()->create(['location_id' => $location->id]);
        $order = PurchaseOrder::factory()->create([
            'location_id' => $location->id,
            'vendor_id' => $vendor->id,
            'status' => PurchaseOrder::STATUS_ORDERED,
            'ordered_by' => $admin->id,
        ]);
        $orderItem = PurchaseOrderItem::factory()->create([
            'purchase_order_id' => $order->id,
            'item_id' => $item->id,
            'item_name' => $item->name,
            'quantity_ordered' => 10,
            'quantity_received' => 0,
        ]);

        $this->actingAs($admin)->post(route('locations.purchase-orders.process-receive', [$location, $order]), [
            'items' => [['id' => $orderItem->id, 'quantity_to_receive' => 10]],
        ])->assertSessionHasNoErrors();

        $item->refresh();
        $this->assertEquals(26, $item->quantity_on_hand);
        $this->assertDatabaseHas('item_storage_location', ['item_id' => $item->id, 'storage_location_id' => $backstock->id, 'quantity' => 15]);
        $this->assertEquals(26, DB::table('item_storage_location')->where('item_id', $item->id)->sum('quantity'));
    }

    public function test_adjust_quantity_on_robot_only_item_asks_for_a_spare_location(): void
    {
        [, $location, , , $robot] = $this->makeLocationWithStorage();
        $item = $this->makeSplitItem($location, [$robot->id => ['quantity' => 1]]);

        $this->expectException(ValidationException::class);

        $item->adjustQuantity(5);
    }

    public function test_bulk_import_quantity_update_on_split_item_keeps_locations_in_sync(): void
    {
        [$admin, $location, $pit, $backstock] = $this->makeLocationWithStorage();
        $item = $this->makeSplitItem($location, [
            $pit->id => ['quantity' => 2],
            $backstock->id => ['quantity' => 5],
        ]);

        app(\App\Services\ItemImportService::class)->updateItem($item, ['name' => 'Spare Belt', 'quantity_on_hand' => '10'], $admin);

        $item->refresh();
        $this->assertEquals(10, $item->quantity_on_hand);
        $this->assertEquals(10, DB::table('item_storage_location')->where('item_id', $item->id)->sum('quantity'));
    }

    public function test_children_of_a_robot_are_robots(): void
    {
        [, $location, $pit, , $robot] = $this->makeLocationWithStorage();

        $drivetrain = $location->storageLocations()->create(['name' => 'Drivetrain', 'parent_id' => $robot->id]);
        $this->assertTrue($drivetrain->fresh()->isRobot());

        $drawer = $location->storageLocations()->create(['name' => 'Drawer', 'parent_id' => $pit->id]);
        $pit->update(['type' => StorageLocation::TYPE_ROBOT]);
        $this->assertTrue($drawer->fresh()->isRobot());
    }

    public function test_robot_allocation_query_lists_parts_and_costs_including_nested_locations(): void
    {
        [$admin, $location, $pit, , $robot] = $this->makeLocationWithStorage();
        $drivetrain = $location->storageLocations()->create(['name' => 'Drivetrain', 'parent_id' => $robot->id]);

        $belt = $this->makeSplitItem($location, [
            $pit->id => ['quantity' => 3],
            $robot->id => ['quantity' => 2],
        ], ['name' => 'Belt', 'cost' => 10.00]);
        $this->makeSplitItem($location, [
            $drivetrain->id => ['quantity' => 4],
        ], ['name' => 'Gear', 'cost' => 2.25]);
        $this->makeSplitItem($location, [
            $robot->id => ['quantity' => 1],
        ], ['name' => 'Sensor', 'cost' => null]);

        $query = new RobotAllocationQuery;
        $summary = $query->summary($robot);

        $this->assertEquals(['Belt', 'Sensor', 'Gear'], $summary['parts']->pluck('item_name')->all());
        $this->assertEquals(7, $summary['total_quantity']);
        $this->assertEquals(29.00, $summary['total_cost']);
        $this->assertEquals(1, $summary['parts_without_cost']);

        // A second robot with its own parts: robots() totals each top-level robot (nested
        // locations rolled up) the same way summary() does.
        $otherRobot = $location->storageLocations()->create(['name' => 'Robot 2025', 'type' => 'robot']);
        $this->makeSplitItem($location, [$otherRobot->id => ['quantity' => 3]], ['name' => 'Wheel', 'cost' => 1.10]);

        $robots = $query->robots($location)->keyBy('id');
        $this->assertCount(2, $robots);
        $this->assertSame(
            ['total_quantity' => 7, 'total_cost' => 29.0, 'parts_without_cost' => 1],
            collect($robots[$robot->id])->only(['total_quantity', 'total_cost', 'parts_without_cost'])->all()
        );
        $this->assertSame(
            ['total_quantity' => 3, 'total_cost' => 3.3, 'parts_without_cost' => 0],
            collect($robots[$otherRobot->id])->only(['total_quantity', 'total_cost', 'parts_without_cost'])->all()
        );

        // History: moving parts on and off the robot is recorded with the cost at the time.
        app(\App\Services\ItemStockMoveService::class)->moveQuantity($belt, $pit, $robot, 1, $admin);
        $belt->update(['cost' => 11.00]);
        app(\App\Services\ItemStockMoveService::class)->moveQuantity($belt->fresh(), $robot, $drivetrain, 1, $admin);

        $movements = $query->stockMovements($robot)->get();
        $this->assertCount(1, $movements);
        $this->assertEquals(10.00, (float) $movements->first()->unit_cost);

        $this->actingAs($admin)->get(route('locations.robots.show', [$location, $robot]))->assertOk();
        $this->actingAs($admin)->get(route('locations.robots.index', $location))->assertOk();
        $this->actingAs($admin)->get(route('locations.robots.show', [$location, $pit]))->assertNotFound();
    }

    public function test_item_wide_low_stock_compares_spares_and_ignores_robot_stock(): void
    {
        [, $location, $pit, , $robot] = $this->makeLocationWithStorage();
        $item = $this->makeSplitItem($location, [
            $pit->id => ['quantity' => 1],
            $robot->id => ['quantity' => 10],
        ], ['restock_threshold' => 2]);

        $this->assertTrue($item->isLowStock());
        $this->assertTrue(Item::lowStock()->whereKey($item->id)->exists());

        $notLow = $this->makeSplitItem($location, [
            $pit->id => ['quantity' => 5],
            $robot->id => ['quantity' => 10],
        ], ['name' => 'Plenty', 'restock_threshold' => 2]);

        $this->assertFalse($notLow->isLowStock());
        $this->assertFalse(Item::lowStock()->whereKey($notLow->id)->exists());
    }

    public function test_per_location_low_stock_counts_checkouts_and_matches_scope(): void
    {
        [$admin, $location, $pit, $backstock] = $this->makeLocationWithStorage();
        $item = $this->makeSplitItem($location, [
            $pit->id => ['quantity' => 3, 'restock_threshold' => 2],
            $backstock->id => ['quantity' => 10, 'restock_threshold' => null],
        ]);

        $this->assertFalse($item->fresh()->isLowStock());
        $this->assertFalse(Item::lowStock()->whereKey($item->id)->exists());

        // 3 in the Pit, 2 checked out from it: 1 left on the shelf, below the threshold of 2.
        $item->checkouts()->create([
            'user_id' => $admin->id,
            'storage_location_id' => $pit->id,
            'quantity' => 2,
            'checked_out_at' => now(),
        ]);

        $this->assertTrue($item->fresh()->isLowStock());
        $this->assertEquals([$pit->id], $item->fresh()->lowStockLocations()->pluck('id')->all());
        $this->assertTrue(Item::lowStock()->whereKey($item->id)->exists());

        // Tracking-only checkouts don't count.
        $tracked = $this->makeSplitItem($location, [
            $pit->id => ['quantity' => 3, 'restock_threshold' => 2],
        ], ['name' => 'Tracked']);
        $tracked->checkouts()->create([
            'user_id' => $admin->id,
            'storage_location_id' => $pit->id,
            'quantity' => 2,
            'checked_out_at' => now(),
            'is_tracking_only' => true,
        ]);
        $this->assertFalse($tracked->fresh()->isLowStock());
        $this->assertFalse(Item::lowStock()->whereKey($tracked->id)->exists());
    }

    public function test_checking_out_and_returning_stock_triggers_location_low_stock_alerts(): void
    {
        Notification::fake();
        [$admin, $location, $pit, $backstock] = $this->makeLocationWithStorage();
        $item = $this->makeSplitItem($location, [
            $pit->id => ['quantity' => 3, 'restock_threshold' => 2],
            $backstock->id => ['quantity' => 10, 'restock_threshold' => null],
        ]);

        $this->actingAs($admin)->post(route('locations.items.checkout', [$location, $item]), [
            'quantity' => 2,
            'storage_location_id' => $pit->id,
        ])->assertSessionHasNoErrors();

        Notification::assertSentToTimes($admin, LowStockNotification::class, 1);
        Notification::assertSentTo($admin, LowStockNotification::class, fn ($n) => $n->storageLocation?->id === $pit->id && $n->alertQuantity === 1);

        $checkout = $item->activeCheckouts()->firstOrFail();
        $this->actingAs($admin)->post(route('locations.items.checkin', [$location, $item, $checkout]))->assertSessionHasNoErrors();

        // Returning it ends the episode, so the next check-out alerts again.
        $this->assertNull(DB::table('item_storage_location')->where('item_id', $item->id)->where('storage_location_id', $pit->id)->value('low_stock_notified_at'));
    }

    public function test_inventory_count_sends_one_combined_low_stock_alert(): void
    {
        Notification::fake();
        [$admin, $location, $pit, $backstock] = $this->makeLocationWithStorage();
        $bolt = $location->items()->create(['name' => 'Bolt', 'quantity_on_hand' => 10, 'restock_threshold' => 5, 'consumable' => true]);
        $nut = $location->items()->create(['name' => 'Nut', 'quantity_on_hand' => 10, 'restock_threshold' => 5, 'consumable' => true]);
        $belt = $this->makeSplitItem($location, [
            $pit->id => ['quantity' => 5, 'restock_threshold' => 3],
            $backstock->id => ['quantity' => 5, 'restock_threshold' => null],
        ]);
        $fine = $location->items()->create(['name' => 'Washer', 'quantity_on_hand' => 10, 'restock_threshold' => 5, 'consumable' => true]);

        $this->actingAs($admin)->post(route('locations.items.inventory.store', $location), [
            'counts' => [$bolt->id => 1, $nut->id => 2, $fine->id => 9],
            'location_counts' => [$belt->id => [$pit->id => 1]],
        ])->assertSessionHasNoErrors();

        Notification::assertNotSentTo($admin, LowStockNotification::class);
        Notification::assertSentToTimes($admin, LowStockBatchNotification::class, 1);
        Notification::assertSentTo($admin, LowStockBatchNotification::class, function (LowStockBatchNotification $n) use ($belt, $pit) {
            $names = collect($n->entries)->pluck('item_name')->sort()->values()->all();

            return $n->context === 'inventory count'
                && $names === ['Bolt', 'Nut', 'Spare Belt']
                && collect($n->entries)->firstWhere('item_id', $belt->id)['storage_location_id'] === $pit->id;
        });

        // Reported items aren't reported again by the next count while they stay low.
        $this->actingAs($admin)->post(route('locations.items.inventory.store', $location), [
            'counts' => [$bolt->id => 0],
        ])->assertSessionHasNoErrors();
        Notification::assertSentToTimes($admin, LowStockBatchNotification::class, 1);
    }

    public function test_bulk_import_sends_one_combined_low_stock_alert(): void
    {
        Notification::fake();
        [$admin, $location] = $this->makeLocationWithStorage();
        $bolt = $location->items()->create(['name' => 'Bolt', 'quantity_on_hand' => 10, 'restock_threshold' => 5, 'consumable' => true]);
        $nut = $location->items()->create(['name' => 'Nut', 'quantity_on_hand' => 10, 'restock_threshold' => 5, 'consumable' => true]);

        $results = app(\App\Services\ItemImportService::class)->executeImport([
            ['row_index' => 0, 'mapped' => ['name' => 'Bolt', 'quantity_on_hand' => '1']],
            ['row_index' => 1, 'mapped' => ['name' => 'Nut', 'quantity_on_hand' => '2']],
        ], [], $location, $admin);

        $this->assertEquals(2, $results['updated']);
        $this->assertEquals(1, $bolt->fresh()->quantity_on_hand);
        Notification::assertNotSentTo($admin, LowStockNotification::class);
        Notification::assertSentToTimes($admin, LowStockBatchNotification::class, 1);
        Notification::assertSentTo($admin, LowStockBatchNotification::class, fn ($n) => $n->context === 'bulk import' && count($n->entries) === 2);
    }

    public function test_purchase_order_receipt_goes_into_the_chosen_storage_location(): void
    {
        [$admin, $location, $pit, $backstock] = $this->makeLocationWithStorage();
        $item = $this->makeSplitItem($location, [
            $pit->id => ['quantity' => 2],
            $backstock->id => ['quantity' => 5],
        ]);
        [$order, $orderItem] = $this->makeOrderFor($admin, $location, $item, 10);

        $this->actingAs($admin)->get(route('locations.purchase-orders.receive', [$location, $order]))
            ->assertInertia(fn ($page) => $page
                ->where('order.items.0.default_storage_location_id', $backstock->id)
                ->has('order.items.0.storage_location_choices', 2));

        $this->actingAs($admin)->post(route('locations.purchase-orders.process-receive', [$location, $order]), [
            'items' => [['id' => $orderItem->id, 'quantity_to_receive' => 4, 'storage_location_id' => $pit->id]],
        ])->assertSessionHasNoErrors();

        $this->assertEquals(11, $item->fresh()->quantity_on_hand);
        $this->assertDatabaseHas('item_storage_location', ['item_id' => $item->id, 'storage_location_id' => $pit->id, 'quantity' => 6]);
        $this->assertDatabaseHas('item_storage_location', ['item_id' => $item->id, 'storage_location_id' => $backstock->id, 'quantity' => 5]);
    }

    public function test_purchase_order_receipt_rejects_a_location_the_item_is_not_in(): void
    {
        [$admin, $location, $pit, $backstock, $robot] = $this->makeLocationWithStorage();
        $item = $this->makeSplitItem($location, [
            $pit->id => ['quantity' => 2],
            $backstock->id => ['quantity' => 5],
        ]);
        [$order, $orderItem] = $this->makeOrderFor($admin, $location, $item, 10);

        $this->actingAs($admin)->post(route('locations.purchase-orders.process-receive', [$location, $order]), [
            'items' => [['id' => $orderItem->id, 'quantity_to_receive' => 4, 'storage_location_id' => $robot->id]],
        ])->assertSessionHasErrors('items.0.storage_location_id');

        $this->assertEquals(7, $item->fresh()->quantity_on_hand);
        $this->assertEquals(0, $orderItem->fresh()->quantity_received);
    }

    public function test_transfer_merge_goes_into_the_chosen_storage_location(): void
    {
        [$admin, $location, $pit, $backstock] = $this->makeLocationWithStorage();
        [$transfer, $transferItem] = $this->makeApprovedTransferInto($location, 3);
        $item = $this->makeSplitItem($location, [
            $pit->id => ['quantity' => 2],
            $backstock->id => ['quantity' => 5],
        ]);

        $this->actingAs($admin)->post(route('locations.transfers.complete', [$location, $transfer]), [
            'items' => [[
                'transfer_item_id' => $transferItem->id,
                'completion_option' => 'merge_manual',
                'merge_with_item_id' => $item->id,
                'destination_storage_location_id' => $pit->id,
            ]],
        ])->assertSessionHasNoErrors();

        $this->assertEquals('completed', $transfer->fresh()->status);
        $this->assertEquals(10, $item->fresh()->quantity_on_hand);
        $this->assertDatabaseHas('item_storage_location', ['item_id' => $item->id, 'storage_location_id' => $pit->id, 'quantity' => 5]);
        $this->assertEquals($pit->id, $transferItem->fresh()->destination_storage_location_id);
    }

    public function test_transfer_new_item_ignores_a_storage_location(): void
    {
        [$admin, $location, $pit] = $this->makeLocationWithStorage();
        [$transfer, $transferItem] = $this->makeApprovedTransferInto($location, 3);

        $this->actingAs($admin)->post(route('locations.transfers.complete', [$location, $transfer]), [
            'items' => [[
                'transfer_item_id' => $transferItem->id,
                'completion_option' => 'create_new',
                'new_item_name' => 'Incoming Gear',
                'destination_storage_location_id' => $pit->id,
            ]],
        ])->assertSessionHasNoErrors();

        $newItem = Item::where('location_id', $location->id)->where('name', 'Incoming Gear')->firstOrFail();
        $this->assertEquals(3, $newItem->quantity_on_hand);
        $this->assertEquals(0, $newItem->storageLocations()->count());
        $this->assertNull($transferItem->fresh()->destination_storage_location_id);
    }

    public function test_transfer_rejects_a_storage_location_from_another_team(): void
    {
        [$admin, $location, $pit, $backstock] = $this->makeLocationWithStorage();
        [$transfer, $transferItem, $sourceLocation] = $this->makeApprovedTransferInto($location, 3);
        $foreign = $sourceLocation->storageLocations()->create(['name' => 'Their Shelf']);
        $item = $this->makeSplitItem($location, [
            $pit->id => ['quantity' => 2],
            $backstock->id => ['quantity' => 5],
        ]);

        $this->actingAs($admin)->post(route('locations.transfers.complete', [$location, $transfer]), [
            'items' => [[
                'transfer_item_id' => $transferItem->id,
                'completion_option' => 'merge_manual',
                'merge_with_item_id' => $item->id,
                'destination_storage_location_id' => $foreign->id,
            ]],
        ])->assertSessionHasErrors('items.0.destination_storage_location_id');

        $this->assertNotEquals('completed', $transfer->fresh()->status);
    }

    public function test_unreceiving_takes_stock_back_out_of_the_locations_it_was_received_into(): void
    {
        [$admin, $location, $pit, $backstock] = $this->makeLocationWithStorage();
        $item = $this->makeSplitItem($location, [
            $pit->id => ['quantity' => 2],
            $backstock->id => ['quantity' => 5],
        ]);
        [$order, $orderItem] = $this->makeOrderFor($admin, $location, $item, 10);

        // Two receipts: 3 into the Pit, then 4 into Backstock.
        $this->actingAs($admin)->post(route('locations.purchase-orders.process-receive', [$location, $order]), [
            'items' => [['id' => $orderItem->id, 'quantity_to_receive' => 3, 'storage_location_id' => $pit->id]],
        ])->assertSessionHasNoErrors();
        $this->actingAs($admin)->post(route('locations.purchase-orders.process-receive', [$location, $order]), [
            'items' => [['id' => $orderItem->id, 'quantity_to_receive' => 4, 'storage_location_id' => $backstock->id]],
        ])->assertSessionHasNoErrors();
        // Pit 5, Backstock 9.

        // Un-receive 5: the latest receipt (4 into Backstock) first, then 1 from the Pit.
        $this->actingAs($admin)->post(route('locations.purchase-orders.process-unreceive', [$location, $order]), [
            'items' => [['id' => $orderItem->id, 'quantity_to_unreceive' => 5]],
        ])->assertSessionHasNoErrors();

        $this->assertEquals(9, $item->fresh()->quantity_on_hand);
        $this->assertDatabaseHas('item_storage_location', ['item_id' => $item->id, 'storage_location_id' => $backstock->id, 'quantity' => 5]);
        $this->assertDatabaseHas('item_storage_location', ['item_id' => $item->id, 'storage_location_id' => $pit->id, 'quantity' => 4]);

        // Un-receive the last 2: only 2 of the Pit receipt remain un-received, so they come from the Pit.
        $this->actingAs($admin)->post(route('locations.purchase-orders.process-unreceive', [$location, $order]), [
            'items' => [['id' => $orderItem->id, 'quantity_to_unreceive' => 2]],
        ])->assertSessionHasNoErrors();

        $this->assertEquals(7, $item->fresh()->quantity_on_hand);
        $this->assertDatabaseHas('item_storage_location', ['item_id' => $item->id, 'storage_location_id' => $pit->id, 'quantity' => 2]);
        $this->assertDatabaseHas('item_storage_location', ['item_id' => $item->id, 'storage_location_id' => $backstock->id, 'quantity' => 5]);
        $this->assertEquals(0, $orderItem->fresh()->quantity_received);
    }

    public function test_unreceiving_falls_back_to_other_locations_when_received_stock_is_no_longer_on_the_shelf(): void
    {
        [$admin, $location, $pit, $backstock] = $this->makeLocationWithStorage();
        $item = $this->makeSplitItem($location, [
            $pit->id => ['quantity' => 0],
            $backstock->id => ['quantity' => 5],
        ]);
        [$order, $orderItem] = $this->makeOrderFor($admin, $location, $item, 10);

        $this->actingAs($admin)->post(route('locations.purchase-orders.process-receive', [$location, $order]), [
            'items' => [['id' => $orderItem->id, 'quantity_to_receive' => 3, 'storage_location_id' => $pit->id]],
        ])->assertSessionHasNoErrors();
        // 2 of the 3 received into the Pit have since been checked out.
        $item->checkouts()->create(['user_id' => $admin->id, 'storage_location_id' => $pit->id, 'quantity' => 2, 'checked_out_at' => now()]);

        $this->actingAs($admin)->post(route('locations.purchase-orders.process-unreceive', [$location, $order]), [
            'items' => [['id' => $orderItem->id, 'quantity_to_unreceive' => 3]],
        ])->assertSessionHasNoErrors();

        $this->assertEquals(5, $item->fresh()->quantity_on_hand);
        $this->assertDatabaseHas('item_storage_location', ['item_id' => $item->id, 'storage_location_id' => $pit->id, 'quantity' => 2]);
        $this->assertDatabaseHas('item_storage_location', ['item_id' => $item->id, 'storage_location_id' => $backstock->id, 'quantity' => 3]);
    }

    public function test_single_item_transfer_completion_goes_into_the_chosen_location(): void
    {
        [$admin, $location, $pit, $backstock] = $this->makeLocationWithStorage();
        [$transfer] = $this->makeApprovedTransferInto($location, 3);
        $item = $this->makeSplitItem($location, [
            $pit->id => ['quantity' => 2],
            $backstock->id => ['quantity' => 5],
        ]);

        $this->actingAs($admin)->get(route('locations.transfers.show', [$location, $transfer]))
            ->assertInertia(fn ($page) => $page
                ->missing('storageLocations')
                ->where('destinationItems.0.default_storage_location_id', $backstock->id));

        $this->actingAs($admin)->post(route('locations.transfers.complete', [$location, $transfer]), [
            'completion_option' => 'merge_manual',
            'merge_with_item_id' => $item->id,
            'destination_storage_location_id' => $pit->id,
        ])->assertSessionHasNoErrors();

        $this->assertEquals('completed', $transfer->fresh()->status);
        $this->assertDatabaseHas('item_storage_location', ['item_id' => $item->id, 'storage_location_id' => $pit->id, 'quantity' => 5]);
    }

    public function test_receiver_approval_saves_the_chosen_location_and_completion_uses_it(): void
    {
        [$admin, $location, $pit, $backstock] = $this->makeLocationWithStorage();
        $item = $this->makeSplitItem($location, [
            $pit->id => ['quantity' => 2],
            $backstock->id => ['quantity' => 5],
        ]);
        $sourceLocation = Location::factory()->create();
        $sender = User::factory()->create();
        $sourceLocation->addUser($sender, 'admin');
        $sourceItem = $sourceLocation->items()->create(['name' => 'Gear', 'quantity_on_hand' => 10, 'consumable' => false]);
        $transfer = Transfer::create([
            'source_location_id' => $sourceLocation->id,
            'destination_location_id' => $location->id,
            'status' => 'pending',
            'quantity_requested' => 3,
            'requested_by_user_id' => $sender->id,
            'is_trusted_transfer' => false,
            'join_token' => Transfer::generateJoinToken(),
            'join_token_expires_at' => now()->addDays(7),
            'sender_approved_at' => now(),
            'sender_approved_by_user_id' => $sender->id,
        ]);
        TransferItem::create(['transfer_id' => $transfer->id, 'source_item_id' => $sourceItem->id, 'quantity' => 3, 'transfer_type' => 'permanent']);

        // A location belonging to the sender is rejected.
        $foreign = $sourceLocation->storageLocations()->create(['name' => 'Their Shelf']);
        $this->actingAs($admin)->post(route('locations.transfers.receiver-approve', [$location, $transfer]), [
            'completion_option' => 'merge_manual',
            'merge_with_item_id' => $item->id,
            'destination_storage_location_id' => $foreign->id,
        ])->assertSessionHasErrors('destination_storage_location_id');

        $this->actingAs($admin)->post(route('locations.transfers.receiver-approve', [$location, $transfer]), [
            'completion_option' => 'merge_manual',
            'merge_with_item_id' => $item->id,
            'destination_storage_location_id' => $pit->id,
        ])->assertSessionHasNoErrors();

        $transfer->refresh();
        $this->assertEquals($pit->id, $transfer->destination_storage_location_id);

        // Both sides have approved: complete with the saved settings.
        if ($transfer->status !== 'completed') {
            $this->actingAs($admin)->post(route('locations.transfers.complete', [$location, $transfer]), [
                'completion_option' => 'merge_manual',
                'merge_with_item_id' => $item->id,
            ])->assertSessionHasNoErrors();
        }

        $this->assertEquals('completed', $transfer->fresh()->status);
        $this->assertDatabaseHas('item_storage_location', ['item_id' => $item->id, 'storage_location_id' => $pit->id, 'quantity' => 5]);
    }

    public function test_requesting_an_incoming_transfer_can_preset_the_receiving_location(): void
    {
        [$admin, $location, $pit, $backstock] = $this->makeLocationWithStorage();
        $location->update(['require_transfer_approval' => true]);
        $item = $this->makeSplitItem($location, [
            $pit->id => ['quantity' => 2],
            $backstock->id => ['quantity' => 5],
        ]);
        $sourceLocation = Location::factory()->create(['require_transfer_approval' => true]);
        TrustRelationship::create([
            'requester_location_id' => $location->id,
            'requested_location_id' => $sourceLocation->id,
            'status' => 'approved',
            'requested_at' => now(),
            'responded_at' => now(),
            'balance' => 0.00,
        ]);
        $sourceItem = $sourceLocation->items()->create(['name' => 'Gear', 'quantity_on_hand' => 10, 'consumable' => false]);

        $this->actingAs($admin)->post(route('locations.transfers.store', $location), [
            'direction' => 'incoming',
            'other_location_id' => $sourceLocation->id,
            'items' => [[
                'item_id' => $sourceItem->id,
                'quantity' => 3,
                'transfer_type' => 'permanent',
                'completion_option' => 'merge_manual',
                'merge_with_item_id' => $item->id,
                'destination_storage_location_id' => $pit->id,
            ]],
        ])->assertSessionHasNoErrors();

        $this->assertDatabaseHas('transfer_items', ['source_item_id' => $sourceItem->id, 'destination_storage_location_id' => $pit->id]);
    }

    /**
     * Team with a split item, plus a trusted partner team to send to.
     *
     * @return array{0: User, 1: Location, 2: StorageLocation, 3: StorageLocation, 4: StorageLocation, 5: Item, 6: Location}
     */
    private function makeOutgoingSetup(bool $requireApproval = false): array
    {
        [$admin, $location, $pit, $backstock, $robot] = $this->makeLocationWithStorage();
        $location->update(['require_transfer_approval' => $requireApproval]);
        $item = $this->makeSplitItem($location, [
            $pit->id => ['quantity' => 2],
            $backstock->id => ['quantity' => 6],
            $robot->id => ['quantity' => 3],
        ]);
        $partner = Location::factory()->create(['require_transfer_approval' => $requireApproval]);
        TrustRelationship::create([
            'requester_location_id' => $location->id,
            'requested_location_id' => $partner->id,
            'status' => 'approved',
            'requested_at' => now(),
            'responded_at' => now(),
            'balance' => 0.00,
        ]);

        return [$admin, $location, $pit, $backstock, $robot, $item, $partner];
    }

    public function test_new_transfer_page_offers_take_from_choices_for_split_items(): void
    {
        [$admin, $location, $pit, $backstock, , $item] = $this->makeOutgoingSetup();
        $item->checkouts()->create(['user_id' => $admin->id, 'storage_location_id' => $backstock->id, 'quantity' => 1, 'checked_out_at' => now()]);

        $this->actingAs($admin)->get(route('locations.transfers.create', $location))
            ->assertInertia(fn ($page) => $page
                ->where('items.0.source_storage_location_choices', [
                    ['id' => $backstock->id, 'path' => 'Backstock', 'type' => 'bin', 'quantity' => 5],
                    ['id' => $pit->id, 'path' => 'Pit', 'type' => 'bin', 'quantity' => 2],
                ]));
    }

    public function test_outgoing_transfer_takes_stock_from_the_chosen_location(): void
    {
        [$admin, $location, $pit, $backstock, $robot, $item, $partner] = $this->makeOutgoingSetup();

        $this->actingAs($admin)->post(route('locations.transfers.store', $location), [
            'direction' => 'outgoing',
            'other_location_id' => $partner->id,
            'items' => [[
                'item_id' => $item->id,
                'quantity' => 2,
                'transfer_type' => 'permanent',
                'source_storage_location_id' => $pit->id,
            ]],
        ])->assertSessionHasNoErrors();

        $this->assertDatabaseHas('transfer_items', ['source_item_id' => $item->id, 'source_storage_location_id' => $pit->id]);
        $this->assertEquals(9, $item->fresh()->quantity_on_hand);
        $this->assertDatabaseHas('item_storage_location', ['item_id' => $item->id, 'storage_location_id' => $pit->id, 'quantity' => 0]);
        $this->assertDatabaseHas('item_storage_location', ['item_id' => $item->id, 'storage_location_id' => $backstock->id, 'quantity' => 6]);
        $this->assertDatabaseHas('item_storage_location', ['item_id' => $item->id, 'storage_location_id' => $robot->id, 'quantity' => 3]);
    }

    public function test_outgoing_transfer_rejects_a_robot_or_short_source_location(): void
    {
        [$admin, $location, $pit, , $robot, $item, $partner] = $this->makeOutgoingSetup();

        foreach ([[$robot->id, 1], [$pit->id, 3]] as [$sourceId, $quantity]) {
            $this->actingAs($admin)->post(route('locations.transfers.store', $location), [
                'direction' => 'outgoing',
                'other_location_id' => $partner->id,
                'items' => [[
                    'item_id' => $item->id,
                    'quantity' => $quantity,
                    'transfer_type' => 'permanent',
                    'source_storage_location_id' => $sourceId,
                ]],
            ])->assertSessionHasErrors('items.0.source_storage_location_id');
        }

        $this->assertEquals(0, Transfer::count());
        $this->assertEquals(11, $item->fresh()->quantity_on_hand);
    }

    public function test_outgoing_transfer_needing_approval_takes_stock_from_the_chosen_location_on_approval(): void
    {
        [$admin, $location, $pit, $backstock, , $item, $partner] = $this->makeOutgoingSetup(requireApproval: true);

        $this->actingAs($admin)->post(route('locations.transfers.store', $location), [
            'direction' => 'outgoing',
            'other_location_id' => $partner->id,
            'items' => [[
                'item_id' => $item->id,
                'quantity' => 2,
                'transfer_type' => 'permanent',
                'source_storage_location_id' => $pit->id,
            ]],
        ])->assertSessionHasNoErrors();

        $transfer = Transfer::firstOrFail();
        $this->assertEquals(11, $item->fresh()->quantity_on_hand);

        $transfer->update(['status' => 'approved']);
        app(\App\Services\TransferService::class)->adjustInventoryOnApproval($transfer->fresh(), $admin);

        $this->assertEquals(9, $item->fresh()->quantity_on_hand);
        $this->assertDatabaseHas('item_storage_location', ['item_id' => $item->id, 'storage_location_id' => $pit->id, 'quantity' => 0]);
        $this->assertDatabaseHas('item_storage_location', ['item_id' => $item->id, 'storage_location_id' => $backstock->id, 'quantity' => 6]);
    }

    public function test_outgoing_loan_is_checked_out_from_the_chosen_location(): void
    {
        [$admin, $location, $pit, $backstock, , $item, $partner] = $this->makeOutgoingSetup();

        $this->actingAs($admin)->post(route('locations.transfers.store', $location), [
            'direction' => 'outgoing',
            'other_location_id' => $partner->id,
            'items' => [[
                'item_id' => $item->id,
                'quantity' => 2,
                'transfer_type' => 'loan',
                'expected_return_at' => now()->addWeek()->toDateString(),
                'source_storage_location_id' => $pit->id,
            ]],
        ])->assertSessionHasNoErrors();

        $transfer = Transfer::firstOrFail();
        if ($transfer->status === 'approved') {
            $partnerAdmin = User::factory()->create();
            $partner->addUser($partnerAdmin, 'admin');
            $this->actingAs($partnerAdmin)->post(route('locations.transfers.complete', [$partner, $transfer]), [
                'completion_option' => 'create_new',
                'new_item_name' => 'Borrowed Belt',
            ])->assertSessionHasNoErrors();
        }

        $checkout = ItemCheckout::where('item_id', $item->id)->firstOrFail();
        $this->assertEquals($pit->id, $checkout->storage_location_id);
        $this->assertEquals(0, $item->fresh()->availableQuantityAt($pit));
        $this->assertEquals(11, $item->fresh()->quantity_on_hand);
    }

    private function makeMember(Location $location): User
    {
        $member = User::factory()->create();
        $location->addUser($member, 'member');

        return $member;
    }

    public function test_member_can_put_split_stock_on_a_robot_it_is_not_tagged_with(): void
    {
        [, $location, $pit, $backstock] = $this->makeLocationWithStorage();
        $robotB = $location->storageLocations()->create(['name' => 'Robot B', 'type' => 'robot']);
        $item = $this->makeSplitItem($location, [
            $pit->id => ['quantity' => 2],
            $backstock->id => ['quantity' => 6],
        ]);
        $member = $this->makeMember($location);

        $this->actingAs($member)->post(route('locations.items.put-on-robot', [$location, $item]), [
            'robot_storage_location_id' => $robotB->id,
            'quantity' => 3,
        ])->assertSessionHasNoErrors();

        $item->refresh();
        $this->assertEquals(8, $item->quantity_on_hand);
        $this->assertEquals(5, $item->available_quantity);
        // Taken from the fullest location (Backstock), and the robot is now tagged.
        $this->assertDatabaseHas('item_storage_location', ['item_id' => $item->id, 'storage_location_id' => $backstock->id, 'quantity' => 3]);
        $this->assertDatabaseHas('item_storage_location', ['item_id' => $item->id, 'storage_location_id' => $robotB->id, 'quantity' => 3]);
        $this->assertDatabaseHas('stock_movements', ['item_id' => $item->id, 'to_storage_location_id' => $robotB->id, 'quantity' => 3, 'user_id' => $member->id]);
    }

    public function test_putting_a_single_total_item_on_a_robot_starts_tracking_per_location(): void
    {
        [, $location, $pit, , $robot] = $this->makeLocationWithStorage();
        $item = $location->items()->create(['name' => 'Bearing', 'quantity_on_hand' => 10, 'consumable' => false, 'cost' => 4.00]);
        $item->storageLocations()->attach($pit->id);
        $member = $this->makeMember($location);

        $this->actingAs($member)->post(route('locations.items.put-on-robot', [$location, $item]), [
            'robot_storage_location_id' => $robot->id,
            'quantity' => 2,
        ])->assertSessionHasNoErrors();

        $item->refresh();
        $this->assertTrue($item->quantity_split_by_location);
        $this->assertEquals(10, $item->quantity_on_hand);
        $this->assertEquals(8, $item->available_quantity);
        $this->assertDatabaseHas('item_storage_location', ['item_id' => $item->id, 'storage_location_id' => $pit->id, 'quantity' => 8]);
        $this->assertDatabaseHas('item_storage_location', ['item_id' => $item->id, 'storage_location_id' => $robot->id, 'quantity' => 2]);
    }

    public function test_putting_an_untagged_single_total_item_on_a_robot_asks_where_it_came_from(): void
    {
        [, $location, $pit, , $robot] = $this->makeLocationWithStorage();
        $item = $location->items()->create(['name' => 'Bearing', 'quantity_on_hand' => 10, 'consumable' => false]);
        $member = $this->makeMember($location);

        $this->actingAs($member)->post(route('locations.items.put-on-robot', [$location, $item]), [
            'robot_storage_location_id' => $robot->id,
            'quantity' => 2,
        ])->assertSessionHasErrors('from_storage_location_id');

        $item->refresh();
        $this->assertFalse($item->quantity_split_by_location);
        $this->assertEquals(0, $item->storageLocations()->count());

        $this->actingAs($member)->post(route('locations.items.put-on-robot', [$location, $item]), [
            'robot_storage_location_id' => $robot->id,
            'from_storage_location_id' => $pit->id,
            'quantity' => 2,
        ])->assertSessionHasNoErrors();

        $this->assertDatabaseHas('item_storage_location', ['item_id' => $item->id, 'storage_location_id' => $pit->id, 'quantity' => 8]);
        $this->assertDatabaseHas('item_storage_location', ['item_id' => $item->id, 'storage_location_id' => $robot->id, 'quantity' => 2]);
    }

    public function test_put_on_robot_rejects_bad_requests(): void
    {
        [, $location, $pit, $backstock, $robot] = $this->makeLocationWithStorage();
        $item = $this->makeSplitItem($location, [
            $pit->id => ['quantity' => 2],
            $backstock->id => ['quantity' => 1],
        ]);
        $workshop = $location->storageLocations()->create(['name' => 'Workshop']);
        $member = $this->makeMember($location);
        $put = fn (array $data) => $this->actingAs($member)->post(route('locations.items.put-on-robot', [$location, $item]), $data);

        // Not a robot
        $put(['robot_storage_location_id' => $pit->id, 'quantity' => 1])->assertSessionHasErrors('robot_storage_location_id');
        // More than available
        $put(['robot_storage_location_id' => $robot->id, 'quantity' => 4])->assertSessionHasErrors('quantity');
        // No single location can cover 3 (Pit 2, Backstock 1)
        $put(['robot_storage_location_id' => $robot->id, 'quantity' => 3])->assertSessionHasErrors('from_storage_location_id');
        // Not one of the item's locations
        $put(['robot_storage_location_id' => $robot->id, 'from_storage_location_id' => $workshop->id, 'quantity' => 1])->assertSessionHasErrors('from_storage_location_id');

        $this->assertEquals(0, StockMovement::count());
    }

    public function test_item_page_offers_put_on_robot_to_members(): void
    {
        [, $location, , , $robot] = $this->makeLocationWithStorage();
        $item = $location->items()->create(['name' => 'Bearing', 'quantity_on_hand' => 10, 'consumable' => false]);
        $member = $this->makeMember($location);

        $this->actingAs($member)->get(route('locations.items.show', [$location, $item]))
            ->assertInertia(fn ($page) => $page
                ->where('canCheckoutItems', true)
                ->where('robots', [['id' => $robot->id, 'path' => 'Robot 2024']])
                ->has('spareStorageLocations', 2));
    }

    public function test_member_can_take_stock_off_a_robot_back_to_storage(): void
    {
        [, $location, $pit, $backstock, $robot] = $this->makeLocationWithStorage();
        $item = $this->makeSplitItem($location, [
            $pit->id => ['quantity' => 2],
            $backstock->id => ['quantity' => 6],
            $robot->id => ['quantity' => 3],
        ]);
        $member = $this->makeMember($location);

        // Default destination: the item's fullest storage location (Backstock).
        $this->actingAs($member)->post(route('locations.items.take-off-robot', [$location, $item]), [
            'robot_storage_location_id' => $robot->id,
            'outcome' => 'storage',
            'quantity' => 2,
        ])->assertSessionHasNoErrors();

        $item->refresh();
        $this->assertEquals(11, $item->quantity_on_hand);
        $this->assertEquals(10, $item->available_quantity);
        $this->assertDatabaseHas('item_storage_location', ['item_id' => $item->id, 'storage_location_id' => $robot->id, 'quantity' => 1]);
        $this->assertDatabaseHas('item_storage_location', ['item_id' => $item->id, 'storage_location_id' => $backstock->id, 'quantity' => 8]);
        $this->assertDatabaseHas('stock_movements', ['item_id' => $item->id, 'from_storage_location_id' => $robot->id, 'to_storage_location_id' => $backstock->id, 'quantity' => 2, 'user_id' => $member->id]);

        // A storage location the item isn't kept in yet gets added.
        $workshop = $location->storageLocations()->create(['name' => 'Workshop']);
        $this->actingAs($member)->post(route('locations.items.take-off-robot', [$location, $item]), [
            'robot_storage_location_id' => $robot->id,
            'outcome' => 'storage',
            'to_storage_location_id' => $workshop->id,
            'quantity' => 1,
        ])->assertSessionHasNoErrors();
        $this->assertDatabaseHas('item_storage_location', ['item_id' => $item->id, 'storage_location_id' => $workshop->id, 'quantity' => 1]);
    }

    public function test_member_can_remove_broken_stock_from_a_robot(): void
    {
        [, $location, $pit, , $robot] = $this->makeLocationWithStorage();
        $item = $this->makeSplitItem($location, [
            $pit->id => ['quantity' => 2],
            $robot->id => ['quantity' => 3],
        ]);
        $member = $this->makeMember($location);

        $this->actingAs($member)->post(route('locations.items.take-off-robot', [$location, $item]), [
            'robot_storage_location_id' => $robot->id,
            'outcome' => 'discard',
            'quantity' => 1,
            'reason' => 'stripped teeth',
        ])->assertSessionHasNoErrors();

        $item->refresh();
        $this->assertEquals(4, $item->quantity_on_hand);
        $this->assertEquals(2, $item->available_quantity);
        $this->assertDatabaseHas('item_storage_location', ['item_id' => $item->id, 'storage_location_id' => $robot->id, 'quantity' => 2]);
        $this->assertDatabaseHas('item_history', ['item_id' => $item->id, 'event_type' => 'stock_adjustment', 'quantity_change' => -1, 'notes' => 'stripped teeth']);
        $this->assertDatabaseHas('stock_movements', ['item_id' => $item->id, 'from_storage_location_id' => $robot->id, 'to_storage_location_id' => null, 'quantity' => 1]);
    }

    public function test_take_off_robot_rejects_bad_requests(): void
    {
        [, $location, $pit, , $robot] = $this->makeLocationWithStorage();
        $item = $this->makeSplitItem($location, [
            $pit->id => ['quantity' => 2],
            $robot->id => ['quantity' => 1],
        ]);
        $robotB = $location->storageLocations()->create(['name' => 'Robot B', 'type' => 'robot']);
        $robotOnly = $this->makeSplitItem($location, [$robot->id => ['quantity' => 1]], ['name' => 'Robot-only']);
        $member = $this->makeMember($location);
        $take = fn (Item $target, array $data) => $this->actingAs($member)->post(route('locations.items.take-off-robot', [$location, $target]), $data + ['outcome' => 'storage']);

        // A robot that doesn't have it
        $take($item, ['robot_storage_location_id' => $robotB->id, 'quantity' => 1])->assertSessionHasErrors('robot_storage_location_id');
        // More than is on the robot
        $take($item, ['robot_storage_location_id' => $robot->id, 'quantity' => 2])->assertSessionHasErrors('quantity');
        // Back "to" another robot
        $take($item, ['robot_storage_location_id' => $robot->id, 'to_storage_location_id' => $robotB->id, 'quantity' => 1])->assertSessionHasErrors('to_storage_location_id');
        // Robot-only item with no storage location: must say where it's going
        $take($robotOnly, ['robot_storage_location_id' => $robot->id, 'quantity' => 1])->assertSessionHasErrors('to_storage_location_id');

        $this->assertEquals(0, StockMovement::count());
    }

    public function test_member_can_take_parts_off_from_the_robot_page(): void
    {
        [, $location, $pit, $backstock, $robot] = $this->makeLocationWithStorage();
        $item = $this->makeSplitItem($location, [
            $pit->id => ['quantity' => 2],
            $backstock->id => ['quantity' => 6],
            $robot->id => ['quantity' => 3],
        ]);
        $member = $this->makeMember($location);
        $robotPage = route('locations.robots.show', [$location, $robot]);

        $this->actingAs($member)->get($robotPage)
            ->assertInertia(fn ($page) => $page
                ->where('canCheckoutItems', true)
                ->has("itemStorageLocations.{$item->id}", 2)
                ->has('spareStorageLocations', 2));

        $this->actingAs($member)
            ->from($robotPage)
            ->post(route('locations.items.take-off-robot', [$location, $item]), [
                'robot_storage_location_id' => $robot->id,
                'outcome' => 'storage',
                'to_storage_location_id' => $pit->id,
                'quantity' => 1,
                'redirect' => 'back',
            ])
            ->assertSessionHasNoErrors()
            ->assertRedirect($robotPage);

        $this->assertDatabaseHas('item_storage_location', ['item_id' => $item->id, 'storage_location_id' => $robot->id, 'quantity' => 2]);
        $this->assertDatabaseHas('item_storage_location', ['item_id' => $item->id, 'storage_location_id' => $pit->id, 'quantity' => 3]);
    }

    /**
     * @return array{0: PurchaseOrder, 1: PurchaseOrderItem}
     */
    private function makeOrderFor(User $admin, Location $location, Item $item, int $quantity): array
    {
        $vendor = Vendor::factory()->create(['location_id' => $location->id]);
        $order = PurchaseOrder::factory()->create([
            'location_id' => $location->id,
            'vendor_id' => $vendor->id,
            'status' => PurchaseOrder::STATUS_ORDERED,
            'ordered_by' => $admin->id,
        ]);
        $orderItem = PurchaseOrderItem::factory()->create([
            'purchase_order_id' => $order->id,
            'item_id' => $item->id,
            'item_name' => $item->name,
            'quantity_ordered' => $quantity,
            'quantity_received' => 0,
        ]);

        return [$order, $orderItem];
    }

    /**
     * An approved permanent transfer of $quantity of a new source item into $destination.
     *
     * @return array{0: Transfer, 1: TransferItem, 2: Location}
     */
    private function makeApprovedTransferInto(Location $destination, int $quantity): array
    {
        $sourceLocation = Location::factory()->create();
        TrustRelationship::create([
            'requester_location_id' => $sourceLocation->id,
            'requested_location_id' => $destination->id,
            'status' => 'approved',
            'requested_at' => now(),
            'responded_at' => now(),
            'balance' => 0.00,
        ]);
        $sourceItem = $sourceLocation->items()->create(['name' => 'Gear', 'quantity_on_hand' => 10, 'consumable' => false]);
        $requester = User::factory()->create();
        $sourceLocation->addUser($requester, 'admin');

        $transfer = Transfer::create([
            'source_location_id' => $sourceLocation->id,
            'destination_location_id' => $destination->id,
            'status' => 'approved',
            'quantity_requested' => $quantity,
            'quantity_approved' => $quantity,
            'requested_by_user_id' => $requester->id,
            'approved_by_user_id' => $requester->id,
        ]);
        $transferItem = TransferItem::create([
            'transfer_id' => $transfer->id,
            'source_item_id' => $sourceItem->id,
            'quantity' => $quantity,
            'transfer_type' => 'permanent',
        ]);

        return [$transfer, $transferItem, $sourceLocation];
    }

    public function test_low_stock_alerts_are_tracked_per_location_and_rearm_after_restock(): void
    {
        Notification::fake();
        [$admin, $location, $pit, $backstock] = $this->makeLocationWithStorage();
        $item = $this->makeSplitItem($location, [
            $pit->id => ['quantity' => 3, 'restock_threshold' => 2],
            $backstock->id => ['quantity' => 3, 'restock_threshold' => 2],
        ]);

        // Pit goes low: one alert, for the Pit.
        $item->adjustLocationQuantity($pit, -1);
        Notification::assertSentToTimes($admin, LowStockNotification::class, 1);
        Notification::assertSentTo($admin, LowStockNotification::class, fn ($n) => $n->storageLocation?->id === $pit->id && $n->alertQuantity === 2);

        // Pit drops further: still the same episode, no new alert.
        $item->fresh()->adjustLocationQuantity($pit, -1);
        Notification::assertSentToTimes($admin, LowStockNotification::class, 1);

        // Backstock goes low while Pit is still low: it gets its own alert.
        $item->fresh()->adjustLocationQuantity($backstock, -1);
        Notification::assertSentToTimes($admin, LowStockNotification::class, 2);

        // Restock the Pit, then it drops again: a new episode, so a new alert.
        $item->fresh()->adjustLocationQuantity($pit, 5);
        $item->fresh()->adjustLocationQuantity($pit, -5);
        Notification::assertSentToTimes($admin, LowStockNotification::class, 3);
    }

    public function test_purchase_order_receipt_rearms_the_item_wide_low_stock_alert(): void
    {
        Notification::fake();
        $admin = User::factory()->create();
        $location = Location::factory()->create();
        $location->addUser($admin, 'admin');
        $item = $location->items()->create(['name' => 'Bolt', 'quantity_on_hand' => 3, 'restock_threshold' => 2, 'consumable' => true]);

        $item->adjustQuantity(-2);
        $this->assertNotNull($item->fresh()->last_low_stock_notification_sent_at);

        $vendor = Vendor::factory()->create(['location_id' => $location->id]);
        $order = PurchaseOrder::factory()->create([
            'location_id' => $location->id,
            'vendor_id' => $vendor->id,
            'status' => PurchaseOrder::STATUS_ORDERED,
            'ordered_by' => $admin->id,
        ]);
        $orderItem = PurchaseOrderItem::factory()->create([
            'purchase_order_id' => $order->id,
            'item_id' => $item->id,
            'item_name' => $item->name,
            'quantity_ordered' => 10,
            'quantity_received' => 0,
        ]);
        $this->actingAs($admin)->post(route('locations.purchase-orders.process-receive', [$location, $order]), [
            'items' => [['id' => $orderItem->id, 'quantity_to_receive' => 10]],
        ])->assertSessionHasNoErrors();

        $this->assertNull($item->fresh()->last_low_stock_notification_sent_at);

        $item->fresh()->adjustQuantity(-10);
        Notification::assertSentToTimes($admin, LowStockNotification::class, 2);
    }

    public function test_weekly_summary_includes_items_low_at_a_single_location(): void
    {
        Notification::fake();
        [$admin, $location, $pit, $backstock] = $this->makeLocationWithStorage();
        $this->makeSplitItem($location, [
            $pit->id => ['quantity' => 1, 'restock_threshold' => 2],
            $backstock->id => ['quantity' => 50, 'restock_threshold' => null],
        ], ['restock_threshold' => 5]);

        $this->artisan('notifications:generate-weekly-low-stock-summary')->assertSuccessful();

        Notification::assertSentTo($admin, WeeklyLowStockSummaryNotification::class);
    }

    public function test_available_quantity_scopes_exclude_robot_stock(): void
    {
        [, $location, , , $robot] = $this->makeLocationWithStorage();
        $item = $this->makeSplitItem($location, [$robot->id => ['quantity' => 4]], ['restock_threshold' => 1]);

        $this->assertFalse(Item::whereHasPositiveAvailableQuantity()->whereKey($item->id)->exists());
        $this->assertTrue(Item::lowAvailableStockAgainstThreshold()->whereKey($item->id)->exists());
    }

    public function test_per_location_restock_threshold_can_be_set_on_create(): void
    {
        [$admin, $location, $pit, $backstock] = $this->makeLocationWithStorage();

        $response = $this->actingAs($admin)->post(route('locations.items.store', $location), [
            'name' => 'Spare Belt',
            'quantity_on_hand' => 5,
            'consumable' => false,
            'storage_location_ids' => [$pit->id, $backstock->id],
            'quantity_split_by_location' => true,
            'storage_location_quantities' => [
                $pit->id => 1,
                $backstock->id => 4,
            ],
            'storage_location_thresholds' => [
                $pit->id => 2,
                $backstock->id => '',
            ],
        ]);

        $response->assertRedirect();

        $item = Item::where('name', 'Spare Belt')->firstOrFail();
        $this->assertDatabaseHas('item_storage_location', [
            'item_id' => $item->id,
            'storage_location_id' => $pit->id,
            'restock_threshold' => 2,
        ]);
        $this->assertDatabaseHas('item_storage_location', [
            'item_id' => $item->id,
            'storage_location_id' => $backstock->id,
            'restock_threshold' => null,
        ]);
    }

    public function test_per_location_restock_threshold_can_be_updated(): void
    {
        [$admin, $location, $pit, $backstock] = $this->makeLocationWithStorage();

        $item = $location->items()->create([
            'name' => 'Spare Belt',
            'quantity_on_hand' => 5,
            'consumable' => false,
            'quantity_split_by_location' => true,
        ]);
        $item->storageLocations()->attach([
            $pit->id => ['quantity' => 1, 'restock_threshold' => 2],
            $backstock->id => ['quantity' => 4, 'restock_threshold' => null],
        ]);

        $response = $this->actingAs($admin)->patch(route('locations.items.update', [$location, $item]), [
            'name' => 'Spare Belt',
            'quantity_on_hand' => 5,
            'consumable' => false,
            'storage_location_ids' => [$pit->id, $backstock->id],
            'quantity_split_by_location' => true,
            'storage_location_quantities' => [
                $pit->id => 1,
                $backstock->id => 4,
            ],
            'storage_location_thresholds' => [
                $pit->id => '',
                $backstock->id => 3,
            ],
        ]);

        $response->assertRedirect();

        $this->assertDatabaseHas('item_storage_location', [
            'item_id' => $item->id,
            'storage_location_id' => $pit->id,
            'restock_threshold' => null,
        ]);
        $this->assertDatabaseHas('item_storage_location', [
            'item_id' => $item->id,
            'storage_location_id' => $backstock->id,
            'restock_threshold' => 3,
        ]);
    }
    // ── Review fixes (PR #227) ──────────────────────────────────────────

    public function test_pending_transfer_reserves_stock_at_its_source_location(): void
    {
        [$admin, $location, $pit, $backstock, $robot, $item, $partner] = $this->makeOutgoingSetup(requireApproval: true);

        // Pending transfer takes all 6 from Backstock.
        $this->actingAs($admin)->post(route('locations.transfers.store', $location), [
            'direction' => 'outgoing',
            'other_location_id' => $partner->id,
            'items' => [['item_id' => $item->id, 'quantity' => 6, 'transfer_type' => 'permanent', 'source_storage_location_id' => $backstock->id]],
        ])->assertSessionHasNoErrors();
        $this->assertDatabaseHas('transfers', ['source_location_id' => $location->id, 'status' => 'pending']);

        $item = $item->fresh();
        $this->assertEquals(0, $item->availableQuantityAt($backstock));
        $this->assertEquals(2, $item->availableQuantityAt($pit));

        // A second transfer can't take the same stock from Backstock...
        $this->actingAs($admin)->post(route('locations.transfers.store', $location), [
            'direction' => 'outgoing',
            'other_location_id' => $partner->id,
            'items' => [['item_id' => $item->id, 'quantity' => 1, 'transfer_type' => 'permanent', 'source_storage_location_id' => $backstock->id]],
        ])->assertSessionHasErrors('items.0.source_storage_location_id');

        // ...and it can't be moved onto a robot or elsewhere either.
        $this->expectException(ValidationException::class);
        app(\App\Services\ItemStockMoveService::class)->moveQuantity($item, $backstock, $robot, 1, $admin);
    }

    public function test_checkouts_made_before_an_item_was_split_move_to_its_home_location(): void
    {
        [$admin, $location, $pit, , $robot] = $this->makeLocationWithStorage();
        $item = $location->items()->create(['name' => 'Bearing', 'quantity_on_hand' => 10, 'consumable' => false]);
        $item->storageLocations()->attach($pit->id);
        $checkout = $item->checkouts()->create(['user_id' => $admin->id, 'quantity' => 4, 'checked_out_at' => now()]);

        // Putting 1 on a robot splits the item with all 10 at the Pit.
        $this->actingAs($admin)->post(route('locations.items.put-on-robot', [$location, $item]), [
            'robot_storage_location_id' => $robot->id,
            'quantity' => 1,
        ])->assertSessionHasNoErrors();
        $this->assertEquals($pit->id, $checkout->fresh()->storage_location_id);

        // 5 are physically in the Pit; the 4 checked out still count there.
        $this->actingAs($admin)->post(route('locations.items.inventory.store', $location), [
            'location_counts' => [$item->id => [$pit->id => 5]],
        ])->assertSessionHasNoErrors();

        $this->assertDatabaseHas('item_storage_location', ['item_id' => $item->id, 'storage_location_id' => $pit->id, 'quantity' => 9]);
        $this->assertEquals(10, $item->fresh()->quantity_on_hand);
    }

    public function test_splitting_on_the_item_form_moves_old_checkouts_to_the_fullest_location(): void
    {
        [$admin, $location, $pit, $backstock] = $this->makeLocationWithStorage();
        $item = $location->items()->create(['name' => 'Bearing', 'quantity_on_hand' => 10, 'consumable' => false]);
        $item->storageLocations()->attach($pit->id);
        $checkout = $item->checkouts()->create(['user_id' => $admin->id, 'quantity' => 2, 'checked_out_at' => now()]);

        $this->actingAs($admin)->patch(route('locations.items.update', [$location, $item]), [
            'name' => 'Bearing',
            'quantity_on_hand' => 10,
            'consumable' => false,
            'storage_location_ids' => [$pit->id, $backstock->id],
            'quantity_split_by_location' => true,
            'storage_location_quantities' => [$pit->id => 3, $backstock->id => 7],
        ])->assertSessionHasNoErrors();

        $this->assertEquals($backstock->id, $checkout->fresh()->storage_location_id);
    }

    public function test_creating_an_item_checks_low_stock_after_saving_its_locations(): void
    {
        Notification::fake();
        [$admin, $location, $pit, , $robot] = $this->makeLocationWithStorage();

        $this->actingAs($admin)->post(route('locations.items.store', $location), [
            'name' => 'Swerve Module',
            'quantity_on_hand' => 10,
            'restock_threshold' => 5,
            'consumable' => false,
            'storage_location_ids' => [$pit->id, $robot->id],
            'quantity_split_by_location' => true,
            'storage_location_quantities' => [$pit->id => 2, $robot->id => 8],
            'storage_location_thresholds' => [$pit->id => 3],
        ])->assertSessionHasNoErrors();

        // Item-wide (2 spare <= 5) and the Pit (2 <= 3) are both low.
        Notification::assertSentToTimes($admin, LowStockNotification::class, 2);
    }

    public function test_check_in_keeps_the_checkout_open_when_the_return_move_fails(): void
    {
        [$admin, $location, $pit, $backstock] = $this->makeLocationWithStorage();
        $item = $this->makeSplitItem($location, [
            $pit->id => ['quantity' => 1],
            $backstock->id => ['quantity' => 4],
        ]);
        $checkout = $item->checkouts()->create(['user_id' => $admin->id, 'storage_location_id' => $backstock->id, 'quantity' => 2, 'checked_out_at' => now()]);
        $otherTeamLocation = Location::factory()->create()->storageLocations()->create(['name' => 'Elsewhere']);

        $this->actingAs($admin)->post(route('locations.items.checkin', [$location, $item, $checkout]), [
            'return_storage_location_id' => $otherTeamLocation->id,
        ])->assertSessionHasErrors('return_storage_location_id');

        $this->assertNull($checkout->fresh()->returned_at);
        $this->assertDatabaseHas('item_storage_location', ['item_id' => $item->id, 'storage_location_id' => $backstock->id, 'quantity' => 4]);
    }

    public function test_marking_a_location_as_a_robot_deploys_the_items_stored_only_there(): void
    {
        [$admin, $location] = $this->makeLocationWithStorage();
        $robotA = $location->storageLocations()->create(['name' => 'Robot A']);
        $item = $location->items()->create(['name' => 'Motor', 'quantity_on_hand' => 5, 'consumable' => false]);
        $item->storageLocations()->attach($robotA->id);

        $this->actingAs($admin)->patch(route('locations.storage-locations.update', [$location, $robotA]), [
            'name' => 'Robot A',
            'type' => 'robot',
        ])->assertSessionHasNoErrors();

        $item = $item->fresh();
        $this->assertTrue($item->quantity_split_by_location);
        $this->assertEquals(5, $item->quantity_on_hand);
        $this->assertEquals(5, $item->deployed_quantity);
        $this->assertEquals(0, $item->available_quantity);
        $this->assertDatabaseHas('item_storage_location', ['item_id' => $item->id, 'storage_location_id' => $robotA->id, 'quantity' => 5]);
    }

    public function test_a_location_with_stock_checked_out_cannot_become_a_robot(): void
    {
        [$admin, $location, $pit, $backstock] = $this->makeLocationWithStorage();
        $robotA = $location->storageLocations()->create(['name' => 'Robot A']);
        $drivetrain = $location->storageLocations()->create(['name' => 'Drivetrain', 'parent_id' => $robotA->id]);

        // A single-total item stored only under Robot A, with 2 of 5 checked out.
        $motor = $location->items()->create(['name' => 'Motor', 'quantity_on_hand' => 5, 'consumable' => false]);
        $motor->storageLocations()->attach($drivetrain->id);
        $checkout = $motor->checkouts()->create(['user_id' => $admin->id, 'quantity' => 2, 'checked_out_at' => now()]);

        $this->actingAs($admin)->patch(route('locations.storage-locations.update', [$location, $robotA]), [
            'name' => 'Robot A',
            'type' => 'robot',
        ])->assertSessionHasErrors('type');

        $this->assertEquals('bin', $robotA->fresh()->type);
        $this->assertEquals('bin', $drivetrain->fresh()->type);
        $this->assertFalse($motor->fresh()->quantity_split_by_location);

        // A split item checked out from the Pit blocks the Pit the same way.
        $belt = $this->makeSplitItem($location, [$pit->id => ['quantity' => 5], $backstock->id => ['quantity' => 3]]);
        $belt->checkouts()->create(['user_id' => $admin->id, 'storage_location_id' => $pit->id, 'quantity' => 2, 'checked_out_at' => now()]);
        $this->actingAs($admin)->patch(route('locations.storage-locations.update', [$location, $pit]), [
            'name' => 'Pit',
            'type' => 'robot',
        ])->assertSessionHasErrors('type');

        // Once the motor is checked in, Robot A can become a robot.
        $checkout->markAsReturned();
        $this->actingAs($admin)->patch(route('locations.storage-locations.update', [$location, $robotA]), [
            'name' => 'Robot A',
            'type' => 'robot',
        ])->assertSessionHasNoErrors();
        $this->assertEquals(0, $motor->fresh()->available_quantity);
    }

    public function test_moving_stock_onto_a_robot_respects_item_wide_transfer_reservations(): void
    {
        [$admin, $location, $pit, $backstock, $robot, $item, $partner] = $this->makeOutgoingSetup(requireApproval: true);

        // Pending transfer of all 8 spares with no "Take from" location: reserved item-wide.
        $this->actingAs($admin)->post(route('locations.transfers.store', $location), [
            'direction' => 'outgoing',
            'other_location_id' => $partner->id,
            'items' => [['item_id' => $item->id, 'quantity' => 8, 'transfer_type' => 'permanent']],
        ])->assertSessionHasNoErrors();
        $this->assertEquals(0, $item->fresh()->available_quantity);

        try {
            app(\App\Services\ItemStockMoveService::class)->moveQuantity($item->fresh(), $backstock, $robot, 1, $admin);
            $this->fail('Moving reserved stock onto a robot should be refused.');
        } catch (ValidationException) {
        }
        $this->assertDatabaseHas('item_storage_location', ['item_id' => $item->id, 'storage_location_id' => $backstock->id, 'quantity' => 6]);

        // Moves between shelves don't change what's available, so they're still allowed.
        app(\App\Services\ItemStockMoveService::class)->moveQuantity($item->fresh(), $backstock, $pit, 1, $admin);
        $this->assertDatabaseHas('item_storage_location', ['item_id' => $item->id, 'storage_location_id' => $pit->id, 'quantity' => 3]);
    }

    public function test_receipt_into_the_default_location_is_unreceived_from_the_same_place(): void
    {
        [$admin, $location, $pit, $backstock] = $this->makeLocationWithStorage();
        $item = $this->makeSplitItem($location, [
            $pit->id => ['quantity' => 2],
            $backstock->id => ['quantity' => 5],
        ]);
        [$order, $orderItem] = $this->makeOrderFor($admin, $location, $item, 5);

        // No location chosen: goes into the fullest (Backstock), and that's recorded.
        $this->actingAs($admin)->post(route('locations.purchase-orders.process-receive', [$location, $order]), [
            'items' => [['id' => $orderItem->id, 'quantity_to_receive' => 5]],
        ])->assertSessionHasNoErrors();
        $this->assertDatabaseHas('item_storage_location', ['item_id' => $item->id, 'storage_location_id' => $backstock->id, 'quantity' => 10]);

        // Later the Pit becomes the fullest location.
        $item->fresh()->adjustLocationQuantity($pit, 20, 'Restock');

        $this->actingAs($admin)->post(route('locations.purchase-orders.process-unreceive', [$location, $order]), [
            'items' => [['id' => $orderItem->id, 'quantity_to_unreceive' => 5]],
        ])->assertSessionHasNoErrors();

        $this->assertDatabaseHas('item_storage_location', ['item_id' => $item->id, 'storage_location_id' => $backstock->id, 'quantity' => 5]);
        $this->assertDatabaseHas('item_storage_location', ['item_id' => $item->id, 'storage_location_id' => $pit->id, 'quantity' => 22]);
    }

    public function test_low_stock_command_sends_location_alerts_once_per_episode(): void
    {
        [$admin, $location, $pit, $backstock] = $this->makeLocationWithStorage();
        $item = $this->makeSplitItem($location, [
            $pit->id => ['quantity' => 1, 'restock_threshold' => 3],
            $backstock->id => ['quantity' => 50, 'restock_threshold' => null],
        ], ['restock_threshold' => null]);

        Notification::fake();
        $this->artisan('notifications:generate-low-stock')->assertSuccessful();
        $this->artisan('notifications:generate-low-stock')->assertSuccessful();

        Notification::assertSentToTimes($admin, LowStockNotification::class, 1);
        Notification::assertSentTo($admin, LowStockNotification::class,
            fn (LowStockNotification $notification) => $notification->storageLocation?->id === $pit->id && $notification->item->is($item));
    }

    public function test_import_threshold_change_on_split_item_checks_low_stock(): void
    {
        [$admin, $location, $pit, $backstock] = $this->makeLocationWithStorage();
        $item = $this->makeSplitItem($location, [
            $pit->id => ['quantity' => 2],
            $backstock->id => ['quantity' => 5],
        ], ['restock_threshold' => 1]);

        Notification::fake();
        app(\App\Services\ItemImportService::class)->updateItem($item, ['name' => 'Spare Belt', 'quantity_on_hand' => '7', 'restock_threshold' => '10'], $admin);

        Notification::assertSentTo($admin, LowStockNotification::class);
    }

    public function test_failed_import_row_on_split_item_saves_nothing(): void
    {
        [$admin, $location, , , $robot] = $this->makeLocationWithStorage();
        $item = $this->makeSplitItem($location, [$robot->id => ['quantity' => 3]], ['name' => 'Gyro']);

        try {
            app(\App\Services\ItemImportService::class)->updateItem($item, ['name' => 'Gyro v2', 'quantity_on_hand' => '5'], $admin);
            $this->fail('Expected the import row to fail: the item has no non-robot location.');
        } catch (ValidationException) {
        }

        $this->assertDatabaseHas('items', ['id' => $item->id, 'name' => 'Gyro', 'quantity_on_hand' => 3]);
    }
    public function test_renaming_or_moving_a_location_as_it_becomes_a_robot_still_converts_it(): void
    {
        [$admin, $location, , , $robot] = $this->makeLocationWithStorage();

        // Renamed and made a robot in one save: the path changes too.
        $shelf = $location->storageLocations()->create(['name' => 'Shelf 3']);
        $bracket = $location->storageLocations()->create(['name' => 'Bracket', 'parent_id' => $shelf->id]);
        $motor = $location->items()->create(['name' => 'Motor', 'quantity_on_hand' => 5, 'consumable' => false]);
        $motor->storageLocations()->attach($shelf->id);

        $this->actingAs($admin)->patch(route('locations.storage-locations.update', [$location, $shelf]), [
            'name' => 'Robot A',
            'type' => 'robot',
        ])->assertSessionHasNoErrors();

        $this->assertEquals('robot', $bracket->fresh()->type);
        $this->assertEquals(0, $motor->fresh()->available_quantity);

        // Moved under a robot: the saving hook makes it a robot and its path changes.
        $bin = $location->storageLocations()->create(['name' => 'Bin 7']);
        $gear = $location->items()->create(['name' => 'Gear', 'quantity_on_hand' => 4, 'consumable' => false]);
        $gear->storageLocations()->attach($bin->id);

        $this->actingAs($admin)->patch(route('locations.storage-locations.update', [$location, $bin]), [
            'name' => 'Bin 7',
            'parent_id' => $robot->id,
        ])->assertSessionHasNoErrors();

        $this->assertEquals('robot', $bin->fresh()->type);
        $this->assertEquals(0, $gear->fresh()->available_quantity);
    }

    public function test_item_form_cannot_put_checked_out_units_on_a_robot(): void
    {
        [$admin, $location, $pit, , $robot] = $this->makeLocationWithStorage();
        $item = $location->items()->create(['name' => 'Motor', 'quantity_on_hand' => 5, 'consumable' => false]);
        $item->storageLocations()->attach($pit->id);
        $item->checkouts()->create(['user_id' => $admin->id, 'quantity' => 2, 'checked_out_at' => now()]);

        $update = fn (array $ids, array $quantities) => $this->actingAs($admin)->patch(route('locations.items.update', [$location, $item]), [
            'name' => 'Motor',
            'quantity_on_hand' => 5,
            'consumable' => false,
            'storage_location_ids' => $ids,
            'quantity_split_by_location' => true,
            'storage_location_quantities' => $quantities,
        ]);

        // Swapping the Pit for the robot would mount all 5, including the 2 checked out.
        $update([$robot->id], [$robot->id => 5])->assertSessionHasErrors('storage_location_quantities');
        $update([$pit->id, $robot->id], [$pit->id => 1, $robot->id => 4])->assertSessionHasErrors('storage_location_quantities');
        $this->assertFalse($item->fresh()->quantity_split_by_location);

        // Leaving the checked-out units on the Pit is fine.
        $update([$pit->id, $robot->id], [$pit->id => 2, $robot->id => 3])->assertSessionHasNoErrors();
        $this->assertEquals(0, $item->fresh()->available_quantity);
    }
    public function test_checkout_from_a_location_respects_item_wide_transfer_reservations(): void
    {
        [$admin, $location, , $backstock, , $item, $partner] = $this->makeOutgoingSetup(requireApproval: true);

        // Pending transfer of all 8 spares with no "Take from" location.
        $this->actingAs($admin)->post(route('locations.transfers.store', $location), [
            'direction' => 'outgoing',
            'other_location_id' => $partner->id,
            'items' => [['item_id' => $item->id, 'quantity' => 8, 'transfer_type' => 'permanent']],
        ])->assertSessionHasNoErrors();

        $this->actingAs($admin)->post(route('locations.items.checkout', [$location, $item]), [
            'quantity' => 1,
            'storage_location_id' => $backstock->id,
        ])->assertSessionHasErrors('overbook_warning');

        $this->assertEquals(0, $item->activeCheckouts()->count());
    }

    public function test_removal_without_a_location_takes_free_stock_before_checked_out_stock(): void
    {
        [$admin, $location, $pit, $backstock] = $this->makeLocationWithStorage();
        $item = $this->makeSplitItem($location, [
            $backstock->id => ['quantity' => 10],
            $pit->id => ['quantity' => 5],
        ]);
        $item->checkouts()->create(['user_id' => $admin->id, 'storage_location_id' => $backstock->id, 'quantity' => 8, 'checked_out_at' => now()]);

        // Backstock holds more, but only 2 of its 10 are on the shelf; the Pit has 5 free.
        $item->adjustQuantity(-5, 'Sourceless removal');

        $this->assertDatabaseHas('item_storage_location', ['item_id' => $item->id, 'storage_location_id' => $pit->id, 'quantity' => 0]);
        $this->assertDatabaseHas('item_storage_location', ['item_id' => $item->id, 'storage_location_id' => $backstock->id, 'quantity' => 10]);

        // More than is free anywhere: free stock first (Backstock's 2), then the location with
        // the most free (now Backstock) goes below what's on its shelf.
        $item->fresh()->adjustQuantity(-3, 'Sourceless removal');
        $this->assertDatabaseHas('item_storage_location', ['item_id' => $item->id, 'storage_location_id' => $backstock->id, 'quantity' => 7]);
        $this->assertEquals(7, $item->fresh()->quantity_on_hand);
    }

    public function test_has_available_filter_ignores_tracking_only_checkouts(): void
    {
        [$admin, $location] = $this->makeLocationWithStorage();
        $loaned = $location->items()->create(['name' => 'Borrowed Gyro', 'quantity_on_hand' => 4, 'consumable' => false]);
        $loaned->checkouts()->create(['user_id' => $admin->id, 'quantity' => 4, 'checked_out_at' => now(), 'is_tracking_only' => true]);
        $out = $location->items()->create(['name' => 'Lent Drill', 'quantity_on_hand' => 2, 'consumable' => false]);
        $out->checkouts()->create(['user_id' => $admin->id, 'quantity' => 2, 'checked_out_at' => now()]);

        $this->assertEquals(4, $loaned->fresh()->available_quantity);
        $this->assertEquals(
            ['Borrowed Gyro'],
            Item::where('location_id', $location->id)->whereHasPositiveAvailableQuantity()->pluck('name')->all()
        );
    }
}
