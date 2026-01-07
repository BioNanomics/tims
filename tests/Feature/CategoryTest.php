<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\Location;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class CategoryTest extends TestCase
{
    use RefreshDatabase;

    public function test_user_can_create_category(): void
    {
        $user = User::factory()->create();
        $location = Location::factory()->create();
        $location->addUser($user, 'admin');

        $response = $this->actingAs($user)->post(route('locations.categories.store', $location), [
            'name' => 'Electronics',
            'description' => 'Electronic components',
            'custom_fields' => [
                [
                    'name' => 'Voltage',
                    'type' => 'number',
                    'required' => true,
                ],
            ],
        ]);

        $response->assertRedirect(route('locations.categories.index', $location));

        $this->assertDatabaseHas('categories', [
            'location_id' => $location->id,
            'name' => 'Electronics',
            'description' => 'Electronic components',
        ]);
    }

    public function test_user_can_create_subcategory(): void
    {
        $user = User::factory()->create();
        $location = Location::factory()->create();
        $location->addUser($user, 'admin');

        $parent = Category::create([
            'location_id' => $location->id,
            'name' => 'Electronics',
            'sort_order' => 0,
        ]);

        $response = $this->actingAs($user)->post(route('locations.categories.store', $location), [
            'name' => 'Sensors',
            'description' => 'Various sensors',
            'parent_id' => $parent->id,
        ]);

        $response->assertRedirect(route('locations.categories.index', $location));

        $this->assertDatabaseHas('categories', [
            'location_id' => $location->id,
            'name' => 'Sensors',
            'parent_id' => $parent->id,
        ]);
    }

    public function test_user_can_update_category(): void
    {
        $user = User::factory()->create();
        $location = Location::factory()->create();
        $location->addUser($user, 'admin');

        $category = Category::create([
            'location_id' => $location->id,
            'name' => 'Electronics',
            'sort_order' => 0,
        ]);

        $response = $this->actingAs($user)->patch(route('locations.categories.update', [$location, $category]), [
            'name' => 'Electronic Components',
            'description' => 'Updated description',
        ]);

        $response->assertRedirect(route('locations.categories.index', $location));

        $this->assertDatabaseHas('categories', [
            'id' => $category->id,
            'name' => 'Electronic Components',
            'description' => 'Updated description',
        ]);
    }

    public function test_user_can_delete_empty_category(): void
    {
        $user = User::factory()->create();
        $location = Location::factory()->create();
        $location->addUser($user, 'admin');

        $category = Category::create([
            'location_id' => $location->id,
            'name' => 'Electronics',
            'sort_order' => 0,
        ]);

        $response = $this->actingAs($user)->delete(route('locations.categories.destroy', [$location, $category]));

        $response->assertRedirect(route('locations.categories.index', $location));

        $this->assertDatabaseMissing('categories', [
            'id' => $category->id,
        ]);
    }

    public function test_cannot_delete_category_with_children(): void
    {
        $user = User::factory()->create();
        $location = Location::factory()->create();
        $location->addUser($user, 'admin');

        $parent = Category::create([
            'location_id' => $location->id,
            'name' => 'Electronics',
            'sort_order' => 0,
        ]);

        $child = Category::create([
            'location_id' => $location->id,
            'parent_id' => $parent->id,
            'name' => 'Sensors',
            'sort_order' => 0,
        ]);

        $response = $this->actingAs($user)->delete(route('locations.categories.destroy', [$location, $parent]));

        $response->assertSessionHasErrors('category');

        $this->assertDatabaseHas('categories', [
            'id' => $parent->id,
        ]);
    }

    public function test_member_cannot_create_category(): void
    {
        $user = User::factory()->create();
        $location = Location::factory()->create();
        $location->addUser($user, 'member');

        $response = $this->actingAs($user)->post(route('locations.categories.store', $location), [
            'name' => 'Electronics',
        ]);

        $response->assertForbidden();
    }

    public function test_inventory_manager_can_create_category(): void
    {
        $user = User::factory()->create();
        $location = Location::factory()->create();
        $location->addUser($user, 'inventory_manager');

        $response = $this->actingAs($user)->post(route('locations.categories.store', $location), [
            'name' => 'Electronics',
        ]);

        $response->assertRedirect();
        $this->assertDatabaseHas('categories', [
            'location_id' => $location->id,
            'name' => 'Electronics',
        ]);
    }

    public function test_inventory_manager_can_edit_category(): void
    {
        $user = User::factory()->create();
        $location = Location::factory()->create();
        $location->addUser($user, 'inventory_manager');

        $category = Category::create([
            'location_id' => $location->id,
            'name' => 'Electronics',
            'sort_order' => 0,
        ]);

        $response = $this->actingAs($user)->patch(route('locations.categories.update', [$location, $category]), [
            'name' => 'Electronic Components',
        ]);

        $response->assertRedirect();
        $this->assertDatabaseHas('categories', [
            'id' => $category->id,
            'name' => 'Electronic Components',
        ]);
    }

    public function test_inventory_manager_can_delete_category(): void
    {
        $user = User::factory()->create();
        $location = Location::factory()->create();
        $location->addUser($user, 'inventory_manager');

        $category = Category::create([
            'location_id' => $location->id,
            'name' => 'Electronics',
            'sort_order' => 0,
        ]);

        $response = $this->actingAs($user)->delete(route('locations.categories.destroy', [$location, $category]));

        $response->assertRedirect();
        $this->assertDatabaseMissing('categories', [
            'id' => $category->id,
        ]);
    }

    public function test_user_can_create_category_with_custom_fields(): void
    {
        $user = User::factory()->create();
        $location = Location::factory()->create();
        $location->addUser($user, 'admin');

        $response = $this->actingAs($user)->post(route('locations.categories.store', $location), [
            'name' => 'Serialized Equipment',
            'description' => 'Items that require serial number tracking',
            'custom_fields' => [
                [
                    'name' => 'Serial Number',
                    'type' => 'text',
                    'required' => true,
                    'options' => [],
                ],
                [
                    'name' => 'Condition',
                    'type' => 'select',
                    'required' => false,
                    'options' => ['New', 'Used', 'Refurbished'],
                ],
                [
                    'name' => 'Has Warranty',
                    'type' => 'boolean',
                    'required' => false,
                    'options' => [],
                ],
            ],
        ]);

        $response->assertRedirect(route('locations.categories.index', $location));

        $category = Category::where('name', 'Serialized Equipment')->first();
        $this->assertNotNull($category);
        $this->assertCount(3, $category->custom_fields);
        $this->assertEquals('Serial Number', $category->custom_fields[0]['name']);
        $this->assertEquals('text', $category->custom_fields[0]['type']);
        $this->assertTrue($category->custom_fields[0]['required']);
        $this->assertEquals('Condition', $category->custom_fields[1]['name']);
        $this->assertEquals(['New', 'Used', 'Refurbished'], $category->custom_fields[1]['options']);
    }

    public function test_user_can_update_category_custom_fields(): void
    {
        $user = User::factory()->create();
        $location = Location::factory()->create();
        $location->addUser($user, 'admin');

        $category = Category::create([
            'location_id' => $location->id,
            'name' => 'Electronics',
            'sort_order' => 0,
            'custom_fields' => [
                ['name' => 'Voltage', 'type' => 'number', 'required' => false, 'options' => []],
            ],
        ]);

        $response = $this->actingAs($user)->patch(route('locations.categories.update', [$location, $category]), [
            'name' => 'Electronics',
            'custom_fields' => [
                ['name' => 'Voltage', 'type' => 'number', 'required' => true, 'options' => []],
                ['name' => 'Amperage', 'type' => 'number', 'required' => false, 'options' => []],
            ],
        ]);

        $response->assertRedirect(route('locations.categories.index', $location));

        $category->refresh();
        $this->assertCount(2, $category->custom_fields);
        $this->assertTrue($category->custom_fields[0]['required']);
        $this->assertEquals('Amperage', $category->custom_fields[1]['name']);
    }

    public function test_category_edit_page_includes_custom_fields(): void
    {
        $user = User::factory()->create();
        $location = Location::factory()->create();
        $location->addUser($user, 'admin');

        $category = Category::create([
            'location_id' => $location->id,
            'name' => 'Electronics',
            'sort_order' => 0,
            'custom_fields' => [
                ['name' => 'Serial Number', 'type' => 'text', 'required' => true, 'options' => []],
            ],
        ]);

        $response = $this->actingAs($user)->get(route('locations.categories.edit', [$location, $category]));

        $response->assertOk();
        $response->assertInertia(fn ($page) => $page
            ->component('Locations/Categories/Edit')
            ->where('category.custom_fields.0.name', 'Serial Number')
            ->where('category.custom_fields.0.type', 'text')
            ->where('category.custom_fields.0.required', true)
        );
    }

    public function test_custom_field_validation_requires_name_and_type(): void
    {
        $user = User::factory()->create();
        $location = Location::factory()->create();
        $location->addUser($user, 'admin');

        $response = $this->actingAs($user)->post(route('locations.categories.store', $location), [
            'name' => 'Test Category',
            'custom_fields' => [
                [
                    // Missing 'name' and 'type'
                    'required' => false,
                ],
            ],
        ]);

        $response->assertSessionHasErrors([
            'custom_fields.0.name',
            'custom_fields.0.type',
        ]);
    }

    public function test_custom_field_type_must_be_valid(): void
    {
        $user = User::factory()->create();
        $location = Location::factory()->create();
        $location->addUser($user, 'admin');

        $response = $this->actingAs($user)->post(route('locations.categories.store', $location), [
            'name' => 'Test Category',
            'custom_fields' => [
                [
                    'name' => 'Invalid Field',
                    'type' => 'invalid_type', // Should fail validation
                    'required' => false,
                ],
            ],
        ]);

        $response->assertSessionHasErrors(['custom_fields.0.type']);
    }
}
