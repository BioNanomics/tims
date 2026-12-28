<?php

namespace Tests\Feature;

use App\Models\Item;
use App\Models\Location;
use App\Models\User;
use App\Models\Vendor;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class CheckoutSearchTest extends TestCase
{
    use RefreshDatabase;

    public function test_search_checkouts_by_item_name(): void
    {
        $user = User::factory()->create();
        $location = Location::factory()->create();
        $location->addUser($user, 'admin');

        $item1 = $location->items()->create(['name' => 'Widget Alpha', 'quantity_on_hand' => 10, 'consumable' => false]);
        $item2 = $location->items()->create(['name' => 'Widget Beta', 'quantity_on_hand' => 5, 'consumable' => false]);
        $item3 = $location->items()->create(['name' => 'Gadget Gamma', 'quantity_on_hand' => 3, 'consumable' => false]);

        // Create checkouts for all items
        $item1->checkouts()->create(['user_id' => $user->id, 'quantity' => 1, 'checked_out_at' => now()]);
        $item2->checkouts()->create(['user_id' => $user->id, 'quantity' => 1, 'checked_out_at' => now()]);
        $item3->checkouts()->create(['user_id' => $user->id, 'quantity' => 1, 'checked_out_at' => now()]);

        $response = $this->actingAs($user)->get(route('locations.checkouts.index', [
            'location' => $location->id,
            'search' => 'Widget',
        ]));

        $response->assertOk();
        $response->assertInertia(fn ($page) => $page
            ->component('Locations/Checkouts/Index')
            ->has('checkouts.data', 2)
            ->where('filters.search', 'Widget')
        );
    }

    public function test_search_checkouts_by_sku(): void
    {
        $user = User::factory()->create();
        $location = Location::factory()->create();
        $location->addUser($user, 'admin');

        $item1 = $location->items()->create(['name' => 'Item One', 'sku' => 'SKU-001', 'quantity_on_hand' => 10, 'consumable' => false]);
        $item2 = $location->items()->create(['name' => 'Item Two', 'sku' => 'SKU-002', 'quantity_on_hand' => 5, 'consumable' => false]);
        $item3 = $location->items()->create(['name' => 'Item Three', 'sku' => 'ABC-999', 'quantity_on_hand' => 3, 'consumable' => false]);

        // Create checkouts
        $item1->checkouts()->create(['user_id' => $user->id, 'quantity' => 1, 'checked_out_at' => now()]);
        $item2->checkouts()->create(['user_id' => $user->id, 'quantity' => 1, 'checked_out_at' => now()]);
        $item3->checkouts()->create(['user_id' => $user->id, 'quantity' => 1, 'checked_out_at' => now()]);

        $response = $this->actingAs($user)->get(route('locations.checkouts.index', [
            'location' => $location->id,
            'search' => 'SKU-00',
        ]));

        $response->assertOk();
        $response->assertInertia(fn ($page) => $page
            ->has('checkouts.data', 2)
        );
    }

    public function test_search_checkouts_by_vendor_sku(): void
    {
        $user = User::factory()->create();
        $location = Location::factory()->create();
        $location->addUser($user, 'admin');

        $vendor = Vendor::factory()->create(['location_id' => $location->id]);

        $item1 = $location->items()->create(['name' => 'Item One', 'quantity_on_hand' => 10, 'consumable' => false]);
        $item2 = $location->items()->create(['name' => 'Item Two', 'quantity_on_hand' => 5, 'consumable' => false]);
        $item3 = $location->items()->create(['name' => 'Item Three', 'quantity_on_hand' => 3, 'consumable' => false]);

        // Attach vendor with vendor SKUs
        $item1->vendors()->attach($vendor->id, ['vendor_sku' => 'VSKU-001', 'item_number' => 'VN-001']);
        $item2->vendors()->attach($vendor->id, ['vendor_sku' => 'VSKU-002', 'item_number' => 'VN-002']);
        $item3->vendors()->attach($vendor->id, ['vendor_sku' => 'XYZ-999', 'item_number' => 'VN-999']);

        // Create checkouts
        $item1->checkouts()->create(['user_id' => $user->id, 'quantity' => 1, 'checked_out_at' => now()]);
        $item2->checkouts()->create(['user_id' => $user->id, 'quantity' => 1, 'checked_out_at' => now()]);
        $item3->checkouts()->create(['user_id' => $user->id, 'quantity' => 1, 'checked_out_at' => now()]);

        $response = $this->actingAs($user)->get(route('locations.checkouts.index', [
            'location' => $location->id,
            'search' => 'VSKU-00',
        ]));

        $response->assertOk();
        $response->assertInertia(fn ($page) => $page
            ->has('checkouts.data', 2)
        );
    }

    public function test_search_checkouts_by_vendor_item_number(): void
    {
        $user = User::factory()->create();
        $location = Location::factory()->create();
        $location->addUser($user, 'admin');

        $vendor = Vendor::factory()->create(['location_id' => $location->id]);

        $item1 = $location->items()->create(['name' => 'Item One', 'quantity_on_hand' => 10, 'consumable' => false]);
        $item2 = $location->items()->create(['name' => 'Item Two', 'quantity_on_hand' => 5, 'consumable' => false]);
        $item3 = $location->items()->create(['name' => 'Item Three', 'quantity_on_hand' => 3, 'consumable' => false]);

        // Attach vendor with vendor item numbers
        $item1->vendors()->attach($vendor->id, ['vendor_sku' => 'VSKU-001', 'item_number' => 'VN-001']);
        $item2->vendors()->attach($vendor->id, ['vendor_sku' => 'VSKU-002', 'item_number' => 'VN-002']);
        $item3->vendors()->attach($vendor->id, ['vendor_sku' => 'XYZ-999', 'item_number' => 'ABC-999']);

        // Create checkouts
        $item1->checkouts()->create(['user_id' => $user->id, 'quantity' => 1, 'checked_out_at' => now()]);
        $item2->checkouts()->create(['user_id' => $user->id, 'quantity' => 1, 'checked_out_at' => now()]);
        $item3->checkouts()->create(['user_id' => $user->id, 'quantity' => 1, 'checked_out_at' => now()]);

        $response = $this->actingAs($user)->get(route('locations.checkouts.index', [
            'location' => $location->id,
            'search' => 'VN-00',
        ]));

        $response->assertOk();
        $response->assertInertia(fn ($page) => $page
            ->has('checkouts.data', 2)
        );
    }

    public function test_search_checkouts_by_borrower_name(): void
    {
        $admin = User::factory()->create();
        $borrower1 = User::factory()->create(['name' => 'John Smith']);
        $borrower2 = User::factory()->create(['name' => 'Jane Smith']);
        $borrower3 = User::factory()->create(['name' => 'Bob Johnson']);

        $location = Location::factory()->create();
        $location->addUser($admin, 'admin');
        $location->addUser($borrower1, 'member');
        $location->addUser($borrower2, 'member');
        $location->addUser($borrower3, 'member');

        $item1 = $location->items()->create(['name' => 'Item One', 'quantity_on_hand' => 10, 'consumable' => false]);
        $item2 = $location->items()->create(['name' => 'Item Two', 'quantity_on_hand' => 5, 'consumable' => false]);
        $item3 = $location->items()->create(['name' => 'Item Three', 'quantity_on_hand' => 3, 'consumable' => false]);

        // Create checkouts by different borrowers
        $item1->checkouts()->create(['user_id' => $borrower1->id, 'quantity' => 1, 'checked_out_at' => now()]);
        $item2->checkouts()->create(['user_id' => $borrower2->id, 'quantity' => 1, 'checked_out_at' => now()]);
        $item3->checkouts()->create(['user_id' => $borrower3->id, 'quantity' => 1, 'checked_out_at' => now()]);

        $response = $this->actingAs($admin)->get(route('locations.checkouts.index', [
            'location' => $location->id,
            'search' => 'Smith',
        ]));

        $response->assertOk();
        $response->assertInertia(fn ($page) => $page
            ->has('checkouts.data', 2)
        );
    }

    public function test_search_checkouts_by_borrowing_location_name(): void
    {
        // The search also matches the borrower's name, so a random name with "lab" in it
        // (Faker's "Labadie", say) would add a third result.
        $user = User::factory()->create(['name' => 'Test User']);
        $location = Location::factory()->create(['name' => 'Main Lab']);
        $borrowingLocation1 = Location::factory()->create(['name' => 'Chemistry Lab']);
        $borrowingLocation2 = Location::factory()->create(['name' => 'Physics Lab']);
        $borrowingLocation3 = Location::factory()->create(['name' => 'Biology Department']);

        $location->addUser($user, 'admin');

        $item1 = $location->items()->create(['name' => 'Item One', 'quantity_on_hand' => 10, 'consumable' => false]);
        $item2 = $location->items()->create(['name' => 'Item Two', 'quantity_on_hand' => 5, 'consumable' => false]);
        $item3 = $location->items()->create(['name' => 'Item Three', 'quantity_on_hand' => 3, 'consumable' => false]);

        // Create checkouts with borrowing locations
        $item1->checkouts()->create(['user_id' => $user->id, 'borrowing_location_id' => $borrowingLocation1->id, 'quantity' => 1, 'checked_out_at' => now()]);
        $item2->checkouts()->create(['user_id' => $user->id, 'borrowing_location_id' => $borrowingLocation2->id, 'quantity' => 1, 'checked_out_at' => now()]);
        $item3->checkouts()->create(['user_id' => $user->id, 'borrowing_location_id' => $borrowingLocation3->id, 'quantity' => 1, 'checked_out_at' => now()]);

        $response = $this->actingAs($user)->get(route('locations.checkouts.index', [
            'location' => $location->id,
            'search' => 'Lab',
        ]));

        $response->assertOk();
        $response->assertInertia(fn ($page) => $page
            ->has('checkouts.data', 2)
        );
    }

    public function test_search_checkouts_by_notes(): void
    {
        $user = User::factory()->create();
        $location = Location::factory()->create();
        $location->addUser($user, 'admin');

        $item1 = $location->items()->create(['name' => 'Item One', 'quantity_on_hand' => 10, 'consumable' => false]);
        $item2 = $location->items()->create(['name' => 'Item Two', 'quantity_on_hand' => 5, 'consumable' => false]);
        $item3 = $location->items()->create(['name' => 'Item Three', 'quantity_on_hand' => 3, 'consumable' => false]);

        // Create checkouts with notes
        $item1->checkouts()->create(['user_id' => $user->id, 'quantity' => 1, 'checked_out_at' => now(), 'notes' => 'For experiment A']);
        $item2->checkouts()->create(['user_id' => $user->id, 'quantity' => 1, 'checked_out_at' => now(), 'notes' => 'For experiment B']);
        $item3->checkouts()->create(['user_id' => $user->id, 'quantity' => 1, 'checked_out_at' => now(), 'notes' => 'For testing purposes']);

        $response = $this->actingAs($user)->get(route('locations.checkouts.index', [
            'location' => $location->id,
            'search' => 'experiment',
        ]));

        $response->assertOk();
        $response->assertInertia(fn ($page) => $page
            ->has('checkouts.data', 2)
        );
    }

    public function test_search_checkouts_case_insensitive(): void
    {
        $user = User::factory()->create();
        $location = Location::factory()->create();
        $location->addUser($user, 'admin');

        $item1 = $location->items()->create(['name' => 'Widget Alpha', 'quantity_on_hand' => 10, 'consumable' => false]);
        $item2 = $location->items()->create(['name' => 'WIDGET Beta', 'quantity_on_hand' => 5, 'consumable' => false]);
        $item3 = $location->items()->create(['name' => 'Gadget Gamma', 'quantity_on_hand' => 3, 'consumable' => false]);

        // Create checkouts
        $item1->checkouts()->create(['user_id' => $user->id, 'quantity' => 1, 'checked_out_at' => now()]);
        $item2->checkouts()->create(['user_id' => $user->id, 'quantity' => 1, 'checked_out_at' => now()]);
        $item3->checkouts()->create(['user_id' => $user->id, 'quantity' => 1, 'checked_out_at' => now()]);

        // Search with lowercase should find both "Widget Alpha" and "WIDGET Beta"
        $response = $this->actingAs($user)->get(route('locations.checkouts.index', [
            'location' => $location->id,
            'search' => 'widget',
        ]));

        $response->assertOk();
        $response->assertInertia(fn ($page) => $page
            ->has('checkouts.data', 2)
        );
    }

    public function test_search_checkouts_with_multiple_words(): void
    {
        $user = User::factory()->create(['name' => 'John Smith']);
        $location = Location::factory()->create();
        $location->addUser($user, 'admin');

        $item1 = $location->items()->create(['name' => 'Red Widget', 'quantity_on_hand' => 10, 'consumable' => false]);
        $item2 = $location->items()->create(['name' => 'Blue Widget', 'quantity_on_hand' => 5, 'consumable' => false]);
        $item3 = $location->items()->create(['name' => 'Red Gadget', 'quantity_on_hand' => 3, 'consumable' => false]);

        // Create checkouts
        $item1->checkouts()->create(['user_id' => $user->id, 'quantity' => 1, 'checked_out_at' => now()]);
        $item2->checkouts()->create(['user_id' => $user->id, 'quantity' => 1, 'checked_out_at' => now()]);
        $item3->checkouts()->create(['user_id' => $user->id, 'quantity' => 1, 'checked_out_at' => now()]);

        // Search for "Red Widget" should only find the item with both words
        $response = $this->actingAs($user)->get(route('locations.checkouts.index', [
            'location' => $location->id,
            'search' => 'Red Widget',
        ]));

        $response->assertOk();
        $response->assertInertia(fn ($page) => $page
            ->has('checkouts.data', 1)
        );
    }

    public function test_search_checkouts_with_overdue_filter(): void
    {
        $user = User::factory()->create();
        $location = Location::factory()->create();
        $location->addUser($user, 'admin');

        $item1 = $location->items()->create(['name' => 'Widget Alpha', 'quantity_on_hand' => 10, 'consumable' => false]);
        $item2 = $location->items()->create(['name' => 'Widget Beta', 'quantity_on_hand' => 5, 'consumable' => false]);
        $item3 = $location->items()->create(['name' => 'Gadget Gamma', 'quantity_on_hand' => 3, 'consumable' => false]);

        // Create checkouts - some overdue, some not
        $item1->checkouts()->create(['user_id' => $user->id, 'quantity' => 1, 'checked_out_at' => now()->subDays(10), 'expected_return_at' => now()->subDays(5)]);
        $item2->checkouts()->create(['user_id' => $user->id, 'quantity' => 1, 'checked_out_at' => now()->subDays(2), 'expected_return_at' => now()->addDays(5)]);
        $item3->checkouts()->create(['user_id' => $user->id, 'quantity' => 1, 'checked_out_at' => now()->subDays(1)]);

        // Search for "Widget" with overdue filter should only find overdue Widget Alpha
        $response = $this->actingAs($user)->get(route('locations.checkouts.index', [
            'location' => $location->id,
            'search' => 'Widget',
            'overdue_only' => 1,
        ]));

        $response->assertOk();
        $response->assertInertia(fn ($page) => $page
            ->has('checkouts.data', 1)
        );
    }

    public function test_search_checkouts_returns_empty_for_no_matches(): void
    {
        $user = User::factory()->create();
        $location = Location::factory()->create();
        $location->addUser($user, 'admin');

        $item1 = $location->items()->create(['name' => 'Widget Alpha', 'quantity_on_hand' => 10, 'consumable' => false]);
        $item2 = $location->items()->create(['name' => 'Widget Beta', 'quantity_on_hand' => 5, 'consumable' => false]);

        // Create checkouts
        $item1->checkouts()->create(['user_id' => $user->id, 'quantity' => 1, 'checked_out_at' => now()]);
        $item2->checkouts()->create(['user_id' => $user->id, 'quantity' => 1, 'checked_out_at' => now()]);

        // Search for something that doesn't exist
        $response = $this->actingAs($user)->get(route('locations.checkouts.index', [
            'location' => $location->id,
            'search' => 'NonExistentItem',
        ]));

        $response->assertOk();
        $response->assertInertia(fn ($page) => $page
            ->has('checkouts.data', 0)
        );
    }

    public function test_search_checkouts_filters_parameter_in_response(): void
    {
        $user = User::factory()->create();
        $location = Location::factory()->create();
        $location->addUser($user, 'admin');

        $item = $location->items()->create(['name' => 'Widget Alpha', 'quantity_on_hand' => 10, 'consumable' => false]);
        $item->checkouts()->create(['user_id' => $user->id, 'quantity' => 1, 'checked_out_at' => now()]);

        $response = $this->actingAs($user)->get(route('locations.checkouts.index', [
            'location' => $location->id,
            'search' => 'Widget',
        ]));

        $response->assertOk();
        $response->assertInertia(fn ($page) => $page
            ->component('Locations/Checkouts/Index')
            ->where('filters.search', 'Widget')
        );
    }
}
