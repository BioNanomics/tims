<?php

namespace Tests\Feature;

use App\Models\Item;
use App\Models\Location;
use App\Models\StorageLocation;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class StorageLocationTest extends TestCase
{
    use RefreshDatabase;

    // ──────────────────────────────────────────────
    // Store (Create)
    // ──────────────────────────────────────────────

    public function test_admin_can_create_root_storage_location(): void
    {
        $user = User::factory()->create();
        $location = Location::factory()->create();
        $location->addUser($user, 'admin');

        $response = $this->actingAs($user)->post(
            route('locations.storage-locations.store', $location),
            ['name' => 'Warehouse A']
        );

        $response->assertRedirect();
        $response->assertSessionHas('success');

        $this->assertDatabaseHas('storage_locations', [
            'location_id' => $location->id,
            'name' => 'Warehouse A',
            'parent_id' => null,
        ]);
    }

    public function test_inventory_manager_can_create_storage_location(): void
    {
        $user = User::factory()->create();
        $location = Location::factory()->create();
        $location->addUser($user, 'inventory_manager');

        $response = $this->actingAs($user)->post(
            route('locations.storage-locations.store', $location),
            ['name' => 'Shelf B']
        );

        $response->assertRedirect();
        $response->assertSessionHas('success');

        $this->assertDatabaseHas('storage_locations', [
            'location_id' => $location->id,
            'name' => 'Shelf B',
        ]);
    }

    public function test_can_create_nested_storage_location(): void
    {
        $user = User::factory()->create();
        $location = Location::factory()->create();
        $location->addUser($user, 'admin');

        $parent = $location->storageLocations()->create([
            'name' => 'Warehouse A',
            'sort_order' => 0,
        ]);

        $response = $this->actingAs($user)->post(
            route('locations.storage-locations.store', $location),
            [
                'name' => 'Shelf 1',
                'parent_id' => $parent->id,
            ]
        );

        $response->assertRedirect();
        $response->assertSessionHas('success');

        $this->assertDatabaseHas('storage_locations', [
            'location_id' => $location->id,
            'name' => 'Shelf 1',
            'parent_id' => $parent->id,
        ]);
    }

    public function test_cannot_create_storage_location_with_parent_from_another_location(): void
    {
        $user = User::factory()->create();
        $location = Location::factory()->create();
        $otherLocation = Location::factory()->create();
        $location->addUser($user, 'admin');
        $otherLocation->addUser($user, 'admin');

        $foreignParent = $otherLocation->storageLocations()->create([
            'name' => 'Foreign Shelf',
            'sort_order' => 0,
        ]);

        $response = $this->actingAs($user)->post(
            route('locations.storage-locations.store', $location),
            [
                'name' => 'Shelf 1',
                'parent_id' => $foreignParent->id,
            ]
        );

        $response->assertNotFound();
    }

    public function test_store_validates_required_name(): void
    {
        $user = User::factory()->create();
        $location = Location::factory()->create();
        $location->addUser($user, 'admin');

        $response = $this->actingAs($user)->post(
            route('locations.storage-locations.store', $location),
            ['name' => '']
        );

        $response->assertSessionHasErrors('name');
    }

    // ──────────────────────────────────────────────
    // Update
    // ──────────────────────────────────────────────

    public function test_admin_can_update_storage_location(): void
    {
        $user = User::factory()->create();
        $location = Location::factory()->create();
        $location->addUser($user, 'admin');

        $storage = $location->storageLocations()->create([
            'name' => 'Old Name',
            'sort_order' => 0,
        ]);

        $response = $this->actingAs($user)->patch(
            route('locations.storage-locations.update', [$location, $storage]),
            ['name' => 'New Name']
        );

        $response->assertRedirect();
        $response->assertSessionHas('success');

        $this->assertDatabaseHas('storage_locations', [
            'id' => $storage->id,
            'name' => 'New Name',
        ]);
    }

    public function test_update_prevents_setting_parent_to_self(): void
    {
        $user = User::factory()->create();
        $location = Location::factory()->create();
        $location->addUser($user, 'admin');

        $storage = $location->storageLocations()->create([
            'name' => 'Shelf A',
            'sort_order' => 0,
        ]);

        $response = $this->actingAs($user)->patch(
            route('locations.storage-locations.update', [$location, $storage]),
            [
                'name' => 'Shelf A',
                'parent_id' => $storage->id,
            ]
        );

        $response->assertStatus(422);
    }

    public function test_update_prevents_circular_reference(): void
    {
        $user = User::factory()->create();
        $location = Location::factory()->create();
        $location->addUser($user, 'admin');

        // Create chain: grandparent -> parent -> child
        $grandparent = $location->storageLocations()->create([
            'name' => 'Grandparent',
            'sort_order' => 0,
        ]);

        $parent = $location->storageLocations()->create([
            'name' => 'Parent',
            'parent_id' => $grandparent->id,
            'sort_order' => 0,
        ]);

        $child = $location->storageLocations()->create([
            'name' => 'Child',
            'parent_id' => $parent->id,
            'sort_order' => 0,
        ]);

        // Try to set grandparent's parent to child (circular)
        $response = $this->actingAs($user)->patch(
            route('locations.storage-locations.update', [$location, $grandparent]),
            [
                'name' => 'Grandparent',
                'parent_id' => $child->id,
            ]
        );

        $response->assertStatus(422);
    }

    public function test_cannot_update_storage_location_from_another_location(): void
    {
        $user = User::factory()->create();
        $location = Location::factory()->create();
        $otherLocation = Location::factory()->create();
        $location->addUser($user, 'admin');
        $otherLocation->addUser($user, 'admin');

        $foreignStorage = $otherLocation->storageLocations()->create([
            'name' => 'Foreign',
            'sort_order' => 0,
        ]);

        $response = $this->actingAs($user)->patch(
            route('locations.storage-locations.update', [$location, $foreignStorage]),
            ['name' => 'Hacked']
        );

        $response->assertNotFound();
    }

    // ──────────────────────────────────────────────
    // Destroy (Delete)
    // ──────────────────────────────────────────────

    public function test_admin_can_delete_empty_leaf_storage_location(): void
    {
        $user = User::factory()->create();
        $location = Location::factory()->create();
        $location->addUser($user, 'admin');

        $storage = $location->storageLocations()->create([
            'name' => 'Empty Shelf',
            'sort_order' => 0,
        ]);

        $response = $this->actingAs($user)->delete(
            route('locations.storage-locations.destroy', [$location, $storage])
        );

        $response->assertRedirect();
        $response->assertSessionHas('success');

        $this->assertDatabaseMissing('storage_locations', [
            'id' => $storage->id,
        ]);
    }

    public function test_delete_blocked_when_location_has_items(): void
    {
        $user = User::factory()->create();
        $location = Location::factory()->create();
        $location->addUser($user, 'admin');

        $storage = $location->storageLocations()->create([
            'name' => 'Shelf With Items',
            'sort_order' => 0,
        ]);

        // Create an item and attach it to this storage location
        $item = Item::create([
            'location_id' => $location->id,
            'name' => 'Test Item',
            'sku' => 'TEST-001',
            'quantity_on_hand' => 1,
            'restock_threshold' => 0,
            'consumable' => false,
            'sort_order' => 0,
        ]);
        $storage->items()->attach($item->id);

        $response = $this->actingAs($user)->delete(
            route('locations.storage-locations.destroy', [$location, $storage])
        );

        $response->assertRedirect();
        $response->assertSessionHasErrors('storage_location');

        // Storage location should still exist
        $this->assertDatabaseHas('storage_locations', [
            'id' => $storage->id,
        ]);
    }

    public function test_delete_blocked_when_location_has_children(): void
    {
        $user = User::factory()->create();
        $location = Location::factory()->create();
        $location->addUser($user, 'admin');

        $parent = $location->storageLocations()->create([
            'name' => 'Parent Shelf',
            'sort_order' => 0,
        ]);

        $location->storageLocations()->create([
            'name' => 'Child Bin',
            'parent_id' => $parent->id,
            'sort_order' => 0,
        ]);

        $response = $this->actingAs($user)->delete(
            route('locations.storage-locations.destroy', [$location, $parent])
        );

        $response->assertRedirect();
        $response->assertSessionHasErrors('storage_location');

        $this->assertDatabaseHas('storage_locations', [
            'id' => $parent->id,
        ]);
    }

    public function test_cannot_delete_storage_location_from_another_location(): void
    {
        $user = User::factory()->create();
        $location = Location::factory()->create();
        $otherLocation = Location::factory()->create();
        $location->addUser($user, 'admin');
        $otherLocation->addUser($user, 'admin');

        $foreignStorage = $otherLocation->storageLocations()->create([
            'name' => 'Foreign',
            'sort_order' => 0,
        ]);

        $response = $this->actingAs($user)->delete(
            route('locations.storage-locations.destroy', [$location, $foreignStorage])
        );

        $response->assertNotFound();
    }

    // ──────────────────────────────────────────────
    // Reorder
    // ──────────────────────────────────────────────

    public function test_admin_can_reorder_storage_locations(): void
    {
        $user = User::factory()->create();
        $location = Location::factory()->create();
        $location->addUser($user, 'admin');

        $shelf1 = $location->storageLocations()->create(['name' => 'Shelf 1', 'sort_order' => 0]);
        $shelf2 = $location->storageLocations()->create(['name' => 'Shelf 2', 'sort_order' => 1]);
        $shelf3 = $location->storageLocations()->create(['name' => 'Shelf 3', 'sort_order' => 2]);

        $response = $this->actingAs($user)->post(
            route('locations.storage-locations.reorder', $location),
            [
                'items' => [
                    ['id' => $shelf3->id, 'sort_order' => 0],
                    ['id' => $shelf1->id, 'sort_order' => 1],
                    ['id' => $shelf2->id, 'sort_order' => 2],
                ],
            ]
        );

        $response->assertJson(['success' => true]);

        $this->assertDatabaseHas('storage_locations', ['id' => $shelf3->id, 'sort_order' => 0]);
        $this->assertDatabaseHas('storage_locations', ['id' => $shelf1->id, 'sort_order' => 1]);
        $this->assertDatabaseHas('storage_locations', ['id' => $shelf2->id, 'sort_order' => 2]);
    }

    public function test_reorder_ignores_items_from_another_location(): void
    {
        $user = User::factory()->create();
        $location = Location::factory()->create();
        $otherLocation = Location::factory()->create();
        $location->addUser($user, 'admin');
        $otherLocation->addUser($user, 'admin');

        $ownShelf = $location->storageLocations()->create(['name' => 'Own', 'sort_order' => 0]);
        $foreignShelf = $otherLocation->storageLocations()->create(['name' => 'Foreign', 'sort_order' => 5]);

        $response = $this->actingAs($user)->post(
            route('locations.storage-locations.reorder', $location),
            [
                'items' => [
                    ['id' => $ownShelf->id, 'sort_order' => 10],
                    ['id' => $foreignShelf->id, 'sort_order' => 99],
                ],
            ]
        );

        $response->assertJson(['success' => true]);

        // Own shelf updated
        $this->assertDatabaseHas('storage_locations', ['id' => $ownShelf->id, 'sort_order' => 10]);
        // Foreign shelf NOT updated
        $this->assertDatabaseHas('storage_locations', ['id' => $foreignShelf->id, 'sort_order' => 5]);
    }

    public function test_reorder_validates_items_array(): void
    {
        $user = User::factory()->create();
        $location = Location::factory()->create();
        $location->addUser($user, 'admin');

        $response = $this->actingAs($user)->postJson(
            route('locations.storage-locations.reorder', $location),
            ['items' => []]
        );

        $response->assertUnprocessable();
    }

    // ──────────────────────────────────────────────
    // Update Mode
    // ──────────────────────────────────────────────

    public function test_admin_can_update_storage_location_mode_to_freeform(): void
    {
        $user = User::factory()->create();
        $location = Location::factory()->create();
        $location->addUser($user, 'admin');

        $response = $this->actingAs($user)->patch(
            route('locations.storage-location-mode.update', $location),
            ['storage_location_mode' => 'freeform']
        );

        $response->assertRedirect();
        $response->assertSessionHas('success');

        $this->assertDatabaseHas('locations', [
            'id' => $location->id,
            'storage_location_mode' => 'freeform',
        ]);
    }

    public function test_admin_can_update_storage_location_mode_to_hierarchy(): void
    {
        $user = User::factory()->create();
        $location = Location::factory()->create();
        $location->addUser($user, 'admin');

        $response = $this->actingAs($user)->patch(
            route('locations.storage-location-mode.update', $location),
            ['storage_location_mode' => 'hierarchy']
        );

        $response->assertRedirect();

        $this->assertDatabaseHas('locations', [
            'id' => $location->id,
            'storage_location_mode' => 'hierarchy',
        ]);
    }

    public function test_admin_can_update_storage_location_mode_to_both(): void
    {
        $user = User::factory()->create();
        $location = Location::factory()->create();
        $location->addUser($user, 'admin');

        $response = $this->actingAs($user)->patch(
            route('locations.storage-location-mode.update', $location),
            ['storage_location_mode' => 'both']
        );

        $response->assertRedirect();

        $this->assertDatabaseHas('locations', [
            'id' => $location->id,
            'storage_location_mode' => 'both',
        ]);
    }

    public function test_update_mode_rejects_invalid_value(): void
    {
        $user = User::factory()->create();
        $location = Location::factory()->create();
        $location->addUser($user, 'admin');

        $response = $this->actingAs($user)->patch(
            route('locations.storage-location-mode.update', $location),
            ['storage_location_mode' => 'invalid']
        );

        $response->assertSessionHasErrors('storage_location_mode');
    }

    // ──────────────────────────────────────────────
    // Authorization: member blocked
    // ──────────────────────────────────────────────

    public function test_member_cannot_create_storage_location(): void
    {
        $user = User::factory()->create();
        $location = Location::factory()->create();
        $location->addUser($user, 'member');

        $response = $this->actingAs($user)->post(
            route('locations.storage-locations.store', $location),
            ['name' => 'Forbidden Shelf']
        );

        $response->assertForbidden();
    }

    public function test_member_cannot_update_storage_location(): void
    {
        $user = User::factory()->create();
        $location = Location::factory()->create();
        $location->addUser($user, 'member');

        $storage = $location->storageLocations()->create([
            'name' => 'Shelf A',
            'sort_order' => 0,
        ]);

        $response = $this->actingAs($user)->patch(
            route('locations.storage-locations.update', [$location, $storage]),
            ['name' => 'Hacked']
        );

        $response->assertForbidden();
    }

    public function test_member_cannot_delete_storage_location(): void
    {
        $user = User::factory()->create();
        $location = Location::factory()->create();
        $location->addUser($user, 'member');

        $storage = $location->storageLocations()->create([
            'name' => 'Shelf A',
            'sort_order' => 0,
        ]);

        $response = $this->actingAs($user)->delete(
            route('locations.storage-locations.destroy', [$location, $storage])
        );

        $response->assertForbidden();
    }

    public function test_member_cannot_reorder_storage_locations(): void
    {
        $user = User::factory()->create();
        $location = Location::factory()->create();
        $location->addUser($user, 'member');

        $shelf = $location->storageLocations()->create(['name' => 'Shelf 1', 'sort_order' => 0]);

        $response = $this->actingAs($user)->post(
            route('locations.storage-locations.reorder', $location),
            [
                'items' => [
                    ['id' => $shelf->id, 'sort_order' => 5],
                ],
            ]
        );

        $response->assertForbidden();
    }

    public function test_member_cannot_update_storage_location_mode(): void
    {
        $user = User::factory()->create();
        $location = Location::factory()->create();
        $location->addUser($user, 'member');

        $response = $this->actingAs($user)->patch(
            route('locations.storage-location-mode.update', $location),
            ['storage_location_mode' => 'freeform']
        );

        $response->assertForbidden();
    }

    public function test_unauthenticated_user_is_redirected(): void
    {
        $location = Location::factory()->create();

        $response = $this->post(
            route('locations.storage-locations.store', $location),
            ['name' => 'Shelf']
        );

        $response->assertRedirect(route('login'));
    }
}
