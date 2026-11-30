<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\Item;
use App\Models\ItemCheckout;
use App\Models\ItemHistory;
use App\Models\Location;
use App\Models\PurchaseOrder;
use App\Models\PurchaseOrderItem;
use App\Models\ShoppingListItem;
use App\Models\Transfer;
use App\Models\TransferItem;
use App\Models\User;
use App\Models\Vendor;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class ItemTest extends TestCase
{
    use RefreshDatabase;

    private function logInventoryCountDaysAgo(Item $item, ?User $user, int $daysAgo, string $notes): ItemHistory
    {
        $history = ItemHistory::log($item, 'inventory_count', $user, 0, $notes);
        $history->created_at = now()->subDays($daysAgo);
        $history->save();

        return $history;
    }

    private function backdateItemCreation(Item $item, int $daysAgo): void
    {
        $item->forceFill(['created_at' => now()->subDays($daysAgo)])->saveQuietly();
    }

    public function test_admin_can_create_item(): void
    {
        $user = User::factory()->create();
        $location = Location::factory()->create();
        $location->addUser($user, 'admin');

        $response = $this->actingAs($user)->post(route('locations.items.store', $location), [
            'name' => 'Test Item',
            'sku' => 'SKU-001',
            'price' => 99.99,
            'quantity_on_hand' => 10,
            'restock_threshold' => 5,
            'consumable' => false,
            'storage_location' => 'Shelf A1',
        ]);

        $response->assertRedirect(route('locations.items.index', $location));

        $this->assertDatabaseHas('items', [
            'location_id' => $location->id,
            'name' => 'Test Item',
            'sku' => 'SKU-001',
            'quantity_on_hand' => 10,
        ]);
    }

    public function test_admin_can_update_item(): void
    {
        $user = User::factory()->create();
        $location = Location::factory()->create();
        $location->addUser($user, 'admin');

        $item = $location->items()->create([
            'name' => 'Test Item',
            'quantity_on_hand' => 10,
            'consumable' => false,
        ]);

        $response = $this->actingAs($user)->patch(route('locations.items.update', [$location, $item]), [
            'name' => 'Updated Item',
            'quantity_on_hand' => 15,
            'consumable' => false,
        ]);

        $response->assertRedirect(route('locations.items.show', [$location, $item]));

        $this->assertDatabaseHas('items', [
            'id' => $item->id,
            'name' => 'Updated Item',
            'quantity_on_hand' => 15,
        ]);
    }

    public function test_admin_can_create_item_with_cost(): void
    {
        $user = User::factory()->create();
        $location = Location::factory()->create();
        $location->addUser($user, 'admin');

        $response = $this->actingAs($user)->post(route('locations.items.store', $location), [
            'name' => 'Test Item with Cost',
            'sku' => 'SKU-002',
            'price' => 99.99,
            'cost' => 75.50,
            'quantity_on_hand' => 10,
            'restock_threshold' => 5,
            'consumable' => false,
            'storage_location' => 'Shelf A1',
        ]);

        $response->assertRedirect(route('locations.items.index', $location));

        $this->assertDatabaseHas('items', [
            'location_id' => $location->id,
            'name' => 'Test Item with Cost',
            'sku' => 'SKU-002',
            'price' => '99.99',
            'cost' => '75.50',
            'quantity_on_hand' => 10,
        ]);
    }

    public function test_admin_can_update_item_cost(): void
    {
        $user = User::factory()->create();
        $location = Location::factory()->create();
        $location->addUser($user, 'admin');

        $item = $location->items()->create([
            'name' => 'Test Item',
            'price' => 100.00,
            'cost' => 80.00,
            'quantity_on_hand' => 10,
            'consumable' => false,
        ]);

        $response = $this->actingAs($user)->patch(route('locations.items.update', [$location, $item]), [
            'name' => 'Test Item',
            'price' => 110.00,
            'cost' => 85.00,
            'quantity_on_hand' => 10,
            'consumable' => false,
        ]);

        $response->assertRedirect(route('locations.items.show', [$location, $item]));

        $this->assertDatabaseHas('items', [
            'id' => $item->id,
            'price' => '110.00',
            'cost' => '85.00',
        ]);
    }

    public function test_admin_can_delete_item(): void
    {
        $user = User::factory()->create();
        $location = Location::factory()->create();
        $location->addUser($user, 'admin');

        $item = $location->items()->create([
            'name' => 'Test Item',
            'quantity_on_hand' => 10,
            'consumable' => false,
        ]);

        $response = $this->actingAs($user)->delete(route('locations.items.destroy', [$location, $item]));

        $response->assertRedirect(route('locations.items.index', $location));

        $this->assertSoftDeleted($item);
    }

    public function test_admin_can_adjust_item_quantity(): void
    {
        $user = User::factory()->create();
        $location = Location::factory()->create();
        $location->addUser($user, 'admin');

        $item = $location->items()->create([
            'name' => 'Test Item',
            'quantity_on_hand' => 10,
            'consumable' => false,
        ]);

        $response = $this->actingAs($user)->post(route('locations.items.adjust', [$location, $item]), [
            'amount' => 5,
            'reason' => 'Restock',
        ]);

        $response->assertRedirect(route('locations.items.show', [$location, $item]));

        $this->assertDatabaseHas('items', [
            'id' => $item->id,
            'quantity_on_hand' => 15,
        ]);
    }

    public function test_inventory_manager_can_adjust_item_quantity(): void
    {
        $user = User::factory()->create();
        $location = Location::factory()->create();
        $location->addUser($user, 'inventory_manager');

        $item = $location->items()->create([
            'name' => 'Test Item',
            'quantity_on_hand' => 10,
            'consumable' => false,
        ]);

        $response = $this->actingAs($user)->post(route('locations.items.adjust', [$location, $item]), [
            'amount' => 5,
            'reason' => 'Restock',
        ]);

        // All location members can adjust stock
        $response->assertRedirect();

        // Quantity should be updated
        $this->assertDatabaseHas('items', [
            'id' => $item->id,
            'quantity_on_hand' => 15,
        ]);
    }

    public function test_member_can_adjust_item_quantity(): void
    {
        $user = User::factory()->create();
        $location = Location::factory()->create();
        $location->addUser($user, 'member');

        $item = $location->items()->create([
            'name' => 'Test Item',
            'quantity_on_hand' => 10,
            'consumable' => false,
        ]);

        $response = $this->actingAs($user)->post(route('locations.items.adjust', [$location, $item]), [
            'amount' => 5,
            'reason' => 'Restock',
        ]);

        // All location members can adjust stock
        $response->assertRedirect();

        // Quantity should be updated
        $this->assertDatabaseHas('items', [
            'id' => $item->id,
            'quantity_on_hand' => 15,
        ]);
    }

    public function test_global_admin_can_adjust_stock_at_any_location(): void
    {
        // Create a global admin who is NOT a member of the location
        $globalAdmin = User::factory()->create(['is_admin' => true]);
        $locationOwner = User::factory()->create();
        $location = Location::factory()->create();
        $location->addUser($locationOwner, 'admin');

        $item = $location->items()->create([
            'name' => 'Test Item',
            'quantity_on_hand' => 10,
            'consumable' => false,
        ]);

        // Global admin should be able to adjust stock even though they're not a location member
        $response = $this->actingAs($globalAdmin)->post(route('locations.items.adjust', [$location, $item]), [
            'amount' => 50,
            'reason' => 'Central supply restock',
        ]);

        $response->assertRedirect(route('locations.items.show', [$location, $item]));

        $this->assertDatabaseHas('items', [
            'id' => $item->id,
            'quantity_on_hand' => 60,
        ]);
    }

    public function test_adjustment_warns_when_quantity_on_hand_would_go_negative(): void
    {
        $user = User::factory()->create();
        $location = Location::factory()->create();
        $location->addUser($user, 'admin');

        $item = $location->items()->create([
            'name' => 'Test Item',
            'quantity_on_hand' => 5,
            'consumable' => false,
        ]);

        // Try to reduce quantity by more than available (5 - 10 = -5)
        $response = $this->actingAs($user)->post(route('locations.items.adjust', [$location, $item]), [
            'amount' => -10,
            'reason' => 'Inventory correction',
        ]);

        // Should return with warning error
        $response->assertSessionHasErrors(['negative_warning']);

        // Verify the warning message mentions negative inventory
        $errors = session('errors');
        $this->assertStringContainsString('negative inventory', $errors->first('negative_warning'));
        $this->assertStringContainsString('-5 items on hand', $errors->first('negative_warning'));

        // Quantity should NOT be updated
        $this->assertDatabaseHas('items', [
            'id' => $item->id,
            'quantity_on_hand' => 5, // unchanged
        ]);
    }

    public function test_adjustment_allows_negative_quantity_on_hand_with_confirmation(): void
    {
        $user = User::factory()->create();
        $location = Location::factory()->create();
        $location->addUser($user, 'admin');

        $item = $location->items()->create([
            'name' => 'Test Item',
            'quantity_on_hand' => 5,
            'consumable' => false,
        ]);

        // Reduce quantity with confirmation flag
        $response = $this->actingAs($user)->post(route('locations.items.adjust', [$location, $item]), [
            'amount' => -10,
            'reason' => 'Inventory correction',
            'confirm_negative' => true,
        ]);

        $response->assertRedirect(route('locations.items.show', [$location, $item]));

        // Quantity should be updated to negative value
        $this->assertDatabaseHas('items', [
            'id' => $item->id,
            'quantity_on_hand' => -5,
        ]);
    }

    public function test_adjustment_warns_when_available_quantity_would_go_negative(): void
    {
        $user = User::factory()->create();
        $location = Location::factory()->create();
        $location->addUser($user, 'admin');

        $item = $location->items()->create([
            'name' => 'Test Item',
            'quantity_on_hand' => 10,
            'consumable' => false,
        ]);

        // Create a checkout to reduce available quantity
        $checkout = $item->checkouts()->create([
            'user_id' => $user->id,
            'quantity' => 8,
            'checked_out_at' => now(),
        ]);

        // Available quantity is now 2 (10 - 8)
        // Try to reduce by 5, which would make available = -3
        $response = $this->actingAs($user)->post(route('locations.items.adjust', [$location, $item]), [
            'amount' => -5,
            'reason' => 'Inventory correction',
        ]);

        // Should return with warning error
        $response->assertSessionHasErrors(['negative_warning']);

        // Verify the warning message mentions negative available quantity
        $errors = session('errors');
        $this->assertStringContainsString('negative available quantity', $errors->first('negative_warning'));

        // Quantity should NOT be updated
        $this->assertDatabaseHas('items', [
            'id' => $item->id,
            'quantity_on_hand' => 10, // unchanged
        ]);
    }

    public function test_adjustment_allows_negative_available_quantity_with_confirmation(): void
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
            'quantity' => 8,
            'checked_out_at' => now(),
        ]);

        // Reduce quantity with confirmation flag
        $response = $this->actingAs($user)->post(route('locations.items.adjust', [$location, $item]), [
            'amount' => -5,
            'reason' => 'Inventory correction',
            'confirm_negative' => true,
        ]);

        $response->assertRedirect(route('locations.items.show', [$location, $item]));

        // Quantity should be updated
        $this->assertDatabaseHas('items', [
            'id' => $item->id,
            'quantity_on_hand' => 5,
        ]);
    }

    public function test_item_can_be_assigned_to_categories(): void
    {
        $user = User::factory()->create();
        $location = Location::factory()->create();
        $location->addUser($user, 'admin');

        $category1 = $location->categories()->create(['name' => 'Electronics']);
        $category2 = $location->categories()->create(['name' => 'Tools']);

        $response = $this->actingAs($user)->post(route('locations.items.store', $location), [
            'name' => 'Test Item',
            'quantity_on_hand' => 10,
            'consumable' => false,
            'category_ids' => [$category1->id, $category2->id],
        ]);

        $item = Item::where('name', 'Test Item')->first();

        $this->assertCount(2, $item->categories);
        $this->assertTrue($item->categories->contains($category1));
        $this->assertTrue($item->categories->contains($category2));
    }

    public function test_user_can_checkout_item(): void
    {
        $user = User::factory()->create();
        $location = Location::factory()->create();
        $location->addUser($user, 'member');

        $item = $location->items()->create([
            'name' => 'Test Item',
            'quantity_on_hand' => 10,
            'consumable' => false,
        ]);

        $response = $this->actingAs($user)->post(route('locations.items.checkout', [$location, $item]), [
            'quantity' => 2,
            'expected_return_at' => now()->addDays(7)->toDateTimeString(),
            'notes' => 'For testing',
        ]);

        $response->assertRedirect(route('locations.items.show', [$location, $item]));

        $this->assertDatabaseHas('item_checkouts', [
            'item_id' => $item->id,
            'user_id' => $user->id,
            'quantity' => 2,
        ]);
    }

    public function test_user_can_checkin_item(): void
    {
        $user = User::factory()->create();
        $location = Location::factory()->create();
        $location->addUser($user, 'member');

        $item = $location->items()->create([
            'name' => 'Test Item',
            'quantity_on_hand' => 10,
            'consumable' => false,
        ]);

        $checkout = $item->checkouts()->create([
            'user_id' => $user->id,
            'quantity' => 2,
            'checked_out_at' => now(),
        ]);

        $response = $this->actingAs($user)->post(route('locations.items.checkin', [$location, $item, $checkout]));

        $response->assertRedirect(route('locations.items.show', [$location, $item]));

        $checkout->refresh();
        $this->assertNotNull($checkout->returned_at);
    }

    public function test_checkout_without_expected_return_date(): void
    {
        $user = User::factory()->create();
        $location = Location::factory()->create();
        $location->addUser($user, 'member');

        $item = $location->items()->create([
            'name' => 'Test Item',
            'quantity_on_hand' => 10,
            'consumable' => false,
        ]);

        $response = $this->actingAs($user)->post(route('locations.items.checkout', [$location, $item]), [
            'quantity' => 1,
            'notes' => 'No return date',
        ]);

        $response->assertRedirect(route('locations.items.show', [$location, $item]));

        $this->assertDatabaseHas('item_checkouts', [
            'item_id' => $item->id,
            'user_id' => $user->id,
            'quantity' => 1,
        ]);

        $checkout = ItemCheckout::where('item_id', $item->id)->first();
        $this->assertNull($checkout->expected_return_at);
    }

    public function test_overdue_checkout_is_detected(): void
    {
        $user = User::factory()->create();
        $location = Location::factory()->create();
        $location->addUser($user, 'member');

        $item = $location->items()->create([
            'name' => 'Test Item',
            'quantity_on_hand' => 10,
            'consumable' => false,
        ]);

        // Create an overdue checkout
        $overdueCheckout = $item->checkouts()->create([
            'user_id' => $user->id,
            'quantity' => 2,
            'checked_out_at' => now()->subDays(10),
            'expected_return_at' => now()->subDays(3),
        ]);

        // Create a non-overdue checkout
        $activeCheckout = $item->checkouts()->create([
            'user_id' => $user->id,
            'quantity' => 1,
            'checked_out_at' => now()->subDays(1),
            'expected_return_at' => now()->addDays(7),
        ]);

        $this->assertTrue($overdueCheckout->isOverdue());
        $this->assertFalse($activeCheckout->isOverdue());

        // Test overdue scope
        $overdueCheckouts = ItemCheckout::overdue()->get();
        $this->assertTrue($overdueCheckouts->contains($overdueCheckout));
        $this->assertFalse($overdueCheckouts->contains($activeCheckout));
    }

    public function test_checkout_prevents_overbooking_without_confirmation(): void
    {
        $user = User::factory()->create();
        $location = Location::factory()->create();
        $location->addUser($user, 'member');

        $item = $location->items()->create([
            'name' => 'Test Item',
            'quantity_on_hand' => 5,
            'consumable' => false,
        ]);

        // Try to checkout more than available
        $response = $this->actingAs($user)->post(route('locations.items.checkout', [$location, $item]), [
            'quantity' => 10,
            'expected_return_at' => now()->addDays(7)->toDateTimeString(),
        ]);

        $response->assertSessionHasErrors(['overbook_warning']);
    }

    public function test_checkout_allows_overbooking_with_confirmation(): void
    {
        $user = User::factory()->create();
        $location = Location::factory()->create();
        $location->addUser($user, 'member');

        $item = $location->items()->create([
            'name' => 'Test Item',
            'quantity_on_hand' => 5,
            'consumable' => false,
        ]);

        // Checkout more than available with confirmation
        $response = $this->actingAs($user)->post(route('locations.items.checkout', [$location, $item]), [
            'quantity' => 10,
            'expected_return_at' => now()->addDays(7)->toDateTimeString(),
            'confirm_overbook' => true,
        ]);

        $response->assertRedirect(route('locations.items.show', [$location, $item]));

        $this->assertDatabaseHas('item_checkouts', [
            'item_id' => $item->id,
            'user_id' => $user->id,
            'quantity' => 10,
        ]);
    }

    public function test_cannot_checkin_already_returned_item(): void
    {
        $user = User::factory()->create();
        $location = Location::factory()->create();
        $location->addUser($user, 'member');

        $item = $location->items()->create([
            'name' => 'Test Item',
            'quantity_on_hand' => 10,
            'consumable' => false,
        ]);

        $checkout = $item->checkouts()->create([
            'user_id' => $user->id,
            'quantity' => 2,
            'checked_out_at' => now()->subDays(5),
            'returned_at' => now()->subDays(1),
        ]);

        $response = $this->actingAs($user)->post(route('locations.items.checkin', [$location, $item, $checkout]));

        $response->assertSessionHasErrors(['checkout']);
    }

    public function test_low_stock_scope_works(): void
    {
        $user = User::factory()->create();
        $location = Location::factory()->create();
        $location->addUser($user, 'admin');

        // Item with low stock
        $lowStockItem = $location->items()->create([
            'name' => 'Low Stock Item',
            'quantity_on_hand' => 3,
            'restock_threshold' => 5,
            'consumable' => false,
        ]);

        // Item with sufficient stock
        $normalItem = $location->items()->create([
            'name' => 'Normal Item',
            'quantity_on_hand' => 10,
            'restock_threshold' => 5,
            'consumable' => false,
        ]);

        $lowStockItems = Item::lowStock()->get();

        $this->assertTrue($lowStockItems->contains($lowStockItem));
        $this->assertFalse($lowStockItems->contains($normalItem));
    }

    public function test_low_available_stock_filter_basic(): void
    {
        $user = User::factory()->create();
        $location = Location::factory()->create();
        $location->addUser($user, 'admin');

        // Item with low available stock (quantity_on_hand is fine, but available is low)
        $lowAvailableItem = $location->items()->create([
            'name' => 'Low Available Item',
            'quantity_on_hand' => 10,
            'restock_threshold' => 5,
            'consumable' => false,
        ]);

        // Create checkout to reduce available quantity to 4 (below threshold of 5)
        ItemCheckout::create([
            'item_id' => $lowAvailableItem->id,
            'user_id' => $user->id,
            'quantity' => 6,
            'checked_out_at' => now(),
            'expected_return_at' => now()->addDays(7),
            'is_tracking_only' => false,
        ]);

        // Item with sufficient available stock
        $normalItem = $location->items()->create([
            'name' => 'Normal Item',
            'quantity_on_hand' => 10,
            'restock_threshold' => 5,
            'consumable' => false,
        ]);

        // Item without restock threshold (should be excluded)
        $noThresholdItem = $location->items()->create([
            'name' => 'No Threshold Item',
            'quantity_on_hand' => 2,
            'restock_threshold' => null,
            'consumable' => false,
        ]);

        $response = $this->actingAs($user)->get(route('locations.items.index', [
            'location' => $location->id,
            'low_available_stock' => true,
        ]));

        $response->assertOk();
        $response->assertInertia(fn ($page) => $page
            ->component('Locations/Items/Index')
            ->has('items.data', 1)
            ->where('items.data.0.name', 'Low Available Item')
            ->where('filteredCount', 1)
        );
    }

    public function test_low_available_stock_filter_with_pending_transfer(): void
    {
        $user = User::factory()->create();
        $sourceLocation = Location::factory()->create();
        $destLocation = Location::factory()->create();
        $sourceLocation->addUser($user, 'admin');
        $destLocation->addUser($user, 'admin');

        // Item with pending transfer that reduces available quantity
        $item = $sourceLocation->items()->create([
            'name' => 'Item with Pending Transfer',
            'quantity_on_hand' => 10,
            'restock_threshold' => 5,
            'consumable' => false,
        ]);

        // Create a pending transfer that reduces available to 3 (below threshold)
        $transfer = Transfer::create([
            'source_location_id' => $sourceLocation->id,
            'destination_location_id' => $destLocation->id,
            'requested_by_user_id' => $user->id,
            'quantity_requested' => 7, // Legacy field, still required
            'status' => 'pending',
        ]);

        TransferItem::create([
            'transfer_id' => $transfer->id,
            'source_item_id' => $item->id,
            'quantity' => 7,
            'transfer_type' => 'permanent',
        ]);

        $response = $this->actingAs($user)->get(route('locations.items.index', [
            'location' => $sourceLocation->id,
            'low_available_stock' => true,
        ]));

        $response->assertOk();
        $response->assertInertia(fn ($page) => $page
            ->has('items.data', 1)
            ->where('items.data.0.name', 'Item with Pending Transfer')
        );
    }

    public function test_low_available_stock_filter_excludes_tracking_only_checkouts(): void
    {
        $user = User::factory()->create();
        $location = Location::factory()->create();
        $location->addUser($user, 'admin');

        // Item with tracking-only checkout (should not reduce available quantity)
        $item = $location->items()->create([
            'name' => 'Item with Tracking Checkout',
            'quantity_on_hand' => 10,
            'restock_threshold' => 5,
            'consumable' => false,
        ]);

        // Create tracking-only checkout (should NOT affect available quantity)
        ItemCheckout::create([
            'item_id' => $item->id,
            'user_id' => $user->id,
            'quantity' => 8,
            'checked_out_at' => now(),
            'expected_return_at' => now()->addDays(7),
            'is_tracking_only' => true,
        ]);

        // Available quantity should still be 10, which is above threshold of 5
        $response = $this->actingAs($user)->get(route('locations.items.index', [
            'location' => $location->id,
            'low_available_stock' => true,
        ]));

        $response->assertOk();
        $response->assertInertia(fn ($page) => $page
            ->has('items.data', 0) // Should not appear in low available stock filter
        );
    }

    public function test_low_available_stock_filter_excludes_returned_checkouts(): void
    {
        $user = User::factory()->create();
        $location = Location::factory()->create();
        $location->addUser($user, 'admin');

        $item = $location->items()->create([
            'name' => 'Item with Returned Checkout',
            'quantity_on_hand' => 10,
            'restock_threshold' => 5,
            'consumable' => false,
        ]);

        // Create returned checkout (should NOT affect available quantity)
        ItemCheckout::create([
            'item_id' => $item->id,
            'user_id' => $user->id,
            'quantity' => 8,
            'checked_out_at' => now()->subDays(7),
            'expected_return_at' => now()->addDays(7),
            'returned_at' => now(),
            'is_tracking_only' => false,
        ]);

        // Available quantity should still be 10
        $response = $this->actingAs($user)->get(route('locations.items.index', [
            'location' => $location->id,
            'low_available_stock' => true,
        ]));

        $response->assertOk();
        $response->assertInertia(fn ($page) => $page
            ->has('items.data', 0)
        );
    }

    public function test_low_available_stock_filter_with_combined_checkouts_and_transfers(): void
    {
        $user = User::factory()->create();
        $sourceLocation = Location::factory()->create();
        $destLocation = Location::factory()->create();
        $sourceLocation->addUser($user, 'admin');

        // Item with both checkout and pending transfer
        $item = $sourceLocation->items()->create([
            'name' => 'Item with Multiple Reductions',
            'quantity_on_hand' => 20,
            'restock_threshold' => 10,
            'consumable' => false,
        ]);

        // Checkout 5 items
        ItemCheckout::create([
            'item_id' => $item->id,
            'user_id' => $user->id,
            'quantity' => 5,
            'checked_out_at' => now(),
            'expected_return_at' => now()->addDays(7),
            'is_tracking_only' => false,
        ]);

        // Pending transfer of 6 items
        $transfer = Transfer::create([
            'source_location_id' => $sourceLocation->id,
            'destination_location_id' => $destLocation->id,
            'requested_by_user_id' => $user->id,
            'quantity_requested' => 6, // Legacy field, still required
            'status' => 'pending',
        ]);

        TransferItem::create([
            'transfer_id' => $transfer->id,
            'source_item_id' => $item->id,
            'quantity' => 6,
            'transfer_type' => 'permanent',
        ]);

        // Available: 20 - 5 - 6 = 9, which is below threshold of 10
        $response = $this->actingAs($user)->get(route('locations.items.index', [
            'location' => $sourceLocation->id,
            'low_available_stock' => true,
        ]));

        $response->assertOk();
        $response->assertInertia(fn ($page) => $page
            ->has('items.data', 1)
            ->where('items.data.0.name', 'Item with Multiple Reductions')
        );
    }

    public function test_low_available_stock_filter_combined_with_other_filters(): void
    {
        $user = User::factory()->create();
        $location = Location::factory()->create();
        $location->addUser($user, 'admin');

        $electronics = $location->categories()->create(['name' => 'Electronics']);

        // Low available stock consumable item in electronics category
        $item1 = $location->items()->create([
            'name' => 'Low Available Consumable',
            'quantity_on_hand' => 10,
            'restock_threshold' => 5,
            'consumable' => true,
        ]);
        $item1->categories()->attach($electronics->id);

        ItemCheckout::create([
            'item_id' => $item1->id,
            'user_id' => $user->id,
            'quantity' => 6,
            'checked_out_at' => now(),
            'is_tracking_only' => false,
        ]);

        // Low available stock durable item in electronics category
        $item2 = $location->items()->create([
            'name' => 'Low Available Durable',
            'quantity_on_hand' => 10,
            'restock_threshold' => 5,
            'consumable' => false,
        ]);
        $item2->categories()->attach($electronics->id);

        ItemCheckout::create([
            'item_id' => $item2->id,
            'user_id' => $user->id,
            'quantity' => 6,
            'checked_out_at' => now(),
            'is_tracking_only' => false,
        ]);

        // Filter by low_available_stock AND consumable=true AND category
        $response = $this->actingAs($user)->get(route('locations.items.index', [
            'location' => $location->id,
            'low_available_stock' => true,
            'consumable' => 'true',
            'category_ids' => [$electronics->id],
        ]));

        $response->assertOk();
        $response->assertInertia(fn ($page) => $page
            ->has('items.data', 1)
            ->where('items.data.0.name', 'Low Available Consumable')
        );
    }

    public function test_low_available_stock_filter_excludes_approved_transfers(): void
    {
        $user = User::factory()->create();
        $sourceLocation = Location::factory()->create();
        $destLocation = Location::factory()->create();
        $sourceLocation->addUser($user, 'admin');
        $destLocation->addUser($user, 'admin');

        // Item with approved transfer - should NOT reduce available quantity
        // This is the bug scenario: 14 available, threshold 10
        $item = $sourceLocation->items()->create([
            'name' => 'Item with Approved Transfer',
            'quantity_on_hand' => 14,
            'restock_threshold' => 10,
            'consumable' => false,
        ]);

        // Create an approved transfer
        // When a transfer is approved, inventory is immediately adjusted
        // So approved transfers should NOT be counted in pending_transfer_quantity
        $transfer = Transfer::create([
            'source_location_id' => $sourceLocation->id,
            'destination_location_id' => $destLocation->id,
            'requested_by_user_id' => $user->id,
            'quantity_requested' => 5,
            'status' => 'approved',
        ]);

        TransferItem::create([
            'transfer_id' => $transfer->id,
            'source_item_id' => $item->id,
            'quantity' => 5,
            'transfer_type' => 'permanent',
        ]);

        // Available quantity should be 14 (approved transfers don't reduce it)
        // Since 14 > 10, this item should NOT appear in low_available_stock filter
        $response = $this->actingAs($user)->get(route('locations.items.index', [
            'location' => $sourceLocation->id,
            'low_available_stock' => true,
        ]));

        $response->assertOk();
        $response->assertInertia(fn ($page) => $page
            ->has('items.data', 0) // Should NOT appear - this was the bug!
            ->where('filteredCount', 0)
        );
    }

    public function test_low_available_stock_filter_pending_vs_approved_transfers(): void
    {
        $user = User::factory()->create();
        $sourceLocation = Location::factory()->create();
        $destLocation = Location::factory()->create();
        $sourceLocation->addUser($user, 'admin');
        $destLocation->addUser($user, 'admin');

        // Item 1: Has PENDING transfer - should reduce available quantity
        $itemWithPending = $sourceLocation->items()->create([
            'name' => 'Item with Pending Transfer',
            'quantity_on_hand' => 14,
            'restock_threshold' => 10,
            'consumable' => false,
        ]);

        $pendingTransfer = Transfer::create([
            'source_location_id' => $sourceLocation->id,
            'destination_location_id' => $destLocation->id,
            'requested_by_user_id' => $user->id,
            'quantity_requested' => 5,
            'status' => 'pending',
        ]);

        TransferItem::create([
            'transfer_id' => $pendingTransfer->id,
            'source_item_id' => $itemWithPending->id,
            'quantity' => 5,
            'transfer_type' => 'permanent',
        ]);

        // Item 2: Has APPROVED transfer - should NOT reduce available quantity
        $itemWithApproved = $sourceLocation->items()->create([
            'name' => 'Item with Approved Transfer',
            'quantity_on_hand' => 14,
            'restock_threshold' => 10,
            'consumable' => false,
        ]);

        $approvedTransfer = Transfer::create([
            'source_location_id' => $sourceLocation->id,
            'destination_location_id' => $destLocation->id,
            'requested_by_user_id' => $user->id,
            'quantity_requested' => 5,
            'status' => 'approved',
        ]);

        TransferItem::create([
            'transfer_id' => $approvedTransfer->id,
            'source_item_id' => $itemWithApproved->id,
            'quantity' => 5,
            'transfer_type' => 'permanent',
        ]);

        // Item 3: No transfers, available = 14 (above threshold)
        $normalItem = $sourceLocation->items()->create([
            'name' => 'Normal Item',
            'quantity_on_hand' => 14,
            'restock_threshold' => 10,
            'consumable' => false,
        ]);

        // Only the item with PENDING transfer should appear
        // Available: 14 - 5 (pending) = 9, which is <= 10
        $response = $this->actingAs($user)->get(route('locations.items.index', [
            'location' => $sourceLocation->id,
            'low_available_stock' => true,
        ]));

        $response->assertOk();
        $response->assertInertia(fn ($page) => $page
            ->has('items.data', 1)
            ->where('items.data.0.name', 'Item with Pending Transfer')
            ->where('filteredCount', 1)
        );
    }

    public function test_items_index_does_not_hide_item_when_approved_transfer_would_double_count_availability(): void
    {
        $user = User::factory()->create();
        $sourceLocation = Location::factory()->create();
        $destLocation = Location::factory()->create();
        $sourceLocation->addUser($user, 'admin');
        $destLocation->addUser($user, 'admin');

        $item = $sourceLocation->items()->create([
            'name' => 'Item with Mixed Transfers',
            'quantity_on_hand' => 10,
            'consumable' => false,
        ]);

        $pendingTransfer = Transfer::create([
            'source_location_id' => $sourceLocation->id,
            'destination_location_id' => $destLocation->id,
            'requested_by_user_id' => $user->id,
            'quantity_requested' => 5,
            'status' => 'pending',
        ]);

        TransferItem::create([
            'transfer_id' => $pendingTransfer->id,
            'source_item_id' => $item->id,
            'quantity' => 5,
            'transfer_type' => 'permanent',
        ]);

        $approvedTransfer = Transfer::create([
            'source_location_id' => $sourceLocation->id,
            'destination_location_id' => $destLocation->id,
            'requested_by_user_id' => $user->id,
            'quantity_requested' => 5,
            'status' => 'approved',
        ]);

        TransferItem::create([
            'transfer_id' => $approvedTransfer->id,
            'source_item_id' => $item->id,
            'quantity' => 5,
            'transfer_type' => 'permanent',
        ]);

        $response = $this->actingAs($user)->get(route('locations.items.index', $sourceLocation));

        $response->assertOk();
        $response->assertInertia(fn ($page) => $page
            ->has('items.data', 1)
            ->where('items.data.0.name', 'Item with Mixed Transfers')
            ->where('items.data.0.available_quantity', 5)
            ->where('filteredCount', 1)
        );
    }

    public function test_low_available_stock_filter_with_completed_transfer(): void
    {
        $user = User::factory()->create();
        $sourceLocation = Location::factory()->create();
        $destLocation = Location::factory()->create();
        $sourceLocation->addUser($user, 'admin');
        $destLocation->addUser($user, 'admin');

        // Item with completed transfer - should NOT reduce available quantity
        $item = $sourceLocation->items()->create([
            'name' => 'Item with Completed Transfer',
            'quantity_on_hand' => 14,
            'restock_threshold' => 10,
            'consumable' => false,
        ]);

        $transfer = Transfer::create([
            'source_location_id' => $sourceLocation->id,
            'destination_location_id' => $destLocation->id,
            'requested_by_user_id' => $user->id,
            'quantity_requested' => 5,
            'status' => 'completed',
        ]);

        TransferItem::create([
            'transfer_id' => $transfer->id,
            'source_item_id' => $item->id,
            'quantity' => 5,
            'transfer_type' => 'permanent',
        ]);

        // Available quantity should be 14 (completed transfers don't reduce it)
        // Since 14 > 10, should NOT appear in filter
        $response = $this->actingAs($user)->get(route('locations.items.index', [
            'location' => $sourceLocation->id,
            'low_available_stock' => true,
        ]));

        $response->assertOk();
        $response->assertInertia(fn ($page) => $page
            ->has('items.data', 0)
            ->where('filteredCount', 0)
        );
    }

    public function test_member_cannot_create_item(): void
    {
        $user = User::factory()->create();
        $location = Location::factory()->create();
        $location->addUser($user, 'member');

        $response = $this->actingAs($user)->post(route('locations.items.store', $location), [
            'name' => 'Test Item',
            'quantity_on_hand' => 10,
            'consumable' => false,
        ]);

        $response->assertForbidden();
    }

    public function test_admin_can_create_item_with_multiple_vendors(): void
    {
        $user = User::factory()->create();
        $location = Location::factory()->create();
        $location->addUser($user, 'admin');

        $vendor1 = Vendor::create([
            'name' => 'Vendor One',
            'is_global' => true,
            'created_by_user_id' => $user->id,
        ]);

        $vendor2 = Vendor::create([
            'name' => 'Vendor Two',
            'is_global' => true,
            'created_by_user_id' => $user->id,
        ]);

        $response = $this->actingAs($user)->post(route('locations.items.store', $location), [
            'name' => 'Multi-Vendor Item',
            'sku' => 'SKU-MV-001',
            'price' => 49.99,
            'quantity_on_hand' => 20,
            'restock_threshold' => 5,
            'consumable' => false,
            'vendors' => [
                [
                    'vendor_id' => $vendor1->id,
                    'item_number' => 'V1-PART-123',
                    'product_link' => 'https://vendor1.com/product/123',
                ],
                [
                    'vendor_id' => $vendor2->id,
                    'item_number' => 'V2-SKU-456',
                    'product_link' => 'https://vendor2.com/item/456',
                ],
            ],
        ]);

        $response->assertRedirect(route('locations.items.index', $location));

        $item = Item::where('name', 'Multi-Vendor Item')->first();
        $this->assertNotNull($item);
        $this->assertCount(2, $item->vendors);

        // Check vendor 1 pivot data
        $itemVendor1 = $item->vendors->where('id', $vendor1->id)->first();
        $this->assertNotNull($itemVendor1);
        $this->assertEquals('V1-PART-123', $itemVendor1->pivot->item_number);
        $this->assertEquals('https://vendor1.com/product/123', $itemVendor1->pivot->product_link);

        // Check vendor 2 pivot data
        $itemVendor2 = $item->vendors->where('id', $vendor2->id)->first();
        $this->assertNotNull($itemVendor2);
        $this->assertEquals('V2-SKU-456', $itemVendor2->pivot->item_number);
        $this->assertEquals('https://vendor2.com/item/456', $itemVendor2->pivot->product_link);
    }

    public function test_admin_can_update_item_vendors(): void
    {
        $user = User::factory()->create();
        $location = Location::factory()->create();
        $location->addUser($user, 'admin');

        $vendor1 = Vendor::create([
            'name' => 'Vendor One',
            'is_global' => true,
            'created_by_user_id' => $user->id,
        ]);

        $vendor2 = Vendor::create([
            'name' => 'Vendor Two',
            'is_global' => true,
            'created_by_user_id' => $user->id,
        ]);

        $item = $location->items()->create([
            'name' => 'Test Item',
            'quantity_on_hand' => 10,
            'consumable' => false,
        ]);

        // Initially attach vendor1
        $item->vendors()->attach($vendor1->id, [
            'item_number' => 'OLD-PART-NUM',
            'product_link' => 'https://old-link.com',
        ]);

        // Update to replace vendor1 with vendor2 and new data
        $response = $this->actingAs($user)->patch(route('locations.items.update', [$location, $item]), [
            'name' => 'Test Item',
            'quantity_on_hand' => 10,
            'consumable' => false,
            'vendors' => [
                [
                    'vendor_id' => $vendor2->id,
                    'item_number' => 'NEW-PART-789',
                    'product_link' => 'https://new-vendor.com/product',
                ],
            ],
        ]);

        $response->assertRedirect(route('locations.items.show', [$location, $item]));

        $item->refresh();
        $this->assertCount(1, $item->vendors);
        $this->assertFalse($item->vendors->contains('id', $vendor1->id));
        $this->assertTrue($item->vendors->contains('id', $vendor2->id));

        $itemVendor2 = $item->vendors->first();
        $this->assertEquals('NEW-PART-789', $itemVendor2->pivot->item_number);
        $this->assertEquals('https://new-vendor.com/product', $itemVendor2->pivot->product_link);
    }

    public function test_admin_can_remove_all_vendors_from_item(): void
    {
        $user = User::factory()->create();
        $location = Location::factory()->create();
        $location->addUser($user, 'admin');

        $vendor = Vendor::create([
            'name' => 'Test Vendor',
            'is_global' => true,
            'created_by_user_id' => $user->id,
        ]);

        $item = $location->items()->create([
            'name' => 'Test Item',
            'quantity_on_hand' => 10,
            'consumable' => false,
        ]);

        $item->vendors()->attach($vendor->id, [
            'item_number' => 'PART-123',
            'product_link' => null,
        ]);

        // Update with empty vendors array
        $response = $this->actingAs($user)->patch(route('locations.items.update', [$location, $item]), [
            'name' => 'Test Item',
            'quantity_on_hand' => 10,
            'consumable' => false,
            'vendors' => [],
        ]);

        $response->assertRedirect(route('locations.items.show', [$location, $item]));

        $item->refresh();
        $this->assertCount(0, $item->vendors);
    }

    public function test_vendor_show_page_displays_items_with_pivot_data(): void
    {
        $user = User::factory()->create(['is_admin' => true]);
        $location = Location::factory()->create();

        $vendor = Vendor::create([
            'name' => 'Test Vendor',
            'is_global' => true,
            'created_by_user_id' => $user->id,
        ]);

        $item = $location->items()->create([
            'name' => 'Test Item',
            'quantity_on_hand' => 10,
            'consumable' => false,
        ]);

        $item->vendors()->attach($vendor->id, [
            'item_number' => 'VENDOR-SKU-999',
            'product_link' => 'https://vendor.com/product/999',
        ]);

        $response = $this->actingAs($user)->get(route('vendors.show', $vendor));

        $response->assertOk();
        $response->assertInertia(fn ($page) => $page
            ->component('Vendors/Show')
            ->has('items', 1)
            ->where('items.0.pivot.item_number', 'VENDOR-SKU-999')
            ->where('items.0.pivot.product_link', 'https://vendor.com/product/999')
        );
    }

    public function test_admin_can_create_item_with_custom_fields(): void
    {
        $user = User::factory()->create();
        $location = Location::factory()->create();
        $location->addUser($user, 'admin');

        // Create category with custom fields
        $category = $location->categories()->create([
            'name' => 'Electronics',
            'custom_fields' => [
                ['name' => 'Serial Number', 'type' => 'text', 'required' => false, 'options' => []],
                ['name' => 'Warranty Expires', 'type' => 'date', 'required' => false, 'options' => []],
            ],
        ]);

        $response = $this->actingAs($user)->post(route('locations.items.store', $location), [
            'name' => 'Laptop',
            'quantity_on_hand' => 5,
            'consumable' => false,
            'category_ids' => [$category->id],
            'custom_field_values' => [
                'Serial Number' => 'SN-12345',
                'Warranty Expires' => '2025-12-31',
            ],
        ]);

        $response->assertRedirect(route('locations.items.index', $location));

        $item = Item::where('name', 'Laptop')->first();
        $this->assertNotNull($item);
        $this->assertEquals('SN-12345', $item->custom_field_values['Serial Number']);
        $this->assertEquals('2025-12-31', $item->custom_field_values['Warranty Expires']);
    }

    public function test_required_custom_field_validation(): void
    {
        $user = User::factory()->create();
        $location = Location::factory()->create();
        $location->addUser($user, 'admin');

        // Create category with required custom field
        $category = $location->categories()->create([
            'name' => 'Serialized Items',
            'custom_fields' => [
                ['name' => 'Serial Number', 'type' => 'text', 'required' => true, 'options' => []],
            ],
        ]);

        // Try to create item without required custom field
        $response = $this->actingAs($user)->post(route('locations.items.store', $location), [
            'name' => 'Test Item',
            'quantity_on_hand' => 5,
            'consumable' => false,
            'category_ids' => [$category->id],
            'custom_field_values' => [], // Missing required Serial Number
        ]);

        $response->assertSessionHasErrors(['custom_field_values.Serial Number']);
    }

    public function test_required_custom_field_passes_when_provided(): void
    {
        $user = User::factory()->create();
        $location = Location::factory()->create();
        $location->addUser($user, 'admin');

        // Create category with required custom field
        $category = $location->categories()->create([
            'name' => 'Serialized Items',
            'custom_fields' => [
                ['name' => 'Serial Number', 'type' => 'text', 'required' => true, 'options' => []],
            ],
        ]);

        // Create item with required custom field
        $response = $this->actingAs($user)->post(route('locations.items.store', $location), [
            'name' => 'Test Item',
            'quantity_on_hand' => 5,
            'consumable' => false,
            'category_ids' => [$category->id],
            'custom_field_values' => [
                'Serial Number' => 'SN-ABC123',
            ],
        ]);

        $response->assertRedirect(route('locations.items.index', $location));

        $item = Item::where('name', 'Test Item')->first();
        $this->assertNotNull($item);
        $this->assertEquals('SN-ABC123', $item->custom_field_values['Serial Number']);
    }

    public function test_optional_select_field_allows_empty_value(): void
    {
        $user = User::factory()->create();
        $location = Location::factory()->create();
        $location->addUser($user, 'admin');

        // Create category with optional select field
        $category = $location->categories()->create([
            'name' => 'Equipment',
            'custom_fields' => [
                ['name' => 'Dimensions', 'type' => 'select', 'required' => false, 'options' => ['2" x 1" x 47"', '1" x 1" x 47"', '.625" ID x .750" OD x 36"']],
            ],
        ]);

        // Create item with empty select field value (as frontend sends it)
        $response = $this->actingAs($user)->post(route('locations.items.store', $location), [
            'name' => 'Test Item',
            'quantity_on_hand' => 5,
            'consumable' => false,
            'category_ids' => [$category->id],
            'custom_field_values' => [
                'Dimensions' => '', // Empty string as sent by frontend when no option selected
            ],
        ]);

        $response->assertRedirect(route('locations.items.index', $location));
        $response->assertSessionHasNoErrors();

        $item = Item::where('name', 'Test Item')->first();
        $this->assertNotNull($item);
    }

    public function test_optional_select_field_allows_null_value(): void
    {
        $user = User::factory()->create();
        $location = Location::factory()->create();
        $location->addUser($user, 'admin');

        // Create category with optional select field
        $category = $location->categories()->create([
            'name' => 'Equipment',
            'custom_fields' => [
                ['name' => 'Dimensions', 'type' => 'select', 'required' => false, 'options' => ['2" x 1" x 47"', '1" x 1" x 47"', '.625" ID x .750" OD x 36"']],
            ],
        ]);

        // Create item without providing the optional field at all
        $response = $this->actingAs($user)->post(route('locations.items.store', $location), [
            'name' => 'Test Item',
            'quantity_on_hand' => 5,
            'consumable' => false,
            'category_ids' => [$category->id],
            'custom_field_values' => [], // Field not provided
        ]);

        $response->assertRedirect(route('locations.items.index', $location));
        $response->assertSessionHasNoErrors();

        $item = Item::where('name', 'Test Item')->first();
        $this->assertNotNull($item);
    }

    public function test_optional_select_field_validates_non_empty_values(): void
    {
        $user = User::factory()->create();
        $location = Location::factory()->create();
        $location->addUser($user, 'admin');

        // Create category with optional select field
        $category = $location->categories()->create([
            'name' => 'Equipment',
            'custom_fields' => [
                ['name' => 'Dimensions', 'type' => 'select', 'required' => false, 'options' => ['2" x 1" x 47"', '1" x 1" x 47"', '.625" ID x .750" OD x 36"']],
            ],
        ]);

        // Try to create item with invalid value for optional select field
        $response = $this->actingAs($user)->post(route('locations.items.store', $location), [
            'name' => 'Test Item',
            'quantity_on_hand' => 5,
            'consumable' => false,
            'category_ids' => [$category->id],
            'custom_field_values' => [
                'Dimensions' => 'Invalid Option', // Invalid value
            ],
        ]);

        $response->assertSessionHasErrors(['custom_field_values.Dimensions']);
    }

    public function test_custom_fields_from_multiple_categories_are_merged(): void
    {
        $user = User::factory()->create();
        $location = Location::factory()->create();
        $location->addUser($user, 'admin');

        // Create categories with different custom fields
        $category1 = $location->categories()->create([
            'name' => 'Electronics',
            'custom_fields' => [
                ['name' => 'Serial Number', 'type' => 'text', 'required' => true, 'options' => []],
            ],
        ]);

        $category2 = $location->categories()->create([
            'name' => 'Warranty Items',
            'custom_fields' => [
                ['name' => 'Warranty Expires', 'type' => 'date', 'required' => false, 'options' => []],
            ],
        ]);

        // Create item with both categories - should require Serial Number
        $response = $this->actingAs($user)->post(route('locations.items.store', $location), [
            'name' => 'Laptop',
            'quantity_on_hand' => 5,
            'consumable' => false,
            'category_ids' => [$category1->id, $category2->id],
            'custom_field_values' => [
                'Serial Number' => 'SN-XYZ789',
                'Warranty Expires' => '2026-06-30',
            ],
        ]);

        $response->assertRedirect(route('locations.items.index', $location));

        $item = Item::where('name', 'Laptop')->first();
        $this->assertNotNull($item);
        $this->assertEquals('SN-XYZ789', $item->custom_field_values['Serial Number']);
        $this->assertEquals('2026-06-30', $item->custom_field_values['Warranty Expires']);
    }

    public function test_admin_can_update_item_custom_fields(): void
    {
        $user = User::factory()->create();
        $location = Location::factory()->create();
        $location->addUser($user, 'admin');

        // Create category with custom fields
        $category = $location->categories()->create([
            'name' => 'Electronics',
            'custom_fields' => [
                ['name' => 'Serial Number', 'type' => 'text', 'required' => false, 'options' => []],
            ],
        ]);

        $item = $location->items()->create([
            'name' => 'Laptop',
            'quantity_on_hand' => 5,
            'consumable' => false,
            'custom_field_values' => ['Serial Number' => 'OLD-SN'],
        ]);
        $item->categories()->attach($category->id);

        $response = $this->actingAs($user)->patch(route('locations.items.update', [$location, $item]), [
            'name' => 'Laptop',
            'quantity_on_hand' => 5,
            'consumable' => false,
            'category_ids' => [$category->id],
            'custom_field_values' => [
                'Serial Number' => 'NEW-SN-12345',
            ],
        ]);

        $response->assertRedirect(route('locations.items.show', [$location, $item]));

        $item->refresh();
        $this->assertEquals('NEW-SN-12345', $item->custom_field_values['Serial Number']);
    }

    public function test_item_create_page_includes_categories_with_custom_fields(): void
    {
        $user = User::factory()->create();
        $location = Location::factory()->create();
        $location->addUser($user, 'admin');

        $category = $location->categories()->create([
            'name' => 'Electronics',
            'custom_fields' => [
                ['name' => 'Serial Number', 'type' => 'text', 'required' => true, 'options' => []],
                ['name' => 'Condition', 'type' => 'select', 'required' => false, 'options' => ['New', 'Used', 'Refurbished']],
            ],
        ]);

        $response = $this->actingAs($user)->get(route('locations.items.create', $location));

        $response->assertOk();
        $response->assertInertia(fn ($page) => $page
            ->component('Locations/Items/Create')
            ->has('categories', 1)
            ->where('categories.0.custom_fields.0.name', 'Serial Number')
            ->where('categories.0.custom_fields.0.required', true)
            ->where('categories.0.custom_fields.1.name', 'Condition')
            ->where('categories.0.custom_fields.1.options', ['New', 'Used', 'Refurbished'])
        );
    }

    public function test_item_show_page_displays_custom_field_values(): void
    {
        $user = User::factory()->create();
        $location = Location::factory()->create();
        $location->addUser($user, 'admin');

        $item = $location->items()->create([
            'name' => 'Test Device',
            'quantity_on_hand' => 1,
            'consumable' => false,
            'custom_field_values' => [
                'Serial Number' => 'SN-SHOW-TEST',
                'Condition' => 'New',
            ],
        ]);

        $response = $this->actingAs($user)->get(route('locations.items.show', [$location, $item]));

        $response->assertOk();
        $response->assertInertia(fn ($page) => $page
            ->component('Locations/Items/Show')
            ->where('item.custom_field_values.Serial Number', 'SN-SHOW-TEST')
            ->where('item.custom_field_values.Condition', 'New')
        );
    }

    // ==========================================
    // Filtering and Search Tests
    // ==========================================

    public function test_items_index_returns_filter_metadata(): void
    {
        $user = User::factory()->create();
        $location = Location::factory()->create();
        $location->addUser($user, 'admin');

        $category = $location->categories()->create([
            'name' => 'Electronics',
            'custom_fields' => [
                ['name' => 'Serial Number', 'type' => 'text', 'required' => false, 'options' => []],
            ],
        ]);

        $vendor = Vendor::create([
            'name' => 'Test Vendor',
            'is_global' => true,
            'created_by_user_id' => $user->id,
        ]);
        $item = $location->items()->create([
            'name' => 'Test Item',
            'quantity_on_hand' => 10,
            'consumable' => false,
        ]);
        $item->vendors()->attach($vendor->id);

        $response = $this->actingAs($user)->get(route('locations.items.index', $location));

        $response->assertOk();
        $response->assertInertia(fn ($page) => $page
            ->component('Locations/Items/Index')
            ->has('categories')
            ->has('vendors')
            ->has('customFieldDefinitions')
            ->has('totalCount')
            ->has('filteredCount')
        );
    }

    public function test_search_by_item_name(): void
    {
        $user = User::factory()->create();
        $location = Location::factory()->create();
        $location->addUser($user, 'admin');

        $location->items()->create(['name' => 'Widget Alpha', 'quantity_on_hand' => 10, 'consumable' => false]);
        $location->items()->create(['name' => 'Widget Beta', 'quantity_on_hand' => 5, 'consumable' => false]);
        $location->items()->create(['name' => 'Gadget Gamma', 'quantity_on_hand' => 3, 'consumable' => true]);

        $response = $this->actingAs($user)->get(route('locations.items.index', [
            'location' => $location->id,
            'search' => 'Widget',
        ]));

        $response->assertOk();
        $response->assertInertia(fn ($page) => $page
            ->component('Locations/Items/Index')
            ->has('items.data', 2)
            ->where('filteredCount', 2)
        );
    }

    public function test_search_by_sku(): void
    {
        $user = User::factory()->create();
        $location = Location::factory()->create();
        $location->addUser($user, 'admin');

        $location->items()->create(['name' => 'Item One', 'sku' => 'SKU-001', 'quantity_on_hand' => 10, 'consumable' => false]);
        $location->items()->create(['name' => 'Item Two', 'sku' => 'SKU-002', 'quantity_on_hand' => 5, 'consumable' => false]);
        $location->items()->create(['name' => 'Item Three', 'sku' => 'ABC-999', 'quantity_on_hand' => 3, 'consumable' => true]);

        $response = $this->actingAs($user)->get(route('locations.items.index', [
            'location' => $location->id,
            'search' => 'SKU-00',
        ]));

        $response->assertOk();
        $response->assertInertia(fn ($page) => $page
            ->has('items.data', 2)
        );
    }

    public function test_search_by_description(): void
    {
        $user = User::factory()->create();
        $location = Location::factory()->create();
        $location->addUser($user, 'admin');

        $location->items()->create([
            'name' => 'Item One',
            'notes' => 'This is a special widget for testing',
            'quantity_on_hand' => 10,
            'consumable' => false,
        ]);
        $location->items()->create([
            'name' => 'Item Two',
            'notes' => 'Regular gadget',
            'quantity_on_hand' => 5,
            'consumable' => false,
        ]);

        $response = $this->actingAs($user)->get(route('locations.items.index', [
            'location' => $location->id,
            'search' => 'special widget',
        ]));

        $response->assertOk();
        $response->assertInertia(fn ($page) => $page
            ->has('items.data', 1)
            ->where('items.data.0.name', 'Item One')
        );
    }

    public function test_filter_by_consumable_type(): void
    {
        $user = User::factory()->create();
        $location = Location::factory()->create();
        $location->addUser($user, 'admin');

        $location->items()->create(['name' => 'Consumable Item', 'quantity_on_hand' => 10, 'consumable' => true]);
        $location->items()->create(['name' => 'Durable Item 1', 'quantity_on_hand' => 5, 'consumable' => false]);
        $location->items()->create(['name' => 'Durable Item 2', 'quantity_on_hand' => 3, 'consumable' => false]);

        // Filter consumable only
        $response = $this->actingAs($user)->get(route('locations.items.index', [
            'location' => $location->id,
            'consumable' => 'true',
        ]));

        $response->assertOk();
        $response->assertInertia(fn ($page) => $page
            ->has('items.data', 1)
            ->where('items.data.0.name', 'Consumable Item')
        );

        // Filter non-consumable only
        $response = $this->actingAs($user)->get(route('locations.items.index', [
            'location' => $location->id,
            'consumable' => 'false',
        ]));

        $response->assertOk();
        $response->assertInertia(fn ($page) => $page
            ->has('items.data', 2)
        );
    }

    public function test_filter_by_single_category(): void
    {
        $user = User::factory()->create();
        $location = Location::factory()->create();
        $location->addUser($user, 'admin');

        $electronics = $location->categories()->create(['name' => 'Electronics']);
        $tools = $location->categories()->create(['name' => 'Tools']);

        $item1 = $location->items()->create(['name' => 'Laptop', 'quantity_on_hand' => 10, 'consumable' => false]);
        $item1->categories()->attach($electronics->id);

        $item2 = $location->items()->create(['name' => 'Hammer', 'quantity_on_hand' => 5, 'consumable' => false]);
        $item2->categories()->attach($tools->id);

        $item3 = $location->items()->create(['name' => 'Drill', 'quantity_on_hand' => 3, 'consumable' => false]);
        $item3->categories()->attach([$electronics->id, $tools->id]);

        $response = $this->actingAs($user)->get(route('locations.items.index', [
            'location' => $location->id,
            'category_ids' => [$electronics->id],
        ]));

        $response->assertOk();
        $response->assertInertia(fn ($page) => $page
            ->has('items.data', 2) // Laptop and Drill
        );
    }

    public function test_filter_by_multiple_categories_or_logic(): void
    {
        $user = User::factory()->create();
        $location = Location::factory()->create();
        $location->addUser($user, 'admin');

        $electronics = $location->categories()->create(['name' => 'Electronics']);
        $tools = $location->categories()->create(['name' => 'Tools']);
        $office = $location->categories()->create(['name' => 'Office']);

        $item1 = $location->items()->create(['name' => 'Laptop', 'quantity_on_hand' => 10, 'consumable' => false]);
        $item1->categories()->attach($electronics->id);

        $item2 = $location->items()->create(['name' => 'Hammer', 'quantity_on_hand' => 5, 'consumable' => false]);
        $item2->categories()->attach($tools->id);

        $item3 = $location->items()->create(['name' => 'Stapler', 'quantity_on_hand' => 3, 'consumable' => false]);
        $item3->categories()->attach($office->id);

        $response = $this->actingAs($user)->get(route('locations.items.index', [
            'location' => $location->id,
            'category_ids' => [$electronics->id, $tools->id],
        ]));

        $response->assertOk();
        $response->assertInertia(fn ($page) => $page
            ->has('items.data', 2) // Laptop and Hammer (OR logic)
        );
    }

    public function test_filter_by_single_vendor(): void
    {
        $user = User::factory()->create();
        $location = Location::factory()->create();
        $location->addUser($user, 'admin');

        $vendor1 = Vendor::create(['name' => 'Vendor A', 'is_global' => true, 'created_by_user_id' => $user->id]);
        $vendor2 = Vendor::create(['name' => 'Vendor B', 'is_global' => true, 'created_by_user_id' => $user->id]);

        $item1 = $location->items()->create(['name' => 'Item from Vendor A', 'quantity_on_hand' => 10, 'consumable' => false]);
        $item1->vendors()->attach($vendor1->id);

        $item2 = $location->items()->create(['name' => 'Item from Vendor B', 'quantity_on_hand' => 5, 'consumable' => false]);
        $item2->vendors()->attach($vendor2->id);

        $item3 = $location->items()->create(['name' => 'Item from Both', 'quantity_on_hand' => 3, 'consumable' => false]);
        $item3->vendors()->attach([$vendor1->id, $vendor2->id]);

        $response = $this->actingAs($user)->get(route('locations.items.index', [
            'location' => $location->id,
            'vendor_ids' => [$vendor1->id],
        ]));

        $response->assertOk();
        $response->assertInertia(fn ($page) => $page
            ->has('items.data', 2) // Items from Vendor A and Both
        );
    }

    public function test_filter_by_multiple_vendors_or_logic(): void
    {
        $user = User::factory()->create();
        $location = Location::factory()->create();
        $location->addUser($user, 'admin');

        $vendor1 = Vendor::create(['name' => 'Vendor A', 'is_global' => true, 'created_by_user_id' => $user->id]);
        $vendor2 = Vendor::create(['name' => 'Vendor B', 'is_global' => true, 'created_by_user_id' => $user->id]);
        $vendor3 = Vendor::create(['name' => 'Vendor C', 'is_global' => true, 'created_by_user_id' => $user->id]);

        $item1 = $location->items()->create(['name' => 'Item A', 'quantity_on_hand' => 10, 'consumable' => false]);
        $item1->vendors()->attach($vendor1->id);

        $item2 = $location->items()->create(['name' => 'Item B', 'quantity_on_hand' => 5, 'consumable' => false]);
        $item2->vendors()->attach($vendor2->id);

        $item3 = $location->items()->create(['name' => 'Item C', 'quantity_on_hand' => 3, 'consumable' => false]);
        $item3->vendors()->attach($vendor3->id);

        $response = $this->actingAs($user)->get(route('locations.items.index', [
            'location' => $location->id,
            'vendor_ids' => [$vendor1->id, $vendor2->id],
        ]));

        $response->assertOk();
        $response->assertInertia(fn ($page) => $page
            ->has('items.data', 2) // Item A and Item B (OR logic)
        );
    }

    public function test_storage_location_filter_metadata_includes_paths_for_filter_chips(): void
    {
        $user = User::factory()->create();
        $location = Location::factory()->create();
        $location->addUser($user, 'admin');

        $room = $location->storageLocations()->create(['name' => 'Room A']);
        $shelf = $location->storageLocations()->create([
            'name' => 'Shelf 1',
            'parent_id' => $room->id,
        ]);

        $item = $location->items()->create([
            'name' => 'Stored Item',
            'quantity_on_hand' => 10,
            'consumable' => false,
        ]);
        $item->storageLocations()->attach($shelf->id);

        $response = $this->actingAs($user)->get(route('locations.items.index', [
            'location' => $location->id,
            'storage_location_ids' => [$shelf->id],
        ]));

        $response->assertOk();
        $response->assertInertia(fn ($page) => $page
            ->where('storageLocations.0.id', $room->id)
            ->where('storageLocations.0.path', 'Room A')
            ->where('storageLocations.0.children.0.id', $shelf->id)
            ->where('storageLocations.0.children.0.path', 'Room A > Shelf 1')
        );
    }

    public function test_inventory_age_filter_includes_never_counted_and_stale_items(): void
    {
        $user = User::factory()->create();
        $location = Location::factory()->create();
        $location->addUser($user, 'admin');

        $neverCounted = $location->items()->create([
            'name' => 'Never Counted',
            'quantity_on_hand' => 10,
            'consumable' => false,
        ]);
        $oldCounted = $location->items()->create([
            'name' => 'Old Counted',
            'quantity_on_hand' => 10,
            'consumable' => false,
        ]);
        $recentlyCounted = $location->items()->create([
            'name' => 'Recently Counted',
            'quantity_on_hand' => 10,
            'consumable' => false,
        ]);
        $recountedRecent = $location->items()->create([
            'name' => 'Recounted Recent',
            'quantity_on_hand' => 10,
            'consumable' => false,
        ]);

        foreach ([$neverCounted, $oldCounted, $recentlyCounted, $recountedRecent] as $item) {
            $this->backdateItemCreation($item, 60);
        }

        $this->logInventoryCountDaysAgo($oldCounted, $user, 31, 'Old inventory count');
        $this->logInventoryCountDaysAgo($recentlyCounted, $user, 5, 'Recent inventory count');
        $this->logInventoryCountDaysAgo($recountedRecent, $user, 31, 'Old inventory count');
        $this->logInventoryCountDaysAgo($recountedRecent, $user, 5, 'Recent inventory count');

        $response = $this->actingAs($user)->get(route('locations.items.index', [
            'location' => $location->id,
            'inventory_age' => '30',
        ]));

        $response->assertOk();
        $response->assertInertia(fn ($page) => $page
            ->where('filters.inventory_age', '30')
            ->where('filteredCount', 2)
            ->has('items.data', 2)
            ->where('items.data.0.id', $neverCounted->id)
            ->where('items.data.1.id', $oldCounted->id)
        );
    }

    public function test_inventory_age_filter_excludes_items_created_inside_the_window(): void
    {
        $user = User::factory()->create();
        $location = Location::factory()->create();
        $location->addUser($user, 'admin');

        $createdRecently = $location->items()->create([
            'name' => 'Created Recently',
            'quantity_on_hand' => 10,
            'consumable' => false,
        ]);
        $createdLongAgo = $location->items()->create([
            'name' => 'Created Long Ago',
            'quantity_on_hand' => 10,
            'consumable' => false,
        ]);

        $this->backdateItemCreation($createdRecently, 5);
        $this->backdateItemCreation($createdLongAgo, 40);

        $response = $this->actingAs($user)->get(route('locations.items.index', [
            'location' => $location->id,
            'inventory_age' => '30',
        ]));

        $response->assertOk();
        $response->assertInertia(fn ($page) => $page
            ->where('filteredCount', 1)
            ->has('items.data', 1)
            ->where('items.data.0.id', $createdLongAgo->id)
        );
    }

    public function test_filter_by_custom_field_text(): void
    {
        $user = User::factory()->create();
        $location = Location::factory()->create();
        $location->addUser($user, 'admin');

        // Create category with custom field definition (required for filter to work)
        $location->categories()->create([
            'name' => 'Electronics',
            'custom_fields' => [
                ['name' => 'Serial Number', 'type' => 'text', 'required' => false, 'options' => []],
            ],
        ]);

        $location->items()->create([
            'name' => 'Device 1',
            'quantity_on_hand' => 10,
            'consumable' => false,
            'custom_field_values' => ['Serial Number' => 'SN-ABC-123'],
        ]);

        $location->items()->create([
            'name' => 'Device 2',
            'quantity_on_hand' => 5,
            'consumable' => false,
            'custom_field_values' => ['Serial Number' => 'SN-XYZ-789'],
        ]);

        $response = $this->actingAs($user)->get(route('locations.items.index', [
            'location' => $location->id,
            'custom_fields' => ['Serial Number' => 'ABC'],
        ]));

        $response->assertOk();
        $response->assertInertia(fn ($page) => $page
            ->has('items.data', 1)
            ->where('items.data.0.name', 'Device 1')
        );
    }

    public function test_filter_by_custom_field_select(): void
    {
        $user = User::factory()->create();
        $location = Location::factory()->create();
        $location->addUser($user, 'admin');

        // Create category with custom field definition (required for filter to work)
        $location->categories()->create([
            'name' => 'Equipment',
            'custom_fields' => [
                ['name' => 'Condition', 'type' => 'select', 'required' => false, 'options' => ['New', 'Used', 'Refurbished']],
            ],
        ]);

        $location->items()->create([
            'name' => 'New Device',
            'quantity_on_hand' => 10,
            'consumable' => false,
            'custom_field_values' => ['Condition' => 'New'],
        ]);

        $location->items()->create([
            'name' => 'Used Device',
            'quantity_on_hand' => 5,
            'consumable' => false,
            'custom_field_values' => ['Condition' => 'Used'],
        ]);

        $response = $this->actingAs($user)->get(route('locations.items.index', [
            'location' => $location->id,
            'custom_fields' => ['Condition' => 'New'],
        ]));

        $response->assertOk();
        $response->assertInertia(fn ($page) => $page
            ->has('items.data', 1)
            ->where('items.data.0.name', 'New Device')
        );
    }

    public function test_boolean_custom_field_accepts_various_formats(): void
    {
        $user = User::factory()->create();
        $location = Location::factory()->create();
        $location->addUser($user, 'admin');

        // Create category with boolean custom fields
        $category = $location->categories()->create([
            'name' => 'Bearings',
            'custom_fields' => [
                ['name' => 'Shielded', 'type' => 'boolean', 'required' => false, 'options' => []],
                ['name' => 'Flanged', 'type' => 'boolean', 'required' => false, 'options' => []],
            ],
        ]);

        // Test with boolean true (as frontend would send)
        $response = $this->actingAs($user)->post(route('locations.items.store', $location), [
            'name' => 'Test Bearing 1',
            'quantity_on_hand' => 10,
            'consumable' => false,
            'category_ids' => [$category->id],
            'custom_field_values' => [
                'Shielded' => true,
                'Flanged' => false,
            ],
        ]);

        $response->assertRedirect(route('locations.items.index', $location));
        $item1 = Item::where('name', 'Test Bearing 1')->first();
        $this->assertNotNull($item1);
        $this->assertTrue($item1->custom_field_values['Shielded']);
        $this->assertFalse($item1->custom_field_values['Flanged']);

        // Test with string 'true'/'false' (as might come from form data)
        $response = $this->actingAs($user)->post(route('locations.items.store', $location), [
            'name' => 'Test Bearing 2',
            'quantity_on_hand' => 10,
            'consumable' => false,
            'category_ids' => [$category->id],
            'custom_field_values' => [
                'Shielded' => 'true',
                'Flanged' => 'false',
            ],
        ]);

        $response->assertRedirect(route('locations.items.index', $location));
        $item2 = Item::where('name', 'Test Bearing 2')->first();
        $this->assertNotNull($item2);

        // Test with integer 1/0
        $response = $this->actingAs($user)->post(route('locations.items.store', $location), [
            'name' => 'Test Bearing 3',
            'quantity_on_hand' => 10,
            'consumable' => false,
            'category_ids' => [$category->id],
            'custom_field_values' => [
                'Shielded' => 1,
                'Flanged' => 0,
            ],
        ]);

        $response->assertRedirect(route('locations.items.index', $location));
        $item3 = Item::where('name', 'Test Bearing 3')->first();
        $this->assertNotNull($item3);

        // Test with string '1'/'0'
        $response = $this->actingAs($user)->post(route('locations.items.store', $location), [
            'name' => 'Test Bearing 4',
            'quantity_on_hand' => 10,
            'consumable' => false,
            'category_ids' => [$category->id],
            'custom_field_values' => [
                'Shielded' => '1',
                'Flanged' => '0',
            ],
        ]);

        $response->assertRedirect(route('locations.items.index', $location));
        $item4 = Item::where('name', 'Test Bearing 4')->first();
        $this->assertNotNull($item4);

        // Test with 'yes'/'no' (for consistency with import)
        $response = $this->actingAs($user)->post(route('locations.items.store', $location), [
            'name' => 'Test Bearing 5',
            'quantity_on_hand' => 10,
            'consumable' => false,
            'category_ids' => [$category->id],
            'custom_field_values' => [
                'Shielded' => 'yes',
                'Flanged' => 'no',
            ],
        ]);

        $response->assertRedirect(route('locations.items.index', $location));
        $item5 = Item::where('name', 'Test Bearing 5')->first();
        $this->assertNotNull($item5);
    }

    public function test_boolean_custom_field_update_accepts_various_formats(): void
    {
        $user = User::factory()->create();
        $location = Location::factory()->create();
        $location->addUser($user, 'admin');

        // Create category with boolean custom fields
        $category = $location->categories()->create([
            'name' => 'Bearings',
            'custom_fields' => [
                ['name' => 'Shielded', 'type' => 'boolean', 'required' => false, 'options' => []],
                ['name' => 'Flanged', 'type' => 'boolean', 'required' => false, 'options' => []],
            ],
        ]);

        $item = $location->items()->create([
            'name' => 'Test Bearing',
            'quantity_on_hand' => 10,
            'consumable' => false,
            'custom_field_values' => [
                'Shielded' => false,
                'Flanged' => false,
            ],
        ]);
        $item->categories()->attach($category->id);

        // Test updating with boolean true
        $response = $this->actingAs($user)->patch(route('locations.items.update', [$location, $item]), [
            'name' => 'Test Bearing',
            'quantity_on_hand' => 10,
            'consumable' => false,
            'category_ids' => [$category->id],
            'custom_field_values' => [
                'Shielded' => true,
                'Flanged' => true,
            ],
        ]);

        $response->assertRedirect(route('locations.items.show', [$location, $item]));
        $item->refresh();
        $this->assertTrue($item->custom_field_values['Shielded']);
        $this->assertTrue($item->custom_field_values['Flanged']);

        // Test updating with string 'false'
        $response = $this->actingAs($user)->patch(route('locations.items.update', [$location, $item]), [
            'name' => 'Test Bearing',
            'quantity_on_hand' => 10,
            'consumable' => false,
            'category_ids' => [$category->id],
            'custom_field_values' => [
                'Shielded' => 'false',
                'Flanged' => 'no',
            ],
        ]);

        $response->assertRedirect(route('locations.items.show', [$location, $item]));
        $item->refresh();
        // Values should be normalized to boolean
        $this->assertFalse($item->custom_field_values['Shielded']);
        $this->assertFalse($item->custom_field_values['Flanged']);
    }

    public function test_number_custom_field_accepts_various_formats(): void
    {
        $user = User::factory()->create();
        $location = Location::factory()->create();
        $location->addUser($user, 'admin');

        // Create category with number custom fields
        $category = $location->categories()->create([
            'name' => 'Fasteners',
            'custom_fields' => [
                ['name' => 'Diameter', 'type' => 'number', 'required' => false, 'options' => []],
                ['name' => 'Length', 'type' => 'number', 'required' => false, 'options' => []],
            ],
        ]);

        // Test with decimal format
        $response = $this->actingAs($user)->post(route('locations.items.store', $location), [
            'name' => 'Test Screw 1',
            'quantity_on_hand' => 10,
            'consumable' => false,
            'category_ids' => [$category->id],
            'custom_field_values' => [
                'Diameter' => '1.25',
                'Length' => '2.5',
            ],
        ]);

        $response->assertRedirect();
        $item = $location->items()->where('name', 'Test Screw 1')->first();
        $this->assertNotNull($item);
        $this->assertEquals(1.25, $item->custom_field_values['Diameter']);
        $this->assertEquals(2.5, $item->custom_field_values['Length']);

        // Test with simple fraction format
        $response = $this->actingAs($user)->post(route('locations.items.store', $location), [
            'name' => 'Test Screw 2',
            'quantity_on_hand' => 10,
            'consumable' => false,
            'category_ids' => [$category->id],
            'custom_field_values' => [
                'Diameter' => '3/4',
                'Length' => '1/2',
            ],
        ]);

        $response->assertRedirect();
        $item = $location->items()->where('name', 'Test Screw 2')->first();
        $this->assertNotNull($item);
        $this->assertEquals(0.75, $item->custom_field_values['Diameter']);
        $this->assertEquals(0.5, $item->custom_field_values['Length']);

        // Test with mixed fraction format
        $response = $this->actingAs($user)->post(route('locations.items.store', $location), [
            'name' => 'Test Screw 3',
            'quantity_on_hand' => 10,
            'consumable' => false,
            'category_ids' => [$category->id],
            'custom_field_values' => [
                'Diameter' => '1-1/4',
                'Length' => '2-1/2',
            ],
        ]);

        $response->assertRedirect();
        $item = $location->items()->where('name', 'Test Screw 3')->first();
        $this->assertNotNull($item);
        $this->assertEquals(1.25, $item->custom_field_values['Diameter']);
        $this->assertEquals(2.5, $item->custom_field_values['Length']);

        // Test with integer format
        $response = $this->actingAs($user)->post(route('locations.items.store', $location), [
            'name' => 'Test Screw 4',
            'quantity_on_hand' => 10,
            'consumable' => false,
            'category_ids' => [$category->id],
            'custom_field_values' => [
                'Diameter' => '2',
                'Length' => '5',
            ],
        ]);

        $response->assertRedirect();
        $item = $location->items()->where('name', 'Test Screw 4')->first();
        $this->assertNotNull($item);
        $this->assertEquals(2.0, $item->custom_field_values['Diameter']);
        $this->assertEquals(5.0, $item->custom_field_values['Length']);

        // Test with fraction format that appears in screenshot (3/16)
        $response = $this->actingAs($user)->post(route('locations.items.store', $location), [
            'name' => 'Test Rivet',
            'quantity_on_hand' => 100,
            'consumable' => false,
            'category_ids' => [$category->id],
            'custom_field_values' => [
                'Diameter' => '3/16',
                'Length' => '1/4',
            ],
        ]);

        $response->assertRedirect();
        $item = $location->items()->where('name', 'Test Rivet')->first();
        $this->assertNotNull($item);
        $this->assertEquals(0.1875, $item->custom_field_values['Diameter']); // 3/16 = 0.1875
        $this->assertEquals(0.25, $item->custom_field_values['Length']); // 1/4 = 0.25
    }

    public function test_number_custom_field_update_accepts_various_formats(): void
    {
        $user = User::factory()->create();
        $location = Location::factory()->create();
        $location->addUser($user, 'admin');

        // Create category with number custom fields
        $category = $location->categories()->create([
            'name' => 'Fasteners',
            'custom_fields' => [
                ['name' => 'Diameter', 'type' => 'number', 'required' => false, 'options' => []],
                ['name' => 'Length', 'type' => 'number', 'required' => false, 'options' => []],
            ],
        ]);

        $item = $location->items()->create([
            'name' => 'Test Screw',
            'quantity_on_hand' => 10,
            'consumable' => false,
            'custom_field_values' => [
                'Diameter' => 1.0,
                'Length' => 2.0,
            ],
        ]);
        $item->categories()->attach($category->id);

        // Test updating with decimal format
        $response = $this->actingAs($user)->patch(route('locations.items.update', [$location, $item]), [
            'name' => 'Test Screw',
            'quantity_on_hand' => 10,
            'consumable' => false,
            'category_ids' => [$category->id],
            'custom_field_values' => [
                'Diameter' => '1.25',
                'Length' => '2.5',
            ],
        ]);

        $response->assertRedirect(route('locations.items.show', [$location, $item]));
        $item->refresh();
        $this->assertEquals(1.25, $item->custom_field_values['Diameter']);
        $this->assertEquals(2.5, $item->custom_field_values['Length']);

        // Test updating with simple fraction format
        $response = $this->actingAs($user)->patch(route('locations.items.update', [$location, $item]), [
            'name' => 'Test Screw',
            'quantity_on_hand' => 10,
            'consumable' => false,
            'category_ids' => [$category->id],
            'custom_field_values' => [
                'Diameter' => '3/4',
                'Length' => '1/2',
            ],
        ]);

        $response->assertRedirect(route('locations.items.show', [$location, $item]));
        $item->refresh();
        $this->assertEquals(0.75, $item->custom_field_values['Diameter']);
        $this->assertEquals(0.5, $item->custom_field_values['Length']);

        // Test updating with mixed fraction format
        $response = $this->actingAs($user)->patch(route('locations.items.update', [$location, $item]), [
            'name' => 'Test Screw',
            'quantity_on_hand' => 10,
            'consumable' => false,
            'category_ids' => [$category->id],
            'custom_field_values' => [
                'Diameter' => '1-1/4',
                'Length' => '2-1/2',
            ],
        ]);

        $response->assertRedirect(route('locations.items.show', [$location, $item]));
        $item->refresh();
        $this->assertEquals(1.25, $item->custom_field_values['Diameter']);
        $this->assertEquals(2.5, $item->custom_field_values['Length']);

        // Test updating with the exact format from the screenshot (3/16)
        $response = $this->actingAs($user)->patch(route('locations.items.update', [$location, $item]), [
            'name' => 'Test Screw',
            'quantity_on_hand' => 10,
            'consumable' => false,
            'category_ids' => [$category->id],
            'custom_field_values' => [
                'Diameter' => '3/16',
                'Length' => '1/4',
            ],
        ]);

        $response->assertRedirect(route('locations.items.show', [$location, $item]));
        $item->refresh();
        $this->assertEquals(0.1875, $item->custom_field_values['Diameter']); // 3/16 = 0.1875
        $this->assertEquals(0.25, $item->custom_field_values['Length']); // 1/4 = 0.25
    }

    public function test_combine_multiple_filters(): void
    {
        $user = User::factory()->create();
        $location = Location::factory()->create();
        $location->addUser($user, 'admin');

        $electronics = $location->categories()->create(['name' => 'Electronics']);

        $item1 = $location->items()->create([
            'name' => 'Consumable Widget',
            'quantity_on_hand' => 10,
            'consumable' => true,
        ]);
        $item1->categories()->attach($electronics->id);

        $item2 = $location->items()->create([
            'name' => 'Durable Widget',
            'quantity_on_hand' => 5,
            'consumable' => false,
        ]);
        $item2->categories()->attach($electronics->id);

        $item3 = $location->items()->create([
            'name' => 'Consumable Gadget',
            'quantity_on_hand' => 3,
            'consumable' => true,
        ]);

        // Search + consumable + category
        $response = $this->actingAs($user)->get(route('locations.items.index', [
            'location' => $location->id,
            'search' => 'Widget',
            'consumable' => 'true',
            'category_ids' => [$electronics->id],
        ]));

        $response->assertOk();
        $response->assertInertia(fn ($page) => $page
            ->has('items.data', 1)
            ->where('items.data.0.name', 'Consumable Widget')
        );
    }

    public function test_pagination_works_with_filters(): void
    {
        $user = User::factory()->create();
        $location = Location::factory()->create();
        $location->addUser($user, 'admin');

        // Create 25 consumable items (more than one page)
        for ($i = 1; $i <= 25; $i++) {
            $location->items()->create([
                'name' => "Consumable Item $i",
                'quantity_on_hand' => $i,
                'consumable' => true,
            ]);
        }

        // Create 5 non-consumable items
        for ($i = 1; $i <= 5; $i++) {
            $location->items()->create([
                'name' => "Durable Item $i",
                'quantity_on_hand' => $i,
                'consumable' => false,
            ]);
        }

        // First page of consumable items
        $response = $this->actingAs($user)->get(route('locations.items.index', [
            'location' => $location->id,
            'consumable' => 'true',
        ]));

        $response->assertOk();
        $response->assertInertia(fn ($page) => $page
            ->has('items.data', 20) // First page
            ->where('items.current_page', 1)
            ->where('items.last_page', 2)
            ->where('filteredCount', 25)
            ->where('totalCount', 30)
        );

        // Second page
        $response = $this->actingAs($user)->get(route('locations.items.index', [
            'location' => $location->id,
            'consumable' => 'true',
            'page' => 2,
        ]));

        $response->assertOk();
        $response->assertInertia(fn ($page) => $page
            ->has('items.data', 5) // Remaining items
            ->where('items.current_page', 2)
        );
    }

    public function test_empty_filters_return_all_items(): void
    {
        $user = User::factory()->create();
        $location = Location::factory()->create();
        $location->addUser($user, 'admin');

        $location->items()->create(['name' => 'Item 1', 'quantity_on_hand' => 10, 'consumable' => true]);
        $location->items()->create(['name' => 'Item 2', 'quantity_on_hand' => 5, 'consumable' => false]);
        $location->items()->create(['name' => 'Item 3', 'quantity_on_hand' => 3, 'consumable' => true]);

        $response = $this->actingAs($user)->get(route('locations.items.index', [
            'location' => $location->id,
            'consumable' => 'all', // Should be ignored
            'search' => '', // Should be ignored
        ]));

        $response->assertOk();
        $response->assertInertia(fn ($page) => $page
            ->has('items.data', 3)
            ->where('filteredCount', 3)
            ->where('totalCount', 3)
        );
    }

    public function test_filter_returns_categories_and_vendors_for_location(): void
    {
        $user = User::factory()->create();
        $location = Location::factory()->create();
        $location->addUser($user, 'admin');

        $category = $location->categories()->create(['name' => 'Test Category']);
        $vendor = Vendor::create(['name' => 'Test Vendor', 'is_global' => true, 'created_by_user_id' => $user->id]);

        $item = $location->items()->create(['name' => 'Test Item', 'quantity_on_hand' => 10, 'consumable' => false]);
        $item->categories()->attach($category->id);
        $item->vendors()->attach($vendor->id);

        $response = $this->actingAs($user)->get(route('locations.items.index', $location));

        $response->assertOk();
        $response->assertInertia(fn ($page) => $page
            ->has('categories', 1)
            ->where('categories.0.name', 'Test Category')
            ->has('vendors', 1)
            ->where('vendors.0.name', 'Test Vendor')
        );
    }

    // ==========================================
    // Hierarchical Category Filtering Tests
    // ==========================================

    public function test_filter_by_parent_category_includes_items_from_child_categories(): void
    {
        $user = User::factory()->create();
        $location = Location::factory()->create();
        $location->addUser($user, 'admin');

        // Create category hierarchy: Electronics > Laptops
        $electronics = $location->categories()->create(['name' => 'Electronics']);
        $laptops = $location->categories()->create(['name' => 'Laptops', 'parent_id' => $electronics->id]);

        // Item in child category
        $laptop = $location->items()->create(['name' => 'Gaming Laptop', 'quantity_on_hand' => 5, 'consumable' => false]);
        $laptop->categories()->attach($laptops->id);

        // Item in parent category
        $charger = $location->items()->create(['name' => 'USB Charger', 'quantity_on_hand' => 10, 'consumable' => true]);
        $charger->categories()->attach($electronics->id);

        // Item in unrelated category
        $tools = $location->categories()->create(['name' => 'Tools']);
        $hammer = $location->items()->create(['name' => 'Hammer', 'quantity_on_hand' => 3, 'consumable' => false]);
        $hammer->categories()->attach($tools->id);

        // Filter by parent category (Electronics) - should include items from both Electronics and Laptops
        $response = $this->actingAs($user)->get(route('locations.items.index', [
            'location' => $location->id,
            'category_ids' => [$electronics->id],
        ]));

        $response->assertOk();
        $response->assertInertia(fn ($page) => $page
            ->has('items.data', 2) // Gaming Laptop (in Laptops) and USB Charger (in Electronics)
        );
    }

    public function test_filter_by_grandparent_category_includes_items_from_all_descendants(): void
    {
        $user = User::factory()->create();
        $location = Location::factory()->create();
        $location->addUser($user, 'admin');

        // Create deep hierarchy: Electronics > Laptops > Gaming Laptops
        $electronics = $location->categories()->create(['name' => 'Electronics']);
        $laptops = $location->categories()->create(['name' => 'Laptops', 'parent_id' => $electronics->id]);
        $gamingLaptops = $location->categories()->create(['name' => 'Gaming Laptops', 'parent_id' => $laptops->id]);

        // Items at different levels
        $item1 = $location->items()->create(['name' => 'Generic Electronic', 'quantity_on_hand' => 10, 'consumable' => false]);
        $item1->categories()->attach($electronics->id);

        $item2 = $location->items()->create(['name' => 'Work Laptop', 'quantity_on_hand' => 5, 'consumable' => false]);
        $item2->categories()->attach($laptops->id);

        $item3 = $location->items()->create(['name' => 'ROG Gaming Laptop', 'quantity_on_hand' => 2, 'consumable' => false]);
        $item3->categories()->attach($gamingLaptops->id);

        // Unrelated item
        $tools = $location->categories()->create(['name' => 'Tools']);
        $item4 = $location->items()->create(['name' => 'Hammer', 'quantity_on_hand' => 3, 'consumable' => false]);
        $item4->categories()->attach($tools->id);

        // Filter by root category (Electronics) - should include all 3 electronic items
        $response = $this->actingAs($user)->get(route('locations.items.index', [
            'location' => $location->id,
            'category_ids' => [$electronics->id],
        ]));

        $response->assertOk();
        $response->assertInertia(fn ($page) => $page
            ->has('items.data', 3) // All electronics items
        );
    }

    public function test_filter_by_child_category_does_not_include_parent_items(): void
    {
        $user = User::factory()->create();
        $location = Location::factory()->create();
        $location->addUser($user, 'admin');

        // Create hierarchy: Electronics > Laptops
        $electronics = $location->categories()->create(['name' => 'Electronics']);
        $laptops = $location->categories()->create(['name' => 'Laptops', 'parent_id' => $electronics->id]);

        // Item in parent category only
        $charger = $location->items()->create(['name' => 'USB Charger', 'quantity_on_hand' => 10, 'consumable' => true]);
        $charger->categories()->attach($electronics->id);

        // Item in child category
        $laptop = $location->items()->create(['name' => 'Gaming Laptop', 'quantity_on_hand' => 5, 'consumable' => false]);
        $laptop->categories()->attach($laptops->id);

        // Filter by child category (Laptops) - should NOT include parent's items
        $response = $this->actingAs($user)->get(route('locations.items.index', [
            'location' => $location->id,
            'category_ids' => [$laptops->id],
        ]));

        $response->assertOk();
        $response->assertInertia(fn ($page) => $page
            ->has('items.data', 1) // Only Gaming Laptop
            ->where('items.data.0.name', 'Gaming Laptop')
        );
    }

    public function test_filter_by_multiple_parent_categories_includes_all_descendants(): void
    {
        $user = User::factory()->create();
        $location = Location::factory()->create();
        $location->addUser($user, 'admin');

        // Create two hierarchies
        $electronics = $location->categories()->create(['name' => 'Electronics']);
        $laptops = $location->categories()->create(['name' => 'Laptops', 'parent_id' => $electronics->id]);

        $tools = $location->categories()->create(['name' => 'Tools']);
        $powerTools = $location->categories()->create(['name' => 'Power Tools', 'parent_id' => $tools->id]);

        $office = $location->categories()->create(['name' => 'Office']);

        // Items in different hierarchies
        $laptop = $location->items()->create(['name' => 'Laptop', 'quantity_on_hand' => 5, 'consumable' => false]);
        $laptop->categories()->attach($laptops->id);

        $drill = $location->items()->create(['name' => 'Drill', 'quantity_on_hand' => 3, 'consumable' => false]);
        $drill->categories()->attach($powerTools->id);

        $stapler = $location->items()->create(['name' => 'Stapler', 'quantity_on_hand' => 10, 'consumable' => true]);
        $stapler->categories()->attach($office->id);

        // Filter by both Electronics and Tools - should include Laptop and Drill (from descendants)
        $response = $this->actingAs($user)->get(route('locations.items.index', [
            'location' => $location->id,
            'category_ids' => [$electronics->id, $tools->id],
        ]));

        $response->assertOk();
        $response->assertInertia(fn ($page) => $page
            ->has('items.data', 2) // Laptop and Drill (not Stapler)
        );
    }

    public function test_category_expand_with_descendants_helper(): void
    {
        $location = Location::factory()->create();

        // Create hierarchy
        $root = $location->categories()->create(['name' => 'Root']);
        $child1 = $location->categories()->create(['name' => 'Child 1', 'parent_id' => $root->id]);
        $child2 = $location->categories()->create(['name' => 'Child 2', 'parent_id' => $root->id]);
        $grandchild = $location->categories()->create(['name' => 'Grandchild', 'parent_id' => $child1->id]);

        // Test expandWithDescendants
        $expandedIds = Category::expandWithDescendants([$root->id]);

        $this->assertCount(4, $expandedIds);
        $this->assertContains($root->id, $expandedIds);
        $this->assertContains($child1->id, $expandedIds);
        $this->assertContains($child2->id, $expandedIds);
        $this->assertContains($grandchild->id, $expandedIds);
    }

    public function test_category_get_descendant_ids(): void
    {
        $location = Location::factory()->create();

        // Create hierarchy
        $root = $location->categories()->create(['name' => 'Root']);
        $child = $location->categories()->create(['name' => 'Child', 'parent_id' => $root->id]);
        $grandchild = $location->categories()->create(['name' => 'Grandchild', 'parent_id' => $child->id]);

        // Test getDescendantIds
        $descendantIds = $root->getDescendantIds();

        $this->assertCount(3, $descendantIds);
        $this->assertContains($root->id, $descendantIds);
        $this->assertContains($child->id, $descendantIds);
        $this->assertContains($grandchild->id, $descendantIds);

        // Test on leaf node
        $leafIds = $grandchild->getDescendantIds();
        $this->assertCount(1, $leafIds);
        $this->assertContains($grandchild->id, $leafIds);
    }

    // ================== SKU Tests ==================

    public function test_can_create_item_with_duplicate_sku_in_same_location(): void
    {
        $user = User::factory()->create();
        $location = Location::factory()->create();
        $location->addUser($user, 'admin');

        // Create first item with SKU
        $location->items()->create([
            'name' => 'First Item',
            'sku' => 'DUPLICATE-SKU',
            'quantity_on_hand' => 10,
            'consumable' => false,
        ]);

        // Create second item with same SKU - should now work
        $response = $this->actingAs($user)->post(route('locations.items.store', $location), [
            'name' => 'Second Item',
            'sku' => 'DUPLICATE-SKU',
            'quantity_on_hand' => 5,
            'consumable' => false,
        ]);

        $response->assertRedirect(route('locations.items.index', $location));
        $this->assertDatabaseHas('items', [
            'name' => 'Second Item',
            'sku' => 'DUPLICATE-SKU',
        ]);
    }

    public function test_can_create_item_with_same_sku_in_different_location(): void
    {
        $user = User::factory()->create();
        $location1 = Location::factory()->create();
        $location2 = Location::factory()->create();
        $location1->addUser($user, 'admin');
        $location2->addUser($user, 'admin');

        // Create first item with SKU in location 1
        $location1->items()->create([
            'name' => 'First Item',
            'sku' => 'SAME-SKU',
            'quantity_on_hand' => 10,
            'consumable' => false,
        ]);

        // Create second item with same SKU in location 2 - should work
        $response = $this->actingAs($user)->post(route('locations.items.store', $location2), [
            'name' => 'Second Item',
            'sku' => 'SAME-SKU',
            'quantity_on_hand' => 5,
            'consumable' => false,
        ]);

        $response->assertRedirect(route('locations.items.index', $location2));

        $this->assertDatabaseHas('items', [
            'location_id' => $location2->id,
            'name' => 'Second Item',
            'sku' => 'SAME-SKU',
        ]);
    }

    public function test_can_create_items_with_same_sku_different_case(): void
    {
        $user = User::factory()->create();
        $location = Location::factory()->create();
        $location->addUser($user, 'admin');

        // Create item with lowercase SKU
        $location->items()->create([
            'name' => 'First Item',
            'sku' => 'test-sku-123',
            'quantity_on_hand' => 10,
            'consumable' => false,
        ]);

        // Create item with uppercase version of same SKU - should now work
        $response = $this->actingAs($user)->post(route('locations.items.store', $location), [
            'name' => 'Second Item',
            'sku' => 'TEST-SKU-123',
            'quantity_on_hand' => 5,
            'consumable' => false,
        ]);

        $response->assertRedirect(route('locations.items.index', $location));
        $this->assertDatabaseHas('items', [
            'name' => 'Second Item',
            'sku' => 'TEST-SKU-123',
        ]);
    }

    public function test_can_update_item_keeping_same_sku(): void
    {
        $user = User::factory()->create();
        $location = Location::factory()->create();
        $location->addUser($user, 'admin');

        $item = $location->items()->create([
            'name' => 'Original Name',
            'sku' => 'MY-SKU',
            'quantity_on_hand' => 10,
            'consumable' => false,
        ]);

        // Update item name but keep same SKU - should work
        $response = $this->actingAs($user)->patch(route('locations.items.update', [$location, $item]), [
            'name' => 'Updated Name',
            'sku' => 'MY-SKU',
            'quantity_on_hand' => 15,
            'consumable' => false,
        ]);

        $response->assertRedirect(route('locations.items.show', [$location, $item]));

        $this->assertDatabaseHas('items', [
            'id' => $item->id,
            'name' => 'Updated Name',
            'sku' => 'MY-SKU',
            'quantity_on_hand' => 15,
        ]);
    }

    public function test_can_update_item_to_use_another_items_sku(): void
    {
        $user = User::factory()->create();
        $location = Location::factory()->create();
        $location->addUser($user, 'admin');

        $item1 = $location->items()->create([
            'name' => 'First Item',
            'sku' => 'SKU-001',
            'quantity_on_hand' => 10,
            'consumable' => false,
        ]);

        $item2 = $location->items()->create([
            'name' => 'Second Item',
            'sku' => 'SKU-002',
            'quantity_on_hand' => 5,
            'consumable' => false,
        ]);

        // Update item2 to use item1's SKU - should now work
        $response = $this->actingAs($user)->patch(route('locations.items.update', [$location, $item2]), [
            'name' => 'Second Item Updated',
            'sku' => 'SKU-001',
            'quantity_on_hand' => 5,
            'consumable' => false,
        ]);

        $response->assertRedirect(route('locations.items.show', [$location, $item2]));

        // SKU should be updated
        $this->assertDatabaseHas('items', [
            'id' => $item2->id,
            'sku' => 'SKU-001',
        ]);
    }

    public function test_multiple_items_can_have_null_sku(): void
    {
        $user = User::factory()->create();
        $location = Location::factory()->create();
        $location->addUser($user, 'admin');

        // Create first item without SKU
        $this->actingAs($user)->post(route('locations.items.store', $location), [
            'name' => 'First Item',
            'sku' => null,
            'quantity_on_hand' => 10,
            'consumable' => false,
        ]);

        // Create second item without SKU - should work
        $response = $this->actingAs($user)->post(route('locations.items.store', $location), [
            'name' => 'Second Item',
            'sku' => null,
            'quantity_on_hand' => 5,
            'consumable' => false,
        ]);

        $response->assertRedirect(route('locations.items.index', $location));

        $this->assertDatabaseHas('items', ['name' => 'First Item', 'sku' => null]);
        $this->assertDatabaseHas('items', ['name' => 'Second Item', 'sku' => null]);
    }

    public function test_deleted_item_sku_can_be_reused(): void
    {
        $user = User::factory()->create();
        $location = Location::factory()->create();
        $location->addUser($user, 'admin');

        // Create and delete an item
        $deletedItem = $location->items()->create([
            'name' => 'Deleted Item',
            'sku' => 'REUSABLE-SKU',
            'quantity_on_hand' => 10,
            'consumable' => false,
        ]);
        $deletedItem->delete();

        // Create new item with same SKU - should work because old item is soft-deleted
        $response = $this->actingAs($user)->post(route('locations.items.store', $location), [
            'name' => 'New Item',
            'sku' => 'REUSABLE-SKU',
            'quantity_on_hand' => 5,
            'consumable' => false,
        ]);

        $response->assertRedirect(route('locations.items.index', $location));

        $this->assertDatabaseHas('items', [
            'name' => 'New Item',
            'sku' => 'REUSABLE-SKU',
            'deleted_at' => null,
        ]);
    }

    public function test_search_returns_all_items_with_same_sku(): void
    {
        $user = User::factory()->create();
        $location = Location::factory()->create();
        $location->addUser($user, 'admin');

        // Create multiple items with the same SKU
        $item1 = $location->items()->create([
            'name' => 'First Item',
            'sku' => 'SHARED-SKU',
            'quantity_on_hand' => 10,
            'consumable' => false,
        ]);

        $item2 = $location->items()->create([
            'name' => 'Second Item',
            'sku' => 'SHARED-SKU',
            'quantity_on_hand' => 5,
            'consumable' => true,
        ]);

        // Search for the SKU
        $response = $this->actingAs($user)->get(route('locations.items.index', $location) . '?search=SHARED-SKU');

        $response->assertOk();
        // Both items should be in the results
        $response->assertSee('First Item');
        $response->assertSee('Second Item');
    }

    public function test_update_redirects_to_show_page_with_return_url_preserved(): void
    {
        $user = User::factory()->create();
        $location = Location::factory()->create();
        $location->addUser($user, 'admin');

        $item = $location->items()->create([
            'name' => 'Test Item',
            'quantity_on_hand' => 10,
            'consumable' => false,
        ]);

        // Simulate updating an item with a returnUrl (e.g., from filtered index page)
        $returnUrl = route('locations.items.index', $location) . '?search=test&category_ids[]=1';

        $response = $this->actingAs($user)->patch(
            route('locations.items.update', [$location, $item]) . '?returnUrl=' . urlencode($returnUrl),
            [
                'name' => 'Updated Item',
                'quantity_on_hand' => 15,
                'consumable' => false,
            ]
        );

        // Should redirect to the show page with returnUrl preserved as query parameter
        $expectedRedirect = route('locations.items.show', [$location, $item]) . '?returnUrl=' . urlencode($returnUrl);
        $response->assertRedirect($expectedRedirect);

        $this->assertDatabaseHas('items', [
            'id' => $item->id,
            'name' => 'Updated Item',
            'quantity_on_hand' => 15,
        ]);
    }

    public function test_edit_page_receives_return_url(): void
    {
        $user = User::factory()->create();
        $location = Location::factory()->create();
        $location->addUser($user, 'admin');

        $item = $location->items()->create([
            'name' => 'Test Item',
            'quantity_on_hand' => 10,
            'consumable' => false,
        ]);

        // Simulate navigating to edit page with a returnUrl
        $returnUrl = route('locations.items.index', $location) . '?search=test';

        $response = $this->actingAs($user)->get(
            route('locations.items.edit', [$location, $item]) . '?returnUrl=' . urlencode($returnUrl)
        );

        $response->assertOk();
        // Verify the returnUrl is passed to the view
        $response->assertInertia(fn ($page) => $page
            ->component('Locations/Items/Edit')
            ->has('returnUrl')
            ->where('returnUrl', $returnUrl)
        );
    }

    public function test_edit_page_defaults_to_show_page_when_no_return_url(): void
    {
        $user = User::factory()->create();
        $location = Location::factory()->create();
        $location->addUser($user, 'admin');

        $item = $location->items()->create([
            'name' => 'Test Item',
            'quantity_on_hand' => 10,
            'consumable' => false,
        ]);

        // Navigate to edit page without returnUrl
        $response = $this->actingAs($user)->get(
            route('locations.items.edit', [$location, $item])
        );

        $response->assertOk();
        // Verify the returnUrl defaults to the show page
        $response->assertInertia(fn ($page) => $page
            ->component('Locations/Items/Edit')
            ->has('returnUrl')
            ->where('returnUrl', route('locations.items.show', [$location, $item]))
        );
    }

    // ========== Shopping List and On-Order Quantity Tests ==========

    public function test_item_show_page_includes_shopping_list_quantity(): void
    {
        $user = User::factory()->create();
        $location = Location::factory()->create();
        $location->addUser($user, 'member');

        $item = Item::factory()->create([
            'location_id' => $location->id,
            'name' => 'Test Item',
            'quantity_on_hand' => 10,
        ]);

        // Add item to shopping list with quantity 5
        ShoppingListItem::factory()->create([
            'location_id' => $location->id,
            'item_id' => $item->id,
            'item_name' => $item->name,
            'quantity' => 5,
            'added_by' => $user->id,
        ]);

        $response = $this->actingAs($user)->get(route('locations.items.show', [$location, $item]));

        $response->assertOk();
        $response->assertInertia(fn ($page) => $page
            ->component('Locations/Items/Show')
            ->where('shoppingListQuantity', 5)
        );
    }

    public function test_item_show_page_shopping_list_quantity_is_zero_when_not_in_list(): void
    {
        $user = User::factory()->create();
        $location = Location::factory()->create();
        $location->addUser($user, 'member');

        $item = Item::factory()->create([
            'location_id' => $location->id,
            'name' => 'Test Item',
            'quantity_on_hand' => 10,
        ]);

        $response = $this->actingAs($user)->get(route('locations.items.show', [$location, $item]));

        $response->assertOk();
        $response->assertInertia(fn ($page) => $page
            ->component('Locations/Items/Show')
            ->where('shoppingListQuantity', 0)
        );
    }

    public function test_item_show_page_includes_on_order_quantity_from_purchase_orders(): void
    {
        $user = User::factory()->create();
        $location = Location::factory()->create();
        $location->addUser($user, 'member');
        $vendor = Vendor::factory()->create(['location_id' => $location->id]);

        $item = Item::factory()->create([
            'location_id' => $location->id,
            'name' => 'Test Item',
            'quantity_on_hand' => 10,
        ]);

        // Create a purchase order with this item
        $purchaseOrder = PurchaseOrder::factory()->create([
            'location_id' => $location->id,
            'vendor_id' => $vendor->id,
            'status' => 'ordered',
            'ordered_by' => $user->id,
        ]);

        PurchaseOrderItem::factory()->create([
            'purchase_order_id' => $purchaseOrder->id,
            'item_id' => $item->id,
            'item_name' => $item->name,
            'quantity_ordered' => 20,
            'quantity_received' => 5,
        ]);

        $response = $this->actingAs($user)->get(route('locations.items.show', [$location, $item]));

        $response->assertOk();
        $response->assertInertia(fn ($page) => $page
            ->component('Locations/Items/Show')
            ->where('onOrderQuantity', 15) // 20 ordered - 5 received
        );
    }

    public function test_item_show_page_includes_on_order_quantity_from_inbound_transfers(): void
    {
        $user = User::factory()->create();
        $sourceLocation = Location::factory()->create();
        $destLocation = Location::factory()->create();
        $destLocation->addUser($user, 'member');

        $item = Item::factory()->create([
            'location_id' => $destLocation->id,
            'name' => 'Test Item',
            'quantity_on_hand' => 10,
        ]);

        // Create a pending inbound transfer
        $transfer = Transfer::factory()->create([
            'source_location_id' => $sourceLocation->id,
            'destination_location_id' => $destLocation->id,
            'status' => 'pending',
            'requested_by_user_id' => $user->id,
        ]);

        TransferItem::create([
            'transfer_id' => $transfer->id,
            'destination_item_id' => $item->id,
            'destination_item_name' => $item->name,
            'quantity' => 8,
            'transfer_type' => 'permanent',
        ]);

        $response = $this->actingAs($user)->get(route('locations.items.show', [$destLocation, $item]));

        $response->assertOk();
        $response->assertInertia(fn ($page) => $page
            ->component('Locations/Items/Show')
            ->where('onOrderQuantity', 8)
        );
    }

    public function test_item_show_page_on_order_excludes_loan_transfers(): void
    {
        $user = User::factory()->create();
        $sourceLocation = Location::factory()->create();
        $destLocation = Location::factory()->create();
        $destLocation->addUser($user, 'member');

        $item = Item::factory()->create([
            'location_id' => $destLocation->id,
            'name' => 'Test Item',
            'quantity_on_hand' => 10,
        ]);

        // Create a pending inbound transfer with loan type (should NOT be counted)
        $transfer = Transfer::factory()->create([
            'source_location_id' => $sourceLocation->id,
            'destination_location_id' => $destLocation->id,
            'status' => 'pending',
            'requested_by_user_id' => $user->id,
        ]);

        TransferItem::create([
            'transfer_id' => $transfer->id,
            'destination_item_id' => $item->id,
            'destination_item_name' => $item->name,
            'quantity' => 8,
            'transfer_type' => 'loan', // Loan, not permanent
        ]);

        $response = $this->actingAs($user)->get(route('locations.items.show', [$destLocation, $item]));

        $response->assertOk();
        $response->assertInertia(fn ($page) => $page
            ->component('Locations/Items/Show')
            ->where('onOrderQuantity', 0) // Loans should not be counted
        );
    }

    public function test_item_show_page_includes_pending_transfers_with_merge_with_item_id(): void
    {
        $user = User::factory()->create();
        $sourceLocation = Location::factory()->create();
        $destLocation = Location::factory()->create();
        $destLocation->addUser($user, 'member');

        // Create source item at source location
        $sourceItem = Item::factory()->create([
            'location_id' => $sourceLocation->id,
            'name' => 'Source Item',
            'quantity_on_hand' => 20,
        ]);

        // Create destination item at destination location
        $destItem = Item::factory()->create([
            'location_id' => $destLocation->id,
            'name' => 'Destination Item',
            'quantity_on_hand' => 10,
        ]);

        // Create a pending inbound transfer with merge_with_item_id set
        // This simulates a transfer where receipt configuration has been set to merge with destItem
        $transfer = Transfer::factory()->create([
            'source_location_id' => $sourceLocation->id,
            'destination_location_id' => $destLocation->id,
            'status' => 'pending',
            'requested_by_user_id' => $user->id,
        ]);

        TransferItem::create([
            'transfer_id' => $transfer->id,
            'source_item_id' => $sourceItem->id,
            'source_item_name' => $sourceItem->name,
            'destination_item_id' => null, // Not set yet (transfer not completed)
            'destination_item_name' => null, // Not set yet
            'merge_with_item_id' => $destItem->id, // Receipt configured to merge with this item
            'completion_option' => 'merge',
            'receipt_configured_at' => now(),
            'quantity' => 8,
            'transfer_type' => 'permanent',
        ]);

        $response = $this->actingAs($user)->get(route('locations.items.show', [$destLocation, $destItem]));

        $response->assertOk();
        $response->assertInertia(fn ($page) => $page
            ->component('Locations/Items/Show')
            ->where('onOrderQuantity', 8) // Should count the pending transfer with merge_with_item_id
        );
    }

    public function test_item_show_page_combines_purchase_orders_and_transfers_for_on_order(): void
    {
        $user = User::factory()->create();
        $sourceLocation = Location::factory()->create();
        $destLocation = Location::factory()->create();
        $destLocation->addUser($user, 'member');
        $vendor = Vendor::factory()->create(['location_id' => $destLocation->id]);

        $item = Item::factory()->create([
            'location_id' => $destLocation->id,
            'name' => 'Test Item',
            'quantity_on_hand' => 10,
        ]);

        // Create a purchase order
        $purchaseOrder = PurchaseOrder::factory()->create([
            'location_id' => $destLocation->id,
            'vendor_id' => $vendor->id,
            'status' => 'ordered',
            'ordered_by' => $user->id,
        ]);

        PurchaseOrderItem::factory()->create([
            'purchase_order_id' => $purchaseOrder->id,
            'item_id' => $item->id,
            'item_name' => $item->name,
            'quantity_ordered' => 20,
            'quantity_received' => 5,
        ]);

        // Create a pending inbound transfer
        $transfer = Transfer::factory()->create([
            'source_location_id' => $sourceLocation->id,
            'destination_location_id' => $destLocation->id,
            'status' => 'approved',
            'requested_by_user_id' => $user->id,
        ]);

        TransferItem::create([
            'transfer_id' => $transfer->id,
            'destination_item_id' => $item->id,
            'destination_item_name' => $item->name,
            'quantity' => 8,
            'transfer_type' => 'permanent',
        ]);

        $response = $this->actingAs($user)->get(route('locations.items.show', [$destLocation, $item]));

        $response->assertOk();
        $response->assertInertia(fn ($page) => $page
            ->component('Locations/Items/Show')
            ->where('onOrderQuantity', 23) // 15 from PO + 8 from transfer
        );
    }

    // ──────────────────────────────────────────────────
    // Export CSV
    // ──────────────────────────────────────────────────

    public function test_export_returns_csv_with_correct_headers(): void
    {
        $user = User::factory()->create();
        $location = Location::factory()->create();
        $location->addUser($user, 'admin');

        Item::factory()->create(['location_id' => $location->id, 'name' => 'Test Item']);

        $response = $this->actingAs($user)
            ->get(route('locations.items.export', $location));

        $response->assertOk();
        $response->assertHeader('Content-Type', 'text/csv; charset=UTF-8');
        $response->assertDownload();

        $csv = $response->streamedContent();
        $lines = array_filter(explode("\n", trim($csv)));
        $headers = str_getcsv($lines[0]);

        $this->assertContains('name', $headers);
        $this->assertContains('sku', $headers);
        $this->assertContains('price', $headers);
        $this->assertContains('cost', $headers);
        $this->assertContains('quantity_on_hand', $headers);
        $this->assertContains('restock_threshold', $headers);
        $this->assertContains('consumable', $headers);
        $this->assertContains('notes', $headers);
    }

    public function test_export_includes_all_location_items(): void
    {
        $user = User::factory()->create();
        $location = Location::factory()->create();
        $location->addUser($user, 'admin');

        $item1 = Item::factory()->create(['location_id' => $location->id, 'name' => 'Alpha Item']);
        $item2 = Item::factory()->create(['location_id' => $location->id, 'name' => 'Beta Item']);
        $item3 = Item::factory()->create(['location_id' => $location->id, 'name' => 'Gamma Item']);

        // Item at another location should NOT appear
        $otherLocation = Location::factory()->create();
        Item::factory()->create(['location_id' => $otherLocation->id, 'name' => 'Other Item']);

        $response = $this->actingAs($user)
            ->get(route('locations.items.export', $location));

        $response->assertOk();

        $csv = $response->streamedContent();
        $this->assertStringContainsString('Alpha Item', $csv);
        $this->assertStringContainsString('Beta Item', $csv);
        $this->assertStringContainsString('Gamma Item', $csv);
        $this->assertStringNotContainsString('Other Item', $csv);

        // Verify row count: header + 3 data rows
        $lines = array_filter(explode("\n", trim($csv)));
        $this->assertCount(4, $lines);
    }

    public function test_export_requires_location_membership(): void
    {
        $user = User::factory()->create();
        $location = Location::factory()->create();
        // User is NOT added to the location

        $response = $this->actingAs($user)
            ->get(route('locations.items.export', $location));

        $response->assertForbidden();
    }

    // ──────────────────────────────────────────────────
    // Bulk Inventory
    // ──────────────────────────────────────────────────

    public function test_inventory_manager_can_view_bulk_inventory_page(): void
    {
        $user = User::factory()->create();
        $location = Location::factory()->create();
        $location->addUser($user, 'inventory_manager');

        $location->items()->create([
            'name' => 'Inventory Item',
            'quantity_on_hand' => 10,
            'consumable' => false,
        ]);
        $location->items()->create([
            'name' => 'Zero Available Item',
            'quantity_on_hand' => 0,
            'consumable' => false,
        ]);

        $response = $this->actingAs($user)
            ->get(route('locations.items.inventory.index', $location));

        $response->assertOk();
        $response->assertInertia(fn ($page) => $page
            ->component('Locations/Items/Inventory')
            ->where('canManageInventory', true)
            ->where('filters.hide_no_available', false)
            ->has('items.data', 2)
            ->where('items.data.0.name', 'Inventory Item')
            ->where('items.data.1.name', 'Zero Available Item')
        );
    }

    public function test_admin_and_global_admin_can_view_bulk_inventory_page(): void
    {
        $admin = User::factory()->create();
        $globalAdmin = User::factory()->create(['is_admin' => true]);
        $location = Location::factory()->create();
        $location->addUser($admin, 'admin');

        $location->items()->create([
            'name' => 'Inventory Item',
            'quantity_on_hand' => 10,
            'consumable' => false,
        ]);

        $this->actingAs($admin)
            ->get(route('locations.items.inventory.index', $location))
            ->assertOk()
            ->assertInertia(fn ($page) => $page->component('Locations/Items/Inventory'));

        $this->actingAs($globalAdmin)
            ->get(route('locations.items.inventory.index', $location))
            ->assertOk()
            ->assertInertia(fn ($page) => $page->component('Locations/Items/Inventory'));
    }

    public function test_member_cannot_view_or_post_bulk_inventory(): void
    {
        $user = User::factory()->create();
        $location = Location::factory()->create();
        $location->addUser($user, 'member');

        $item = $location->items()->create([
            'name' => 'Inventory Item',
            'quantity_on_hand' => 10,
            'consumable' => false,
        ]);

        $this->actingAs($user)
            ->get(route('locations.items.inventory.index', $location))
            ->assertForbidden();

        $this->actingAs($user)
            ->post(route('locations.items.inventory.store', $location), [
                'counts' => [$item->id => 5],
            ])
            ->assertForbidden();
    }

    public function test_bulk_inventory_page_uses_existing_item_filters(): void
    {
        $user = User::factory()->create();
        $location = Location::factory()->create();
        $location->addUser($user, 'inventory_manager');

        $location->items()->create([
            'name' => 'Alpha Widget',
            'quantity_on_hand' => 10,
            'consumable' => true,
        ]);
        $location->items()->create([
            'name' => 'Beta Widget',
            'quantity_on_hand' => 10,
            'consumable' => false,
        ]);

        $response = $this->actingAs($user)->get(route('locations.items.inventory.index', [
            'location' => $location->id,
            'search' => 'Alpha',
            'consumable' => 'true',
        ]));

        $response->assertOk();
        $response->assertInertia(fn ($page) => $page
            ->component('Locations/Items/Inventory')
            ->where('filters.search', 'Alpha')
            ->where('filters.consumable', 'true')
            ->has('items.data', 1)
            ->where('items.data.0.name', 'Alpha Widget')
            ->where('filteredCount', 1)
        );
    }

    public function test_bulk_inventory_page_uses_inventory_age_filter(): void
    {
        $user = User::factory()->create();
        $location = Location::factory()->create();
        $location->addUser($user, 'inventory_manager');

        $neverCounted = $location->items()->create([
            'name' => 'Never Counted',
            'quantity_on_hand' => 10,
            'consumable' => false,
        ]);
        $oldCounted = $location->items()->create([
            'name' => 'Old Counted',
            'quantity_on_hand' => 10,
            'consumable' => false,
        ]);
        $recentlyCounted = $location->items()->create([
            'name' => 'Recently Counted',
            'quantity_on_hand' => 10,
            'consumable' => false,
        ]);

        $newlyCreated = $location->items()->create([
            'name' => 'Newly Created',
            'quantity_on_hand' => 10,
            'consumable' => false,
        ]);

        foreach ([$neverCounted, $oldCounted, $recentlyCounted] as $item) {
            $this->backdateItemCreation($item, 120);
        }
        $this->backdateItemCreation($newlyCreated, 10);

        $this->logInventoryCountDaysAgo($oldCounted, $user, 91, 'Old inventory count');
        $this->logInventoryCountDaysAgo($recentlyCounted, $user, 10, 'Recent inventory count');

        $response = $this->actingAs($user)->get(route('locations.items.inventory.index', [
            'location' => $location->id,
            'inventory_age' => '90',
        ]));

        $response->assertOk();
        $response->assertInertia(fn ($page) => $page
            ->component('Locations/Items/Inventory')
            ->where('filters.inventory_age', '90')
            ->where('filteredCount', 2)
            ->has('items.data', 2)
            ->where('items.data.0.id', $neverCounted->id)
            ->where('items.data.1.id', $oldCounted->id)
        );
    }

    public function test_bulk_inventory_save_sets_on_hand_to_counted_plus_checked_out_and_logs_history(): void
    {
        $user = User::factory()->create();
        $location = Location::factory()->create();
        $location->addUser($user, 'inventory_manager');

        $item = $location->items()->create([
            'name' => 'Inventory Item',
            'quantity_on_hand' => 20,
            'consumable' => false,
        ]);

        $item->checkouts()->create([
            'user_id' => $user->id,
            'quantity' => 3,
            'checked_out_at' => now(),
        ]);

        $response = $this->actingAs($user)
            ->post(route('locations.items.inventory.store', $location), [
                'counts' => [$item->id => 7],
            ]);

        $response->assertRedirect();
        $response->assertSessionHas('success', 'Inventory counts saved successfully.');

        $item->refresh();
        $this->assertEquals(10, $item->quantity_on_hand);

        $history = ItemHistory::where('item_id', $item->id)
            ->where('event_type', 'inventory_count')
            ->first();

        $this->assertNotNull($history);
        $this->assertEquals(-10, $history->quantity_change);
        $this->assertEquals($user->id, $history->user_id);
        $this->assertStringContainsString('Quantity on Hand 20 -> 10', $history->notes);
        $this->assertSame([
            'previous_quantity_on_hand' => 20,
            'counted_quantity' => 7,
            'checked_out_quantity' => 3,
            'new_quantity_on_hand' => 10,
            'quantity_change' => -10,
        ], $history->metadata);
    }

    public function test_bulk_inventory_skips_blank_counts_and_accepts_zero(): void
    {
        $user = User::factory()->create();
        $location = Location::factory()->create();
        $location->addUser($user, 'inventory_manager');

        $blankItem = $location->items()->create([
            'name' => 'Blank Count Item',
            'quantity_on_hand' => 8,
            'consumable' => false,
        ]);
        $zeroItem = $location->items()->create([
            'name' => 'Zero Count Item',
            'quantity_on_hand' => 8,
            'consumable' => false,
        ]);

        $response = $this->actingAs($user)
            ->post(route('locations.items.inventory.store', $location), [
                'counts' => [
                    $blankItem->id => '',
                    $zeroItem->id => 0,
                ],
            ]);

        $response->assertRedirect();

        $this->assertEquals(8, $blankItem->refresh()->quantity_on_hand);
        $this->assertEquals(0, $zeroItem->refresh()->quantity_on_hand);

        $this->assertDatabaseMissing('item_history', [
            'item_id' => $blankItem->id,
            'event_type' => 'inventory_count',
        ]);
        $this->assertDatabaseHas('item_history', [
            'item_id' => $zeroItem->id,
            'event_type' => 'inventory_count',
            'quantity_change' => -8,
        ]);
    }

    public function test_bulk_inventory_rejects_items_from_other_locations(): void
    {
        $user = User::factory()->create();
        $location = Location::factory()->create();
        $otherLocation = Location::factory()->create();
        $location->addUser($user, 'inventory_manager');

        $item = $location->items()->create([
            'name' => 'Inventory Item',
            'quantity_on_hand' => 10,
            'consumable' => false,
        ]);
        $otherItem = $otherLocation->items()->create([
            'name' => 'Other Inventory Item',
            'quantity_on_hand' => 10,
            'consumable' => false,
        ]);

        $response = $this->actingAs($user)
            ->post(route('locations.items.inventory.store', $location), [
                'counts' => [
                    $item->id => 4,
                    $otherItem->id => 4,
                ],
            ]);

        $response->assertSessionHasErrors('counts');

        $this->assertEquals(10, $item->refresh()->quantity_on_hand);
        $this->assertEquals(10, $otherItem->refresh()->quantity_on_hand);
    }

    // ──────────────────────────────────────────────────
    // Upload Photo
    // ──────────────────────────────────────────────────

    public function test_upload_photo_stores_file_and_associates_with_item(): void
    {
        Storage::fake('public');

        $user = User::factory()->create();
        $location = Location::factory()->create();
        $location->addUser($user, 'admin');
        $item = Item::factory()->create(['location_id' => $location->id]);

        $photo = UploadedFile::fake()->image('photo.jpg', 200, 200);

        $response = $this->actingAs($user)
            ->post(route('locations.items.upload-photo', [$location, $item]), [
                'photo' => $photo,
            ]);

        $response->assertRedirect(route('locations.items.show', [$location, $item]));
        $response->assertSessionHas('success', 'Photo uploaded successfully.');

        $item->refresh();
        $this->assertNotNull($item->photo_path);
        Storage::disk('public')->assertExists($item->photo_path);
    }

    public function test_upload_photo_validates_file_type(): void
    {
        Storage::fake('public');

        $user = User::factory()->create();
        $location = Location::factory()->create();
        $location->addUser($user, 'admin');
        $item = Item::factory()->create(['location_id' => $location->id]);

        $file = UploadedFile::fake()->create('document.pdf', 100, 'application/pdf');

        $response = $this->actingAs($user)
            ->post(route('locations.items.upload-photo', [$location, $item]), [
                'photo' => $file,
            ]);

        $response->assertSessionHasErrors('photo');
    }

    public function test_upload_photo_validates_file_size(): void
    {
        Storage::fake('public');

        $user = User::factory()->create();
        $location = Location::factory()->create();
        $location->addUser($user, 'admin');
        $item = Item::factory()->create(['location_id' => $location->id]);

        // Create a file larger than 5MB (5120 KB)
        $file = UploadedFile::fake()->image('large-photo.jpg')->size(6000);

        $response = $this->actingAs($user)
            ->post(route('locations.items.upload-photo', [$location, $item]), [
                'photo' => $file,
            ]);

        $response->assertSessionHasErrors('photo');
    }

    public function test_upload_photo_requires_authorization(): void
    {
        Storage::fake('public');

        $user = User::factory()->create();
        $location = Location::factory()->create();
        // User is NOT added to the location
        $item = Item::factory()->create(['location_id' => $location->id]);

        $photo = UploadedFile::fake()->image('photo.jpg', 200, 200);

        $response = $this->actingAs($user)
            ->post(route('locations.items.upload-photo', [$location, $item]), [
                'photo' => $photo,
            ]);

        $response->assertForbidden();
    }
}
