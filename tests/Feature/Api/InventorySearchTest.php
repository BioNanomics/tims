<?php

namespace Tests\Feature\Api;

use App\Models\Item;
use App\Models\Location;
use App\Models\User;
use App\Models\Vendor;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class InventorySearchTest extends TestCase
{
    use RefreshDatabase;

    // ========== Search Endpoint Tests ==========

    public function test_search_returns_items_by_sku(): void
    {
        $user = User::factory()->create();
        $location = Location::factory()->create();
        $location->addUser($user, 'member');

        $item = Item::factory()->create([
            'location_id' => $location->id,
            'sku' => 'WIDGET-001',
            'name' => 'Test Widget',
        ]);

        $response = $this->actingAs($user)
            ->getJson(route('api.inventory.search', [
                'q' => 'WIDGET',
                'location_id' => $location->id,
            ]));

        $response->assertOk();
        $response->assertJsonCount(1, 'items');
        $response->assertJsonFragment([
            'id' => $item->id,
            'sku' => 'WIDGET-001',
            'name' => 'Test Widget',
        ]);
    }

    public function test_search_returns_items_by_name(): void
    {
        $user = User::factory()->create();
        $location = Location::factory()->create();
        $location->addUser($user, 'member');

        $item = Item::factory()->create([
            'location_id' => $location->id,
            'sku' => 'SKU-001',
            'name' => 'Amazing Widget',
        ]);

        $response = $this->actingAs($user)
            ->getJson(route('api.inventory.search', [
                'q' => 'Amazing',
                'location_id' => $location->id,
            ]));

        $response->assertOk();
        $response->assertJsonCount(1, 'items');
        $response->assertJsonFragment([
            'id' => $item->id,
            'name' => 'Amazing Widget',
        ]);
    }

    public function test_search_returns_items_by_notes(): void
    {
        $user = User::factory()->create();
        $location = Location::factory()->create();
        $location->addUser($user, 'member');

        $item = Item::factory()->create([
            'location_id' => $location->id,
            'sku' => 'SKU-001',
            'name' => 'Widget',
            'notes' => 'High quality electronic component',
        ]);

        $response = $this->actingAs($user)
            ->getJson(route('api.inventory.search', [
                'q' => 'electronic',
                'location_id' => $location->id,
            ]));

        $response->assertOk();
        $response->assertJsonCount(1, 'items');
        $response->assertJsonFragment([
            'id' => $item->id,
        ]);
    }

    public function test_search_filters_by_location(): void
    {
        $user = User::factory()->create();
        $location1 = Location::factory()->create();
        $location2 = Location::factory()->create();
        $location1->addUser($user, 'member');
        $location2->addUser($user, 'member');

        $item1 = Item::factory()->create([
            'location_id' => $location1->id,
            'sku' => 'WIDGET-001',
            'name' => 'Widget Location 1',
        ]);

        $item2 = Item::factory()->create([
            'location_id' => $location2->id,
            'sku' => 'WIDGET-002',
            'name' => 'Widget Location 2',
        ]);

        $response = $this->actingAs($user)
            ->getJson(route('api.inventory.search', [
                'q' => 'WIDGET',
                'location_id' => $location1->id,
            ]));

        $response->assertOk();
        $response->assertJsonCount(1, 'items');
        $response->assertJsonFragment(['id' => $item1->id]);
        $response->assertJsonMissing(['id' => $item2->id]);
    }

    public function test_search_includes_vendor_information(): void
    {
        $user = User::factory()->create();
        $location = Location::factory()->create();
        $location->addUser($user, 'member');

        $vendor = Vendor::factory()->create([
            'name' => 'Test Vendor',
            'location_id' => $location->id,
        ]);

        $item = Item::factory()->create([
            'location_id' => $location->id,
            'sku' => 'SKU-001',
            'name' => 'Widget',
        ]);

        $item->vendors()->attach($vendor->id, [
            'preference' => 1,
            'vendor_sku' => 'VENDOR-SKU-001',
            'product_link' => 'https://example.com/product',
        ]);

        $response = $this->actingAs($user)
            ->getJson(route('api.inventory.search', [
                'q' => 'Widget',
                'location_id' => $location->id,
            ]));

        $response->assertOk();
        $response->assertJsonFragment([
            'vendor_id' => $vendor->id,
            'vendor_name' => 'Test Vendor',
            'vendor_sku' => 'VENDOR-SKU-001',
            'product_url' => 'https://example.com/product',
        ]);
    }

    public function test_search_respects_limit_parameter(): void
    {
        $user = User::factory()->create();
        $location = Location::factory()->create();
        $location->addUser($user, 'member');

        // Create 15 items
        for ($i = 1; $i <= 15; $i++) {
            Item::factory()->create([
                'location_id' => $location->id,
                'sku' => "WIDGET-{$i}",
                'name' => "Widget {$i}",
            ]);
        }

        $response = $this->actingAs($user)
            ->getJson(route('api.inventory.search', [
                'q' => 'WIDGET',
                'location_id' => $location->id,
                'limit' => 5,
            ]));

        $response->assertOk();
        $response->assertJsonCount(5, 'items');
    }

    public function test_search_requires_authentication(): void
    {
        $location = Location::factory()->create();

        $response = $this->getJson(route('api.inventory.search', [
            'q' => 'test',
            'location_id' => $location->id,
        ]));

        $response->assertUnauthorized();
    }

    public function test_search_forbids_non_member_of_location(): void
    {
        $outsider = User::factory()->create();
        $otherTeam = Location::factory()->create();
        Location::factory()->create()->addUser($outsider, 'admin');

        Item::factory()->create([
            'location_id' => $otherTeam->id,
            'sku' => 'SECRET-001',
            'name' => 'Secret Widget',
        ]);

        $response = $this->actingAs($outsider)
            ->getJson(route('api.inventory.search', [
                'q' => 'Secret',
                'location_id' => $otherTeam->id,
            ]));

        $response->assertForbidden();
        $response->assertJsonMissing(['name' => 'Secret Widget']);
    }

    public function test_search_allows_global_admin_for_any_location(): void
    {
        $admin = User::factory()->create(['is_admin' => true]);
        $location = Location::factory()->create();

        $item = Item::factory()->create([
            'location_id' => $location->id,
            'sku' => 'ADMIN-001',
            'name' => 'Admin Widget',
        ]);

        $response = $this->actingAs($admin)
            ->getJson(route('api.inventory.search', [
                'q' => 'Admin',
                'location_id' => $location->id,
            ]));

        $response->assertOk();
        $response->assertJsonFragment(['id' => $item->id]);
    }

    public function test_search_validates_query_minimum_length(): void
    {
        $user = User::factory()->create();
        $location = Location::factory()->create();
        $location->addUser($user, 'member');

        $response = $this->actingAs($user)
            ->getJson(route('api.inventory.search', [
                'q' => 'a',
                'location_id' => $location->id,
            ]));

        $response->assertStatus(422);
        $response->assertJsonValidationErrors('q');
    }

    public function test_search_validates_location_exists(): void
    {
        $user = User::factory()->create();

        $response = $this->actingAs($user)
            ->getJson(route('api.inventory.search', [
                'q' => 'test',
                'location_id' => 99999,
            ]));

        $response->assertStatus(422);
        $response->assertJsonValidationErrors('location_id');
    }

    // ========== Find By SKU Endpoint Tests ==========

    public function test_find_by_sku_returns_exact_match(): void
    {
        $user = User::factory()->create();
        $location = Location::factory()->create();
        $location->addUser($user, 'member');

        $item = Item::factory()->create([
            'location_id' => $location->id,
            'sku' => 'EXACT-SKU-001',
            'name' => 'Exact Match Widget',
        ]);

        $response = $this->actingAs($user)
            ->getJson(route('api.inventory.find-by-sku', [
                'sku' => 'EXACT-SKU-001',
                'location_id' => $location->id,
            ]));

        $response->assertOk();
        $response->assertJsonFragment([
            'id' => $item->id,
            'sku' => 'EXACT-SKU-001',
            'name' => 'Exact Match Widget',
        ]);
    }

    public function test_find_by_sku_returns_null_when_not_found(): void
    {
        $user = User::factory()->create();
        $location = Location::factory()->create();
        $location->addUser($user, 'member');

        $response = $this->actingAs($user)
            ->getJson(route('api.inventory.find-by-sku', [
                'sku' => 'NONEXISTENT-SKU',
                'location_id' => $location->id,
            ]));

        $response->assertOk();
        $response->assertJson(['item' => null]);
    }

    public function test_find_by_sku_filters_by_location(): void
    {
        $user = User::factory()->create();
        $location1 = Location::factory()->create();
        $location2 = Location::factory()->create();
        $location1->addUser($user, 'member');
        $location2->addUser($user, 'member');

        $item1 = Item::factory()->create([
            'location_id' => $location1->id,
            'sku' => 'SHARED-SKU',
            'name' => 'Item in Location 1',
        ]);

        $item2 = Item::factory()->create([
            'location_id' => $location2->id,
            'sku' => 'SHARED-SKU',
            'name' => 'Item in Location 2',
        ]);

        $response = $this->actingAs($user)
            ->getJson(route('api.inventory.find-by-sku', [
                'sku' => 'SHARED-SKU',
                'location_id' => $location1->id,
            ]));

        $response->assertOk();
        $response->assertJsonFragment(['id' => $item1->id]);
        $response->assertJsonMissing(['id' => $item2->id]);
    }

    public function test_find_by_sku_requires_authentication(): void
    {
        $location = Location::factory()->create();

        $response = $this->getJson(route('api.inventory.find-by-sku', [
            'sku' => 'TEST-SKU',
            'location_id' => $location->id,
        ]));

        $response->assertUnauthorized();
    }

    public function test_find_by_sku_forbids_non_member_of_location(): void
    {
        $outsider = User::factory()->create();
        $otherTeam = Location::factory()->create();
        Location::factory()->create()->addUser($outsider, 'admin');

        Item::factory()->create([
            'location_id' => $otherTeam->id,
            'sku' => 'SECRET-001',
            'name' => 'Secret Widget',
        ]);

        $response = $this->actingAs($outsider)
            ->getJson(route('api.inventory.find-by-sku', [
                'sku' => 'SECRET-001',
                'location_id' => $otherTeam->id,
            ]));

        $response->assertForbidden();
        $response->assertJsonMissing(['name' => 'Secret Widget']);
    }

    public function test_find_by_sku_allows_global_admin_for_any_location(): void
    {
        $admin = User::factory()->create(['is_admin' => true]);
        $location = Location::factory()->create();

        $item = Item::factory()->create([
            'location_id' => $location->id,
            'sku' => 'ADMIN-001',
            'name' => 'Admin Widget',
        ]);

        $response = $this->actingAs($admin)
            ->getJson(route('api.inventory.find-by-sku', [
                'sku' => 'ADMIN-001',
                'location_id' => $location->id,
            ]));

        $response->assertOk();
        $response->assertJsonFragment(['id' => $item->id, 'sku' => 'ADMIN-001']);
    }

    public function test_find_by_sku_validates_sku_required(): void
    {
        $user = User::factory()->create();
        $location = Location::factory()->create();
        $location->addUser($user, 'member');

        $response = $this->actingAs($user)
            ->getJson(route('api.inventory.find-by-sku', [
                'location_id' => $location->id,
            ]));

        $response->assertStatus(422);
        $response->assertJsonValidationErrors('sku');
    }

    public function test_find_by_sku_validates_location_exists(): void
    {
        $user = User::factory()->create();

        $response = $this->actingAs($user)
            ->getJson(route('api.inventory.find-by-sku', [
                'sku' => 'TEST-SKU',
                'location_id' => 99999,
            ]));

        $response->assertStatus(422);
        $response->assertJsonValidationErrors('location_id');
    }
}


