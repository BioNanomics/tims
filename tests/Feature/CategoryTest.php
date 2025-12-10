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
}
