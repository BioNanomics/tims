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
        );
    }

    public function test_member_cannot_view_shopping_list(): void
    {
        $user = User::factory()->create();
        $location = Location::factory()->create();
        $location->addUser($user, 'member');

        $response = $this->actingAs($user)
            ->get(route('locations.shopping-list.index', $location));

        $response->assertForbidden();
    }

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
}

