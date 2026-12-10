<?php

namespace Tests\Feature;

use App\Models\Item;
use App\Models\Location;
use App\Models\ShoppingListItem;
use App\Models\User;
use App\Models\Vendor;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ShoppingListTest extends TestCase
{
    use RefreshDatabase;

    // ========== Authorization Tests ==========

    public function test_member_can_view_shopping_list(): void
    {
        $user = User::factory()->create();
        $location = Location::factory()->create();
        $location->addUser($user, 'member');

        $response = $this->actingAs($user)
            ->get(route('locations.shopping-list.index', $location));

        $response->assertOk();
        $response->assertInertia(fn ($page) => $page
            ->component('Locations/ShoppingList/Index')
            ->has('location')
            ->has('shoppingListItems')
            ->has('vendors')
            ->has('hasUnspecifiedVendorItems')
        );
    }

    public function test_member_can_add_item_to_shopping_list(): void
    {
        $user = User::factory()->create();
        $location = Location::factory()->create();
        $location->addUser($user, 'member');

        $response = $this->actingAs($user)
            ->post(route('locations.shopping-list.store', $location), [
                'item_name' => 'Test Item',
                'quantity' => 5,
            ]);

        $response->assertRedirect(route('locations.shopping-list.index', $location));
        $this->assertDatabaseHas('shopping_list_items', [
            'location_id' => $location->id,
            'item_name' => 'Test Item',
            'quantity' => 5,
        ]);
    }

    public function test_member_cannot_remove_item_from_shopping_list(): void
    {
        $user = User::factory()->create();
        $location = Location::factory()->create();
        $location->addUser($user, 'member');

        $shoppingListItem = ShoppingListItem::factory()->create([
            'location_id' => $location->id,
            'added_by' => $user->id,
        ]);

        $response = $this->actingAs($user)
            ->delete(route('locations.shopping-list.destroy', [$location, $shoppingListItem]));

        $response->assertForbidden();
        $this->assertDatabaseHas('shopping_list_items', [
            'id' => $shoppingListItem->id,
        ]);
    }

    public function test_inventory_manager_can_remove_item_from_shopping_list(): void
    {
        $user = User::factory()->create();
        $location = Location::factory()->create();
        $location->addUser($user, 'inventory_manager');

        $shoppingListItem = ShoppingListItem::factory()->create([
            'location_id' => $location->id,
            'added_by' => $user->id,
        ]);

        $response = $this->actingAs($user)
            ->delete(route('locations.shopping-list.destroy', [$location, $shoppingListItem]));

        $response->assertRedirect(route('locations.shopping-list.index', $location));
        $this->assertDatabaseMissing('shopping_list_items', [
            'id' => $shoppingListItem->id,
        ]);
    }

    public function test_inventory_manager_can_view_shopping_list(): void
    {
        $user = User::factory()->create();
        $location = Location::factory()->create();
        $location->addUser($user, 'inventory_manager');

        $response = $this->actingAs($user)
            ->get(route('locations.shopping-list.index', $location));

        $response->assertOk();
        $response->assertInertia(fn ($page) => $page
            ->component('Locations/ShoppingList/Index')
            ->has('location')
            ->has('shoppingListItems')
            ->has('vendors')
            ->has('hasUnspecifiedVendorItems')
        );
    }

    public function test_non_member_cannot_view_shopping_list(): void
    {
        $user = User::factory()->create();
        $location = Location::factory()->create();
        // User is not a member of the location

        $response = $this->actingAs($user)
            ->get(route('locations.shopping-list.index', $location));

        $response->assertForbidden();
    }

    public function test_non_member_cannot_add_item_to_shopping_list(): void
    {
        $user = User::factory()->create();
        $location = Location::factory()->create();
        // User is not a member of the location

        $response = $this->actingAs($user)
            ->post(route('locations.shopping-list.store', $location), [
                'item_name' => 'Test Item',
                'quantity' => 5,
            ]);

        $response->assertForbidden();
    }

    public function test_global_admin_can_view_shopping_list(): void
    {
        $admin = User::factory()->create(['is_admin' => true]);
        $location = Location::factory()->create();

        $response = $this->actingAs($admin)
            ->get(route('locations.shopping-list.index', $location));

        $response->assertOk();
    }

    public function test_suspended_member_cannot_view_shopping_list(): void
    {
        $user = User::factory()->create();
        $admin = User::factory()->create();
        $location = Location::factory()->create();
        $location->addUser($user, 'member');
        $location->suspendUser($user, $admin);

        $response = $this->actingAs($user)
            ->get(route('locations.shopping-list.index', $location));

        $response->assertRedirect(route('dashboard'));
        $response->assertSessionHas('error');
    }

    // ========== Basic CRUD Tests ==========

    public function test_can_add_item_to_shopping_list(): void
    {
        $user = User::factory()->create();
        $location = Location::factory()->create();
        $location->addUser($user, 'inventory_manager');
        $vendor = Vendor::factory()->create(['location_id' => $location->id]);

        $response = $this->actingAs($user)
            ->post(route('locations.shopping-list.store', $location), [
                'item_name' => 'Test Item',
                'quantity' => 5,
                'notes' => 'Test notes',
                'vendor_id' => $vendor->id,
            ]);

        $response->assertRedirect(route('locations.shopping-list.index', $location));
        $this->assertDatabaseHas('shopping_list_items', [
            'location_id' => $location->id,
            'item_name' => 'Test Item',
            'quantity' => 5,
            'vendor_id' => $vendor->id,
            'added_by' => $user->id,
        ]);
    }

    public function test_can_add_item_with_needed_by_date(): void
    {
        $user = User::factory()->create();
        $location = Location::factory()->create();
        $location->addUser($user, 'inventory_manager');

        $neededBy = now()->addDays(7)->format('Y-m-d');

        $response = $this->actingAs($user)
            ->post(route('locations.shopping-list.store', $location), [
                'item_name' => 'Urgent Item',
                'quantity' => 2,
                'needed_by' => $neededBy,
            ]);

        $response->assertRedirect(route('locations.shopping-list.index', $location));
        $this->assertDatabaseHas('shopping_list_items', [
            'location_id' => $location->id,
            'item_name' => 'Urgent Item',
        ]);

        // Check the needed_by date separately (database stores as datetime)
        $item = \App\Models\ShoppingListItem::where('location_id', $location->id)
            ->where('item_name', 'Urgent Item')
            ->first();
        $this->assertEquals($neededBy, $item->needed_by->format('Y-m-d'));
    }

    public function test_can_remove_item_from_shopping_list(): void
    {
        $user = User::factory()->create();
        $location = Location::factory()->create();
        $location->addUser($user, 'inventory_manager');

        $shoppingListItem = ShoppingListItem::factory()->create([
            'location_id' => $location->id,
            'added_by' => $user->id,
        ]);

        $response = $this->actingAs($user)
            ->delete(route('locations.shopping-list.destroy', [$location, $shoppingListItem]));

        $response->assertRedirect(route('locations.shopping-list.index', $location));
        $this->assertDatabaseMissing('shopping_list_items', [
            'id' => $shoppingListItem->id,
        ]);
    }

    public function test_cannot_remove_item_from_different_location(): void
    {
        $user = User::factory()->create();
        $location1 = Location::factory()->create();
        $location2 = Location::factory()->create();
        $location1->addUser($user, 'inventory_manager');

        $shoppingListItem = ShoppingListItem::factory()->create([
            'location_id' => $location2->id,
        ]);

        $response = $this->actingAs($user)
            ->delete(route('locations.shopping-list.destroy', [$location1, $shoppingListItem]));

        $response->assertNotFound();
    }

    // ========== Add Existing Item Tests ==========

    public function test_can_add_existing_item_to_shopping_list(): void
    {
        $user = User::factory()->create();
        $location = Location::factory()->create();
        $location->addUser($user, 'inventory_manager');
        $item = Item::factory()->create(['location_id' => $location->id]);

        $response = $this->actingAs($user)
            ->post(route('locations.items.add-to-shopping-list', [$location, $item]), [
                'quantity' => 3,
                'notes' => 'Need more',
            ]);

        $response->assertRedirect();
        $this->assertDatabaseHas('shopping_list_items', [
            'location_id' => $location->id,
            'item_id' => $item->id,
            'item_name' => $item->name,
            'quantity' => 3,
        ]);
    }

    public function test_adding_duplicate_existing_item_updates_quantity(): void
    {
        $user = User::factory()->create();
        $location = Location::factory()->create();
        $location->addUser($user, 'inventory_manager');
        $item = Item::factory()->create(['location_id' => $location->id]);

        // Add item first time
        ShoppingListItem::factory()->create([
            'location_id' => $location->id,
            'item_id' => $item->id,
            'item_name' => $item->name,
            'quantity' => 5,
            'added_by' => $user->id,
        ]);

        // Add same item again
        $response = $this->actingAs($user)
            ->post(route('locations.items.add-to-shopping-list', [$location, $item]), [
                'quantity' => 3,
            ]);

        $response->assertRedirect();

        // Should have only one entry with updated quantity
        $this->assertEquals(1, ShoppingListItem::where('item_id', $item->id)->count());
        $this->assertDatabaseHas('shopping_list_items', [
            'item_id' => $item->id,
            'quantity' => 8, // 5 + 3
        ]);
    }

    public function test_cannot_add_item_from_different_location(): void
    {
        $user = User::factory()->create();
        $location1 = Location::factory()->create();
        $location2 = Location::factory()->create();
        $location1->addUser($user, 'inventory_manager');

        $item = Item::factory()->create(['location_id' => $location2->id]);

        $response = $this->actingAs($user)
            ->post(route('locations.items.add-to-shopping-list', [$location1, $item]), [
                'quantity' => 3,
            ]);

        $response->assertNotFound();
    }

    // ========== Validation Tests ==========

    public function test_item_name_is_required(): void
    {
        $user = User::factory()->create();
        $location = Location::factory()->create();
        $location->addUser($user, 'inventory_manager');

        $response = $this->actingAs($user)
            ->post(route('locations.shopping-list.store', $location), [
                'quantity' => 5,
            ]);

        $response->assertSessionHasErrors('item_name');
    }

    public function test_item_name_cannot_exceed_255_characters(): void
    {
        $user = User::factory()->create();
        $location = Location::factory()->create();
        $location->addUser($user, 'inventory_manager');

        $response = $this->actingAs($user)
            ->post(route('locations.shopping-list.store', $location), [
                'item_name' => str_repeat('a', 256),
                'quantity' => 5,
            ]);

        $response->assertSessionHasErrors('item_name');
    }

    public function test_quantity_must_be_positive_integer(): void
    {
        $user = User::factory()->create();
        $location = Location::factory()->create();
        $location->addUser($user, 'inventory_manager');

        $response = $this->actingAs($user)
            ->post(route('locations.shopping-list.store', $location), [
                'item_name' => 'Test Item',
                'quantity' => 0,
            ]);

        $response->assertSessionHasErrors('quantity');

        $response = $this->actingAs($user)
            ->post(route('locations.shopping-list.store', $location), [
                'item_name' => 'Test Item',
                'quantity' => -5,
            ]);

        $response->assertSessionHasErrors('quantity');
    }

    public function test_vendor_id_must_exist(): void
    {
        $user = User::factory()->create();
        $location = Location::factory()->create();
        $location->addUser($user, 'inventory_manager');

        $response = $this->actingAs($user)
            ->post(route('locations.shopping-list.store', $location), [
                'item_name' => 'Test Item',
                'vendor_id' => 99999,
            ]);

        $response->assertSessionHasErrors('vendor_id');
    }

    public function test_item_id_must_exist(): void
    {
        $user = User::factory()->create();
        $location = Location::factory()->create();
        $location->addUser($user, 'inventory_manager');

        $response = $this->actingAs($user)
            ->post(route('locations.shopping-list.store', $location), [
                'item_name' => 'Test Item',
                'item_id' => 99999,
            ]);

        $response->assertSessionHasErrors('item_id');
    }

    public function test_needed_by_must_be_valid_date(): void
    {
        $user = User::factory()->create();
        $location = Location::factory()->create();
        $location->addUser($user, 'inventory_manager');

        $response = $this->actingAs($user)
            ->post(route('locations.shopping-list.store', $location), [
                'item_name' => 'Test Item',
                'needed_by' => 'not-a-date',
            ]);

        $response->assertSessionHasErrors('needed_by');
    }

    // ========== Item Linking Tests ==========

    public function test_can_add_free_text_item_without_item_id(): void
    {
        $user = User::factory()->create();
        $location = Location::factory()->create();
        $location->addUser($user, 'inventory_manager');

        $response = $this->actingAs($user)
            ->post(route('locations.shopping-list.store', $location), [
                'item_name' => 'Custom Free Text Item',
                'quantity' => 2,
            ]);

        $response->assertRedirect();
        $this->assertDatabaseHas('shopping_list_items', [
            'location_id' => $location->id,
            'item_id' => null,
            'item_name' => 'Custom Free Text Item',
            'quantity' => 2,
        ]);
    }

    public function test_item_id_from_different_location_is_rejected(): void
    {
        $user = User::factory()->create();
        $location1 = Location::factory()->create();
        $location2 = Location::factory()->create();
        $location1->addUser($user, 'inventory_manager');

        $item = Item::factory()->create(['location_id' => $location2->id]);

        $response = $this->actingAs($user)
            ->post(route('locations.shopping-list.store', $location1), [
                'item_id' => $item->id,
                'item_name' => 'Test Item',
                'quantity' => 5,
            ]);

        $response->assertForbidden();
    }

    // ========== Default Values Tests ==========

    public function test_quantity_defaults_to_one_when_not_provided(): void
    {
        $user = User::factory()->create();
        $location = Location::factory()->create();
        $location->addUser($user, 'inventory_manager');

        $response = $this->actingAs($user)
            ->post(route('locations.shopping-list.store', $location), [
                'item_name' => 'Test Item',
            ]);

        $response->assertRedirect();
        $this->assertDatabaseHas('shopping_list_items', [
            'item_name' => 'Test Item',
            'quantity' => 1,
        ]);
    }

    // ========== Update Quantity Tests ==========

    public function test_member_can_update_shopping_list_item_quantity(): void
    {
        $user = User::factory()->create();
        $location = Location::factory()->create();
        $location->addUser($user, 'member');

        $shoppingListItem = ShoppingListItem::factory()->create([
            'location_id' => $location->id,
            'item_name' => 'Test Item',
            'quantity' => 5,
            'added_by' => $user->id,
        ]);

        $response = $this->actingAs($user)
            ->patch(route('locations.shopping-list.update', [$location, $shoppingListItem]), [
                'quantity' => 10,
            ]);

        $response->assertRedirect(route('locations.shopping-list.index', $location));
        $this->assertDatabaseHas('shopping_list_items', [
            'id' => $shoppingListItem->id,
            'quantity' => 10,
        ]);
    }

    public function test_updating_quantity_to_zero_deletes_item(): void
    {
        $user = User::factory()->create();
        $location = Location::factory()->create();
        $location->addUser($user, 'member');

        $shoppingListItem = ShoppingListItem::factory()->create([
            'location_id' => $location->id,
            'item_name' => 'Test Item',
            'quantity' => 5,
            'added_by' => $user->id,
        ]);

        $response = $this->actingAs($user)
            ->patch(route('locations.shopping-list.update', [$location, $shoppingListItem]), [
                'quantity' => 0,
            ]);

        $response->assertRedirect(route('locations.shopping-list.index', $location));
        $this->assertDatabaseMissing('shopping_list_items', [
            'id' => $shoppingListItem->id,
        ]);
    }

    public function test_update_quantity_must_be_non_negative(): void
    {
        $user = User::factory()->create();
        $location = Location::factory()->create();
        $location->addUser($user, 'member');

        $shoppingListItem = ShoppingListItem::factory()->create([
            'location_id' => $location->id,
            'item_name' => 'Test Item',
            'quantity' => 5,
            'added_by' => $user->id,
        ]);

        $response = $this->actingAs($user)
            ->patch(route('locations.shopping-list.update', [$location, $shoppingListItem]), [
                'quantity' => -1,
            ]);

        $response->assertSessionHasErrors('quantity');
        $this->assertDatabaseHas('shopping_list_items', [
            'id' => $shoppingListItem->id,
            'quantity' => 5, // Unchanged
        ]);
    }

    public function test_cannot_update_shopping_list_item_from_different_location(): void
    {
        $user = User::factory()->create();
        $location1 = Location::factory()->create();
        $location2 = Location::factory()->create();
        $location1->addUser($user, 'member');

        $shoppingListItem = ShoppingListItem::factory()->create([
            'location_id' => $location2->id,
            'item_name' => 'Test Item',
            'quantity' => 5,
        ]);

        $response = $this->actingAs($user)
            ->patch(route('locations.shopping-list.update', [$location1, $shoppingListItem]), [
                'quantity' => 10,
            ]);

        $response->assertNotFound();
    }

    public function test_guest_cannot_update_shopping_list_item(): void
    {
        $location = Location::factory()->create();
        $shoppingListItem = ShoppingListItem::factory()->create([
            'location_id' => $location->id,
            'quantity' => 5,
        ]);

        $response = $this->patch(route('locations.shopping-list.update', [$location, $shoppingListItem]), [
            'quantity' => 10,
        ]);

        $response->assertRedirect(route('login'));
    }
}

