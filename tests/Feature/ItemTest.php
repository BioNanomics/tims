<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\Item;
use App\Models\ItemCheckout;
use App\Models\Location;
use App\Models\User;
use App\Models\Vendor;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ItemTest extends TestCase
{
    use RefreshDatabase;

    public function test_admin_can_create_item(): void
    {
        $user = User::factory()->create();
        $location = Location::factory()->create();
        $location->addUser($user, 'admin');

        $vendor = Vendor::create([
            'name' => 'Test Vendor',
            'is_global' => true,
            'created_by_user_id' => $user->id,
        ]);

        $response = $this->actingAs($user)->post(route('locations.items.store', $location), [
            'name' => 'Test Item',
            'item_number' => 'ITEM-001',
            'sku' => 'SKU-001',
            'price' => 99.99,
            'quantity_on_hand' => 10,
            'restock_threshold' => 5,
            'consumable' => false,
            'vendor_id' => $vendor->id,
            'storage_location' => 'Shelf A1',
        ]);

        $response->assertRedirect(route('locations.items.index', $location));

        $this->assertDatabaseHas('items', [
            'location_id' => $location->id,
            'name' => 'Test Item',
            'item_number' => 'ITEM-001',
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

    public function test_inventory_manager_cannot_adjust_item_quantity(): void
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

        // Should be forbidden - only admin+ can adjust stock
        $response->assertForbidden();

        // Quantity should remain unchanged
        $this->assertDatabaseHas('items', [
            'id' => $item->id,
            'quantity_on_hand' => 10,
        ]);
    }

    public function test_member_cannot_adjust_item_quantity(): void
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

        // Should be forbidden - only admin+ can adjust stock
        $response->assertForbidden();

        // Quantity should remain unchanged
        $this->assertDatabaseHas('items', [
            'id' => $item->id,
            'quantity_on_hand' => 10,
        ]);
    }

    public function test_global_admin_can_adjust_stock_at_any_location(): void
    {
        // Create a global admin who is NOT a member of the location
        $globalAdmin = User::factory()->create(['is_admin' => true]);
        $locationOwner = User::factory()->create();
        $location = Location::factory()->create();
        $location->addUser($locationOwner, 'owner');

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
}
