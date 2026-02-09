<?php

namespace Tests\Feature;

use App\Models\Item;
use App\Models\ItemCheckout;
use App\Models\Location;
use App\Models\TrustRelationship;
use App\Models\User;
use App\Services\SearchSynonymService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class SearchSynonymTest extends TestCase
{
    use RefreshDatabase;

    /**
     * Test that SearchSynonymService correctly expands synonyms.
     */
    public function test_search_synonym_service_expands_inch_synonyms(): void
    {
        $result = SearchSynonymService::normalizeAndExpandQuery('1 inch pipe');
        
        $this->assertCount(3, $result);
        $this->assertEquals('1', $result[0]);
        $this->assertIsArray($result[1]);
        $this->assertContains('inch', $result[1]);
        $this->assertContains('in', $result[1]);
        $this->assertContains('inches', $result[1]);
        $this->assertEquals('pipe', $result[2]);
    }

    public function test_search_synonym_service_expands_foot_synonyms(): void
    {
        $result = SearchSynonymService::normalizeAndExpandQuery('5 ft cable');
        
        $this->assertCount(3, $result);
        $this->assertEquals('5', $result[0]);
        $this->assertIsArray($result[1]);
        $this->assertContains('foot', $result[1]);
        $this->assertContains('ft', $result[1]);
        $this->assertContains('feet', $result[1]);
        $this->assertEquals('cable', $result[2]);
    }

    public function test_search_synonym_service_expands_pound_synonyms(): void
    {
        $result = SearchSynonymService::normalizeAndExpandQuery('10 lb weight');
        
        $this->assertCount(3, $result);
        $this->assertEquals('10', $result[0]);
        $this->assertIsArray($result[1]);
        $this->assertContains('pound', $result[1]);
        $this->assertContains('lb', $result[1]);
        $this->assertContains('lbs', $result[1]);
        $this->assertContains('pounds', $result[1]);
        $this->assertEquals('weight', $result[2]);
    }

    public function test_search_synonym_service_handles_non_synonym_words(): void
    {
        $result = SearchSynonymService::normalizeAndExpandQuery('blue widget');
        
        $this->assertCount(2, $result);
        $this->assertEquals('blue', $result[0]);
        $this->assertEquals('widget', $result[1]);
    }

    public function test_search_synonym_service_normalizes_special_characters(): void
    {
        // Test that quotes are normalized
        $result = SearchSynonymService::normalizeAndExpandQuery('1" pipe');
        
        $this->assertCount(2, $result);
        $this->assertEquals('1', $result[0]);
        $this->assertEquals('pipe', $result[1]);
    }

    /**
     * Test ItemController search with synonyms.
     */
    public function test_item_search_matches_inch_with_in(): void
    {
        $user = User::factory()->create();
        $location = Location::factory()->create();
        $location->addUser($user, 'admin');

        $item = $location->items()->create([
            'name' => '1 inch PVC pipe',
            'quantity_on_hand' => 10,
            'consumable' => false,
        ]);

        // Search with "in" should match item with "inch"
        $response = $this->actingAs($user)->get(route('locations.items.index', [
            'location' => $location->id,
            'search' => '1 in pipe',
        ]));

        $response->assertOk();
        $response->assertInertia(fn ($page) => $page
            ->has('items.data', 1)
            ->where('items.data.0.id', $item->id)
        );
    }

    public function test_item_search_matches_in_with_inch(): void
    {
        $user = User::factory()->create();
        $location = Location::factory()->create();
        $location->addUser($user, 'admin');

        $item = $location->items()->create([
            'name' => '2 in copper tubing',
            'quantity_on_hand' => 5,
            'consumable' => false,
        ]);

        // Search with "inch" should match item with "in"
        $response = $this->actingAs($user)->get(route('locations.items.index', [
            'location' => $location->id,
            'search' => '2 inch copper',
        ]));

        $response->assertOk();
        $response->assertInertia(fn ($page) => $page
            ->has('items.data', 1)
            ->where('items.data.0.id', $item->id)
        );
    }

    public function test_item_search_matches_foot_with_ft(): void
    {
        $user = User::factory()->create();
        $location = Location::factory()->create();
        $location->addUser($user, 'admin');

        $item = $location->items()->create([
            'name' => '6 foot ladder',
            'quantity_on_hand' => 3,
            'consumable' => false,
        ]);

        // Search with "ft" should match item with "foot"
        $response = $this->actingAs($user)->get(route('locations.items.index', [
            'location' => $location->id,
            'search' => '6 ft ladder',
        ]));

        $response->assertOk();
        $response->assertInertia(fn ($page) => $page
            ->has('items.data', 1)
        );
    }

    public function test_item_search_matches_pound_with_lb(): void
    {
        $user = User::factory()->create();
        $location = Location::factory()->create();
        $location->addUser($user, 'admin');

        $item = $location->items()->create([
            'name' => '5 pound dumbbell',
            'quantity_on_hand' => 10,
            'consumable' => false,
        ]);

        // Search with "lb" should match item with "pound"
        $response = $this->actingAs($user)->get(route('locations.items.index', [
            'location' => $location->id,
            'search' => '5 lb dumbbell',
        ]));

        $response->assertOk();
        $response->assertInertia(fn ($page) => $page
            ->has('items.data', 1)
            ->where('items.data.0.id', $item->id)
        );
    }

    /**
     * Test GlobalItemSearchController with synonyms.
     */
    public function test_global_search_matches_inch_with_in(): void
    {
        $user = User::factory()->create();
        $location = Location::factory()->create();
        $location->addUser($user, 'admin');

        $item = $location->items()->create([
            'name' => '3 inch bolt',
            'sku' => 'BOLT-3IN',
            'quantity_on_hand' => 20,
            'consumable' => false,
        ]);

        // Search with "in" should match item with "inch"
        $response = $this->actingAs($user)->getJson(route('search.items', ['query' => '3 in bolt']));

        $response->assertOk();
        $response->assertJsonCount(1, 'results');
        $response->assertJsonPath('results.0.id', $item->id);
    }

    public function test_global_search_matches_meter_with_m(): void
    {
        $user = User::factory()->create();
        $location = Location::factory()->create();
        $location->addUser($user, 'admin');

        $item = $location->items()->create([
            'name' => '10 meter cable',
            'quantity_on_hand' => 5,
            'consumable' => false,
        ]);

        // Search with "m" should match item with "meter"
        $response = $this->actingAs($user)->getJson(route('search.items', ['query' => '10 m cable']));

        $response->assertOk();
        $response->assertJsonCount(1, 'results');
        $response->assertJsonPath('results.0.name', '10 meter cable');
    }

    public function test_global_search_matches_gallon_with_gal(): void
    {
        $user = User::factory()->create();
        $location = Location::factory()->create();
        $location->addUser($user, 'admin');

        $item = $location->items()->create([
            'name' => '5 gallon bucket',
            'quantity_on_hand' => 15,
            'consumable' => false,
        ]);

        // Search with "gal" should match item with "gallon"
        $response = $this->actingAs($user)->getJson(route('search.items', ['query' => '5 gal bucket']));

        $response->assertOk();
        $response->assertJsonCount(1, 'results');
        $response->assertJsonPath('results.0.id', $item->id);
    }

    /**
     * Test ItemCheckoutController search with synonyms.
     */
    public function test_checkout_search_matches_inch_with_in(): void
    {
        $user = User::factory()->create();
        $location = Location::factory()->create();
        $location->addUser($user, 'admin');

        $item = $location->items()->create([
            'name' => '4 inch wrench',
            'quantity_on_hand' => 10,
            'consumable' => false,
        ]);

        $item->checkouts()->create([
            'user_id' => $user->id,
            'quantity' => 1,
            'checked_out_at' => now(),
        ]);

        // Search with "in" should match checkout with "inch"
        $response = $this->actingAs($user)->get(route('locations.checkouts.index', [
            'location' => $location->id,
            'search' => '4 in wrench',
        ]));

        $response->assertOk();
        $response->assertInertia(fn ($page) => $page
            ->has('checkouts.data', 1)
        );
    }

    public function test_checkout_search_matches_kilogram_with_kg(): void
    {
        $user = User::factory()->create();
        $location = Location::factory()->create();
        $location->addUser($user, 'admin');

        $item = $location->items()->create([
            'name' => '2 kilogram weight',
            'quantity_on_hand' => 8,
            'consumable' => false,
        ]);

        $item->checkouts()->create([
            'user_id' => $user->id,
            'quantity' => 1,
            'checked_out_at' => now(),
        ]);

        // Search with "kg" should match checkout with "kilogram"
        $response = $this->actingAs($user)->get(route('locations.checkouts.index', [
            'location' => $location->id,
            'search' => '2 kg weight',
        ]));

        $response->assertOk();
        $response->assertInertia(fn ($page) => $page
            ->has('checkouts.data', 1)
        );
    }

    /**
     * Test TrustedInventoryController search with synonyms.
     */
    public function test_trusted_inventory_search_matches_inch_with_in(): void
    {
        $userA = User::factory()->create();
        $userB = User::factory()->create();

        $locationA = Location::factory()->create();
        $locationB = Location::factory()->create();

        $locationA->addUser($userA, 'admin');
        $locationB->addUser($userB, 'admin');

        // Create trust relationship allowing A to browse B's inventory
        // LocationA is requester, LocationB is requested
        // LocationB grants browsing permission to LocationA
        TrustRelationship::create([
            'requester_location_id' => $locationA->id,
            'requested_location_id' => $locationB->id,
            'status' => 'approved',
            'requested_at' => now(),
            'responded_at' => now(),
            'balance' => 0,
            'requested_allow_inventory_browsing' => true, // LocationB grants permission
        ]);

        $item = $locationB->items()->create([
            'name' => '8 inch pipe',
            'quantity_on_hand' => 12,
            'consumable' => false,
        ]);

        // User A searches trusted inventory with "in" should match item with "inch"
        $response = $this->actingAs($userA)->get(route('trusted-inventory.index', [
            $locationB,
            'search' => '8 in pipe',
        ]));

        $response->assertOk();
        $response->assertInertia(fn ($page) => $page
            ->has('items.data', 1)
            ->where('items.data.0.id', $item->id)
        );
    }

    public function test_trusted_inventory_search_matches_liter_with_l(): void
    {
        $userA = User::factory()->create();
        $userB = User::factory()->create();

        $locationA = Location::factory()->create();
        $locationB = Location::factory()->create();

        $locationA->addUser($userA, 'admin');
        $locationB->addUser($userB, 'admin');

        // Create trust relationship allowing A to browse B's inventory
        // LocationA is requester, LocationB is requested
        // LocationB grants browsing permission to LocationA
        TrustRelationship::create([
            'requester_location_id' => $locationA->id,
            'requested_location_id' => $locationB->id,
            'status' => 'approved',
            'requested_at' => now(),
            'responded_at' => now(),
            'balance' => 0,
            'requested_allow_inventory_browsing' => true, // LocationB grants permission
        ]);

        $item = $locationB->items()->create([
            'name' => '2 liter bottle',
            'quantity_on_hand' => 50,
            'consumable' => true,
        ]);

        // User A searches with "l" should match item with "liter"
        $response = $this->actingAs($userA)->get(route('trusted-inventory.index', [
            $locationB,
            'search' => '2 l bottle',
        ]));

        $response->assertOk();
        $response->assertInertia(fn ($page) => $page
            ->has('items.data', 1)
            ->where('items.data.0.name', '2 liter bottle')
        );
    }

    /**
     * Test that synonym matching works in SKU and notes fields.
     */
    public function test_synonym_matching_in_sku_field(): void
    {
        $user = User::factory()->create();
        $location = Location::factory()->create();
        $location->addUser($user, 'admin');

        $item = $location->items()->create([
            'name' => 'Copper tubing',
            'sku' => '1-INCH-CU',
            'quantity_on_hand' => 10,
            'consumable' => false,
        ]);

        // Search with "in" should match SKU with "inch"
        $response = $this->actingAs($user)->get(route('locations.items.index', [
            'location' => $location->id,
            'search' => '1 in cu',
        ]));

        $response->assertOk();
        $response->assertInertia(fn ($page) => $page
            ->has('items.data', 1)
            ->where('items.data.0.id', $item->id)
        );
    }

    public function test_synonym_matching_in_notes_field(): void
    {
        $user = User::factory()->create();
        $location = Location::factory()->create();
        $location->addUser($user, 'admin');

        $item = $location->items()->create([
            'name' => 'Steel rod',
            'notes' => 'Available in 3 foot lengths',
            'quantity_on_hand' => 25,
            'consumable' => false,
        ]);

        // Search with "ft" should match notes with "foot"
        $response = $this->actingAs($user)->get(route('locations.items.index', [
            'location' => $location->id,
            'search' => '3 ft lengths',
        ]));

        $response->assertOk();
        $response->assertInertia(fn ($page) => $page
            ->has('items.data', 1)
            ->where('items.data.0.id', $item->id)
        );
    }

    /**
     * Test that multiple synonyms in one search work correctly.
     */
    public function test_multiple_synonyms_in_one_search(): void
    {
        $user = User::factory()->create();
        $location = Location::factory()->create();
        $location->addUser($user, 'admin');

        $item = $location->items()->create([
            'name' => '6 foot by 2 inch board',
            'quantity_on_hand' => 15,
            'consumable' => false,
        ]);

        // Search with "ft" and "in" should match item with "foot" and "inch"
        $response = $this->actingAs($user)->get(route('locations.items.index', [
            'location' => $location->id,
            'search' => '6 ft 2 in board',
        ]));

        $response->assertOk();
        $response->assertInertia(fn ($page) => $page
            ->has('items.data', 1)
            ->where('items.data.0.id', $item->id)
        );
    }

    /**
     * Test that non-matching synonyms don't return false positives.
     */
    public function test_synonym_search_does_not_match_unrelated_items(): void
    {
        $user = User::factory()->create();
        $location = Location::factory()->create();
        $location->addUser($user, 'admin');

        $location->items()->create([
            'name' => '1 inch pipe',
            'quantity_on_hand' => 10,
            'consumable' => false,
        ]);

        $location->items()->create([
            'name' => '2 foot ladder',
            'quantity_on_hand' => 5,
            'consumable' => false,
        ]);

        // Search for "3 in" should not match "1 inch" or "2 foot"
        $response = $this->actingAs($user)->get(route('locations.items.index', [
            'location' => $location->id,
            'search' => '3 in',
        ]));

        $response->assertOk();
        $response->assertInertia(fn ($page) => $page
            ->has('items.data', 0)
        );
    }

    /**
     * Test SearchSynonymService::getSpaceRemovedQuery() method.
     * Unit symbols like " (inches) and ° (degrees) are replaced with their text equivalents.
     */
    public function test_get_space_removed_query_removes_spaces_and_special_chars(): void
    {
        $this->assertEquals('48in', SearchSynonymService::getSpaceRemovedQuery('48 in'));
        $this->assertEquals('48in', SearchSynonymService::getSpaceRemovedQuery('48in'));
        $this->assertEquals('48in', SearchSynonymService::getSpaceRemovedQuery('48-in'));
        $this->assertEquals('48in', SearchSynonymService::getSpaceRemovedQuery('48_in'));
        $this->assertEquals('cancoder', SearchSynonymService::getSpaceRemovedQuery('can coder'));
        $this->assertEquals('cancoder', SearchSynonymService::getSpaceRemovedQuery('can-coder'));
        $this->assertEquals('cancoder', SearchSynonymService::getSpaceRemovedQuery('CANCoder'));

        // Unit symbols are replaced with text equivalents
        $this->assertEquals('48in', SearchSynonymService::getSpaceRemovedQuery('48"'));  // " → in
        $this->assertEquals('48inpipe', SearchSynonymService::getSpaceRemovedQuery('48" pipe'));  // " → in
        $this->assertEquals('90deg', SearchSynonymService::getSpaceRemovedQuery('90°'));  // ° → deg
    }

    /**
     * Test space-insensitive search: "48in" matches item named '48"' (with inch symbol).
     * The " symbol is replaced with "in" during normalization, so "48"" becomes "48in".
     */
    public function test_space_insensitive_search_48in_matches_48_inch_symbol(): void
    {
        $user = User::factory()->create();
        $location = Location::factory()->create();
        $location->addUser($user, 'admin');

        $item = $location->items()->create([
            'name' => '48"',  // Item with inch symbol
            'quantity_on_hand' => 10,
            'consumable' => false,
        ]);

        // Search for "48in" should match item named '48"'
        $response = $this->actingAs($user)->get(route('locations.items.index', [
            $location,
            'search' => '48in',
        ]));

        $response->assertOk();
        $response->assertInertia(fn ($page) => $page
            ->has('items.data', 1)
            ->where('items.data.0.name', '48"')
        );
    }

    /**
     * Test space-insensitive search: "48in" matches "48 inch pipe".
     */
    public function test_space_insensitive_search_48in_matches_48_inch_pipe(): void
    {
        $user = User::factory()->create();
        $location = Location::factory()->create();
        $location->addUser($user, 'admin');

        $location->items()->create([
            'name' => '48 inch pipe',
            'quantity_on_hand' => 10,
            'consumable' => false,
        ]);

        // Search for "48in" should match "48 inch pipe" via space-insensitive matching
        $response = $this->actingAs($user)->get(route('locations.items.index', [
            'location' => $location->id,
            'search' => '48in',
        ]));

        $response->assertOk();
        $response->assertInertia(fn ($page) => $page
            ->has('items.data', 1)
            ->where('items.data.0.name', '48 inch pipe')
        );
    }

    /**
     * Test space-insensitive search: "cancoder" matches "CAN Coder Module".
     */
    public function test_space_insensitive_search_cancoder_matches_can_coder(): void
    {
        $user = User::factory()->create();
        $location = Location::factory()->create();
        $location->addUser($user, 'admin');

        $location->items()->create([
            'name' => 'CAN Coder Module',
            'quantity_on_hand' => 5,
            'consumable' => false,
        ]);

        // Search for "cancoder" should match "CAN Coder Module" via space-insensitive matching
        $response = $this->actingAs($user)->get(route('locations.items.index', [
            'location' => $location->id,
            'search' => 'cancoder',
        ]));

        $response->assertOk();
        $response->assertInertia(fn ($page) => $page
            ->has('items.data', 1)
            ->where('items.data.0.name', 'CAN Coder Module')
        );
    }

    /**
     * Test space-insensitive search: "can coder" matches "CANCoder".
     */
    public function test_space_insensitive_search_can_coder_matches_cancoder(): void
    {
        $user = User::factory()->create();
        $location = Location::factory()->create();
        $location->addUser($user, 'admin');

        $location->items()->create([
            'name' => 'CANCoder',
            'quantity_on_hand' => 3,
            'consumable' => false,
        ]);

        // Search for "can coder" should match "CANCoder" via space-insensitive matching
        $response = $this->actingAs($user)->get(route('locations.items.index', [
            'location' => $location->id,
            'search' => 'can coder',
        ]));

        $response->assertOk();
        $response->assertInertia(fn ($page) => $page
            ->has('items.data', 1)
            ->where('items.data.0.name', 'CANCoder')
        );
    }

    /**
     * Test space-insensitive search works with hyphens: "can-coder" matches "CAN Coder".
     */
    public function test_space_insensitive_search_handles_hyphens(): void
    {
        $user = User::factory()->create();
        $location = Location::factory()->create();
        $location->addUser($user, 'admin');

        $location->items()->create([
            'name' => 'CAN Coder',
            'quantity_on_hand' => 2,
            'consumable' => false,
        ]);

        // Search for "can-coder" should match "CAN Coder" via space-insensitive matching
        $response = $this->actingAs($user)->get(route('locations.items.index', [
            'location' => $location->id,
            'search' => 'can-coder',
        ]));

        $response->assertOk();
        $response->assertInertia(fn ($page) => $page
            ->has('items.data', 1)
            ->where('items.data.0.name', 'CAN Coder')
        );
    }

    /**
     * Test space-insensitive search works with synonym expansion.
     * "48in" should match "48 inch pipe" via both synonym expansion and space-insensitive matching.
     */
    public function test_space_insensitive_works_with_synonym_expansion(): void
    {
        $user = User::factory()->create();
        $location = Location::factory()->create();
        $location->addUser($user, 'admin');

        $location->items()->create([
            'name' => '48 inch aluminum pipe',
            'quantity_on_hand' => 8,
            'consumable' => false,
        ]);

        // Search for "48in" should match via space-insensitive matching
        $response = $this->actingAs($user)->get(route('locations.items.index', [
            'location' => $location->id,
            'search' => '48in',
        ]));

        $response->assertOk();
        $response->assertInertia(fn ($page) => $page
            ->has('items.data', 1)
            ->where('items.data.0.name', '48 inch aluminum pipe')
        );
    }

    /**
     * Test space-insensitive search in GlobalItemSearchController.
     */
    public function test_global_search_space_insensitive_matching(): void
    {
        $user = User::factory()->create();
        $location = Location::factory()->create();
        $location->addUser($user, 'admin');

        $location->items()->create([
            'name' => '48 inch pipe',
            'quantity_on_hand' => 10,
            'consumable' => false,
        ]);

        // Search for "48in" should match "48 inch pipe"
        $response = $this->actingAs($user)->get(route('search.items', [
            'query' => '48in',
        ]));

        $response->assertOk();
        $data = $response->json();
        $this->assertCount(1, $data['results']);
        $this->assertEquals('48 inch pipe', $data['results'][0]['name']);
    }

    /**
     * Test space-insensitive search in TrustedInventoryController.
     */
    public function test_trusted_inventory_space_insensitive_matching(): void
    {
        $userA = User::factory()->create();
        $locationA = Location::factory()->create();
        $locationA->addUser($userA, 'admin');

        $userB = User::factory()->create();
        $locationB = Location::factory()->create();
        $locationB->addUser($userB, 'admin');

        // Create trust relationship allowing A to browse B's inventory
        TrustRelationship::create([
            'requester_location_id' => $locationA->id,
            'requested_location_id' => $locationB->id,
            'status' => 'approved',
            'requested_at' => now(),
            'responded_at' => now(),
            'balance' => 0,
            'requested_allow_inventory_browsing' => true,
        ]);

        $locationB->items()->create([
            'name' => 'CAN Coder Module',
            'quantity_on_hand' => 5,
            'consumable' => false,
        ]);

        // Search for "cancoder" should match "CAN Coder Module"
        $response = $this->actingAs($userA)->get(route('trusted-inventory.index', [
            $locationB,
            'search' => 'cancoder',
        ]));

        $response->assertOk();
        $response->assertInertia(fn ($page) => $page
            ->has('items.data', 1)
            ->where('items.data.0.name', 'CAN Coder Module')
        );
    }

    /**
     * Test space-insensitive search in ItemCheckoutController.
     */
    public function test_checkout_search_space_insensitive_matching(): void
    {
        $user = User::factory()->create();
        $location = Location::factory()->create();
        $location->addUser($user, 'admin');

        $item = $location->items()->create([
            'name' => '48 inch pipe',
            'quantity_on_hand' => 10,
            'consumable' => false,
        ]);

        ItemCheckout::factory()->create([
            'item_id' => $item->id,
            'user_id' => $user->id,
            'borrowing_location_id' => $location->id,
            'quantity' => 1,
            'checked_out_at' => now(),
            'expected_return_at' => now()->addDays(7),
        ]);

        // Search for "48in" should match checkout with "48 inch pipe"
        $response = $this->actingAs($user)->get(route('locations.checkouts.index', [
            'location' => $location->id,
            'search' => '48in',
        ]));

        $response->assertOk();
        $response->assertInertia(fn ($page) => $page
            ->has('checkouts.data', 1)
        );
    }
}
