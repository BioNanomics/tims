<?php

namespace Tests\Feature;

use App\Models\Item;
use App\Models\Location;
use App\Models\TrustRelationship;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class GlobalItemSearchTest extends TestCase
{
    use RefreshDatabase;

    public function test_user_can_search_items_in_own_locations(): void
    {
        $user = User::factory()->create();
        $location = Location::factory()->create();
        $location->addUser($user, 'admin');

        $item1 = $location->items()->create([
            'name' => 'Widget Alpha',
            'sku' => 'WID-001',
            'quantity_on_hand' => 10,
            'consumable' => false,
        ]);

        $item2 = $location->items()->create([
            'name' => 'Gadget Beta',
            'sku' => 'GAD-002',
            'quantity_on_hand' => 5,
            'consumable' => true,
        ]);

        $response = $this->actingAs($user)->getJson(route('search.items', ['query' => 'Widget']));

        $response->assertOk();
        $response->assertJson([
            'results' => [
                [
                    'id' => $item1->id,
                    'name' => 'Widget Alpha',
                    'sku' => 'WID-001',
                    'quantity_on_hand' => 10,
                    'consumable' => false,
                    'location_id' => $location->id,
                    'location_name' => $location->name,
                    'is_trusted_item' => false,
                ],
            ],
        ]);
    }

    public function test_user_can_search_items_in_trusted_locations_with_browsing_permission(): void
    {
        $user = User::factory()->create();
        $ownLocation = Location::factory()->create(['name' => 'Own Location']);
        $trustedLocation = Location::factory()->create(['name' => 'Trusted Location']);

        $ownLocation->addUser($user, 'inventory_manager');

        // Create trust relationship with browsing permission
        TrustRelationship::create([
            'requester_location_id' => $ownLocation->id,
            'requested_location_id' => $trustedLocation->id,
            'status' => 'approved',
            'balance' => 0,
            'requested_allow_inventory_browsing' => true,
        ]);

        $ownItem = $ownLocation->items()->create([
            'name' => 'Own Widget',
            'sku' => 'OWN-001',
            'quantity_on_hand' => 10,
            'consumable' => false,
        ]);

        $trustedItem = $trustedLocation->items()->create([
            'name' => 'Trusted Widget',
            'sku' => 'TRU-001',
            'quantity_on_hand' => 5,
            'consumable' => false,
        ]);

        $response = $this->actingAs($user)->getJson(route('search.items', ['query' => 'Widget']));

        $response->assertOk();
        $response->assertJsonCount(2, 'results');
        
        $results = $response->json('results');
        
        // Find own item
        $ownItemResult = collect($results)->firstWhere('id', $ownItem->id);
        $this->assertNotNull($ownItemResult);
        $this->assertEquals('Own Widget', $ownItemResult['name']);
        $this->assertEquals(false, $ownItemResult['is_trusted_item']);
        
        // Find trusted item
        $trustedItemResult = collect($results)->firstWhere('id', $trustedItem->id);
        $this->assertNotNull($trustedItemResult);
        $this->assertEquals('Trusted Widget', $trustedItemResult['name']);
        $this->assertEquals(true, $trustedItemResult['is_trusted_item']);
    }

    public function test_user_cannot_search_items_in_trusted_locations_without_browsing_permission(): void
    {
        $user = User::factory()->create();
        $ownLocation = Location::factory()->create();
        $trustedLocation = Location::factory()->create();

        $ownLocation->addUser($user, 'inventory_manager');

        // Create trust relationship WITHOUT browsing permission
        TrustRelationship::create([
            'requester_location_id' => $ownLocation->id,
            'requested_location_id' => $trustedLocation->id,
            'status' => 'approved',
            'balance' => 0,
            'requested_allow_inventory_browsing' => false,
        ]);

        $trustedLocation->items()->create([
            'name' => 'Trusted Widget',
            'sku' => 'TRU-001',
            'quantity_on_hand' => 5,
            'consumable' => false,
        ]);

        $response = $this->actingAs($user)->getJson(route('search.items', ['query' => 'Widget']));

        $response->assertOk();
        $response->assertJsonCount(0, 'results');
    }

    public function test_user_cannot_search_items_in_revoked_trust_relationships(): void
    {
        $user = User::factory()->create();
        $ownLocation = Location::factory()->create();
        $trustedLocation = Location::factory()->create();

        $ownLocation->addUser($user, 'inventory_manager');

        // Create revoked trust relationship
        TrustRelationship::create([
            'requester_location_id' => $ownLocation->id,
            'requested_location_id' => $trustedLocation->id,
            'status' => 'approved',
            'balance' => 0,
            'requested_allow_inventory_browsing' => true,
            'revoked_at' => now(),
            'revoked_by_location_id' => $ownLocation->id,
        ]);

        $trustedLocation->items()->create([
            'name' => 'Trusted Widget',
            'sku' => 'TRU-001',
            'quantity_on_hand' => 5,
            'consumable' => false,
        ]);

        $response = $this->actingAs($user)->getJson(route('search.items', ['query' => 'Widget']));

        $response->assertOk();
        $response->assertJsonCount(0, 'results');
    }

    public function test_member_role_cannot_search_trusted_inventory(): void
    {
        $user = User::factory()->create();
        $ownLocation = Location::factory()->create();
        $trustedLocation = Location::factory()->create();

        // User is only a member, not inventory_manager
        $ownLocation->addUser($user, 'member');

        TrustRelationship::create([
            'requester_location_id' => $ownLocation->id,
            'requested_location_id' => $trustedLocation->id,
            'status' => 'approved',
            'balance' => 0,
            'requested_allow_inventory_browsing' => true,
        ]);

        $trustedLocation->items()->create([
            'name' => 'Trusted Widget',
            'sku' => 'TRU-001',
            'quantity_on_hand' => 5,
            'consumable' => false,
        ]);

        $response = $this->actingAs($user)->getJson(route('search.items', ['query' => 'Widget']));

        $response->assertOk();
        $response->assertJsonCount(0, 'results');
    }

    public function test_search_works_bidirectionally_for_trust_relationships(): void
    {
        $user = User::factory()->create();
        $location1 = Location::factory()->create(['name' => 'Location 1']);
        $location2 = Location::factory()->create(['name' => 'Location 2']);

        $location1->addUser($user, 'inventory_manager');

        // Location 1 is requester, Location 2 grants browsing
        TrustRelationship::create([
            'requester_location_id' => $location1->id,
            'requested_location_id' => $location2->id,
            'status' => 'approved',
            'balance' => 0,
            'requester_allow_inventory_browsing' => true, // Location 1 grants to Location 2
            'requested_allow_inventory_browsing' => true, // Location 2 grants to Location 1
        ]);

        $item2 = $location2->items()->create([
            'name' => 'Widget from Location 2',
            'sku' => 'L2-001',
            'quantity_on_hand' => 5,
            'consumable' => false,
        ]);

        $response = $this->actingAs($user)->getJson(route('search.items', ['query' => 'Widget']));

        $response->assertOk();
        $response->assertJsonCount(1, 'results');

        $result = $response->json('results.0');
        $this->assertEquals($item2->id, $result['id']);
        $this->assertEquals(true, $result['is_trusted_item']);
    }

    public function test_admin_can_search_all_items(): void
    {
        $admin = User::factory()->create(['is_admin' => true]);
        $location1 = Location::factory()->create();
        $location2 = Location::factory()->create();

        $item1 = $location1->items()->create([
            'name' => 'Widget 1',
            'sku' => 'W1',
            'quantity_on_hand' => 10,
            'consumable' => false,
        ]);

        $item2 = $location2->items()->create([
            'name' => 'Widget 2',
            'sku' => 'W2',
            'quantity_on_hand' => 5,
            'consumable' => false,
        ]);

        $response = $this->actingAs($admin)->getJson(route('search.items', ['query' => 'Widget']));

        $response->assertOk();
        $response->assertJsonCount(2, 'results');
    }

    public function test_search_by_sku(): void
    {
        $user = User::factory()->create();
        $location = Location::factory()->create();
        $location->addUser($user, 'admin');

        $item = $location->items()->create([
            'name' => 'Test Item',
            'sku' => 'UNIQUE-SKU-123',
            'quantity_on_hand' => 10,
            'consumable' => false,
        ]);

        $response = $this->actingAs($user)->getJson(route('search.items', ['query' => 'UNIQUE-SKU']));

        $response->assertOk();
        $response->assertJsonCount(1, 'results');
        $response->assertJsonPath('results.0.id', $item->id);
    }

    public function test_search_limits_results_to_20_items(): void
    {
        $user = User::factory()->create();
        $location = Location::factory()->create();
        $location->addUser($user, 'admin');

        // Create 25 items
        for ($i = 1; $i <= 25; $i++) {
            $location->items()->create([
                'name' => "Widget $i",
                'sku' => "W-$i",
                'quantity_on_hand' => 10,
                'consumable' => false,
            ]);
        }

        $response = $this->actingAs($user)->getJson(route('search.items', ['query' => 'Widget']));

        $response->assertOk();
        $response->assertJsonCount(20, 'results');
    }

    public function test_search_requires_query_parameter(): void
    {
        $user = User::factory()->create();

        $response = $this->actingAs($user)->getJson(route('search.items'));

        $response->assertUnprocessable();
        $response->assertJsonValidationErrors(['query']);
    }

    public function test_search_requires_authentication(): void
    {
        $response = $this->getJson(route('search.items', ['query' => 'test']));

        $response->assertUnauthorized();
    }

    public function test_search_by_notes(): void
    {
        $user = User::factory()->create();
        $location = Location::factory()->create();
        $location->addUser($user, 'admin');

        $item = $location->items()->create([
            'name' => 'Test Item',
            'sku' => 'TST-001',
            'notes' => 'This is a special testing widget',
            'quantity_on_hand' => 10,
            'consumable' => false,
        ]);

        $response = $this->actingAs($user)->getJson(route('search.items', ['query' => 'special testing']));

        $response->assertOk();
        $response->assertJsonCount(1, 'results');
        $response->assertJsonPath('results.0.id', $item->id);
    }

    public function test_search_returns_empty_array_when_no_locations(): void
    {
        $user = User::factory()->create();

        $response = $this->actingAs($user)->getJson(route('search.items', ['query' => 'Widget']));

        $response->assertOk();
        $response->assertJson(['results' => []]);
    }

    public function test_admin_can_search_and_browse_trusted_inventory(): void
    {
        // Create admin user at Location A
        $admin = User::factory()->create();
        $locationA = Location::factory()->create(['name' => 'Location A']);
        $locationA->addUser($admin, 'admin');

        // Create Location B with an item
        $locationB = Location::factory()->create(['name' => 'Location B']);
        $userB = User::factory()->create();
        $locationB->addUser($userB, 'admin');

        $itemB = Item::factory()->create([
            'location_id' => $locationB->id,
            'name' => 'Trusted Widget',
            'sku' => 'TW-001',
        ]);

        // Create trust relationship: A trusts B, B allows browsing
        $trust = TrustRelationship::create([
            'requester_location_id' => $locationA->id,
            'requested_location_id' => $locationB->id,
            'status' => 'approved',
            'requester_allow_inventory_browsing' => false,
            'requested_allow_inventory_browsing' => true,
        ]);

        // Step 1: Search should find the item
        $searchResponse = $this->actingAs($admin)->getJson(route('search.items', ['query' => 'Trusted']));

        $searchResponse->assertOk();
        $searchResponse->assertJsonCount(1, 'results');
        $searchResponse->assertJsonPath('results.0.name', 'Trusted Widget');
        $searchResponse->assertJsonPath('results.0.is_trusted_item', true);
        $searchResponse->assertJsonPath('results.0.location_id', $locationB->id);

        // Step 2: Browsing the trusted inventory should work (not return 403)
        $browseResponse = $this->actingAs($admin)->get(route('trusted-inventory.index', $locationB->id));

        $browseResponse->assertOk();
        $browseResponse->assertInertia(fn ($page) =>
            $page->component('TrustedInventory/Index')
                ->where('trustedLocation.id', $locationB->id)
                ->where('trustedLocation.name', 'Location B')
        );
    }
}
