<?php

namespace Tests\Feature;

use App\Models\Item;
use App\Models\ItemCheckout;
use App\Models\Location;
use App\Models\StorageLocation;
use App\Models\Transfer;
use App\Models\TransferItem;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class DashboardTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
    }

    public function test_unauthenticated_user_is_redirected_to_login(): void
    {
        $response = $this->get('/dashboard');

        $response->assertRedirect('/login');
    }

    public function test_regular_user_sees_only_own_locations_data(): void
    {
        $user = User::factory()->create();
        $otherUser = User::factory()->create();

        $userLocation = Location::factory()->create(['name' => 'User Location']);
        $userLocation->addUser($user, 'admin');

        $otherLocation = Location::factory()->create(['name' => 'Other Location']);
        $otherLocation->addUser($otherUser, 'admin');

        // Create items in both locations
        $userLocation->items()->create([
            'name' => 'User Item',
            'quantity_on_hand' => 10,
            'restock_threshold' => 5,
        ]);
        $otherLocation->items()->create([
            'name' => 'Other Item',
            'quantity_on_hand' => 20,
            'restock_threshold' => 5,
        ]);

        $response = $this->actingAs($user)->get('/dashboard');

        $response->assertOk();
        $response->assertInertia(fn ($page) => $page
            ->component('Dashboard')
            ->where('stats.total_locations', 1)
            ->where('stats.total_items', 1)
            ->where('isGlobalAdmin', false)
            ->has('dashboardLocations', 1)
        );
    }

    public function test_admin_sees_all_locations_data(): void
    {
        $admin = User::factory()->create(['is_admin' => true]);
        $otherUser = User::factory()->create();

        $location1 = Location::factory()->create(['name' => 'Location A']);
        $location1->addUser($admin, 'admin');

        $location2 = Location::factory()->create(['name' => 'Location B']);
        $location2->addUser($otherUser, 'admin');

        // Create items in both locations
        $location1->items()->create([
            'name' => 'Item A',
            'quantity_on_hand' => 10,
            'restock_threshold' => 5,
        ]);
        $location2->items()->create([
            'name' => 'Item B',
            'quantity_on_hand' => 20,
            'restock_threshold' => 5,
        ]);

        $response = $this->actingAs($admin)->get('/dashboard');

        $response->assertOk();
        $response->assertInertia(fn ($page) => $page
            ->component('Dashboard')
            ->where('stats.total_locations', 2)
            ->where('stats.total_items', 2)
            ->where('isGlobalAdmin', true)
        );
    }

    public function test_low_stock_count_is_accurate(): void
    {
        $user = User::factory()->create();
        $location = Location::factory()->create();
        $location->addUser($user, 'admin');

        // Low stock: quantity_on_hand <= restock_threshold
        $location->items()->create([
            'name' => 'Low Stock Item',
            'quantity_on_hand' => 3,
            'restock_threshold' => 5,
        ]);
        // Exactly at threshold - also low stock
        $location->items()->create([
            'name' => 'At Threshold Item',
            'quantity_on_hand' => 5,
            'restock_threshold' => 5,
        ]);
        // Not low stock
        $location->items()->create([
            'name' => 'Well Stocked Item',
            'quantity_on_hand' => 20,
            'restock_threshold' => 5,
        ]);

        $response = $this->actingAs($user)->get('/dashboard');

        $response->assertOk();
        $response->assertInertia(fn ($page) => $page
            ->component('Dashboard')
            ->where('stats.low_stock_items', 2)
            ->has('lowStockItems', 2)
        );
    }

    public function test_an_item_low_at_one_storage_location_is_low_stock(): void
    {
        $user = User::factory()->create();
        $location = Location::factory()->create();
        $location->addUser($user, 'admin');
        $organizer = StorageLocation::create(['location_id' => $location->id, 'name' => 'Organizer', 'type' => 'shelf']);
        $drawer = StorageLocation::create(['location_id' => $location->id, 'name' => 'Drawer', 'type' => 'shelf']);
        $item = $location->items()->create(['name' => 'Rivet', 'quantity_on_hand' => 608, 'restock_threshold' => 0, 'quantity_split_by_location' => true]);
        $item->storageLocations()->attach([
            $organizer->id => ['quantity' => 8, 'restock_threshold' => 10],
            $drawer->id => ['quantity' => 600, 'restock_threshold' => 0],
        ]);

        $this->actingAs($user)->get('/dashboard')->assertInertia(fn ($page) => $page
            ->where('stats.low_stock_items', 1)
            ->has('lowStockItems', 1)
            ->where('lowStockItems.0.reorder_point', null)
            ->has('lowStockItems.0.low_storage_locations', 1)
            ->where('lowStockItems.0.low_storage_locations.0.path', 'Organizer')
            ->where('lowStockItems.0.low_storage_locations.0.quantity', 8)
            ->where('lowStockItems.0.low_storage_locations.0.restock_threshold', 10)
        );
        $this->actingAs($user)->get(route('locations.items.index', $location))->assertInertia(fn ($page) => $page
            ->where('items.data.0.is_low_stock', true)
        );

        $item->storageLocations()->updateExistingPivot($organizer->id, ['quantity' => 11]);
        $this->actingAs($user)->get('/dashboard')->assertInertia(fn ($page) => $page->where('stats.low_stock_items', 0));
        $this->actingAs($user)->get(route('locations.items.index', $location))->assertInertia(fn ($page) => $page
            ->where('items.data.0.is_low_stock', false)
        );
    }

    public function test_active_checkout_count_is_accurate(): void
    {
        $user = User::factory()->create();
        $location = Location::factory()->create();
        $location->addUser($user, 'admin');

        $item = $location->items()->create([
            'name' => 'Checkout Item',
            'quantity_on_hand' => 10,
            'restock_threshold' => 5,
        ]);

        // Active checkout (not returned)
        $item->checkouts()->create([
            'user_id' => $user->id,
            'quantity' => 2,
            'checked_out_at' => now(),
            'returned_at' => null,
        ]);

        // Another active checkout
        $item->checkouts()->create([
            'user_id' => $user->id,
            'quantity' => 1,
            'checked_out_at' => now(),
            'returned_at' => null,
        ]);

        // Returned checkout (should not count)
        $item->checkouts()->create([
            'user_id' => $user->id,
            'quantity' => 3,
            'checked_out_at' => now()->subDay(),
            'returned_at' => now(),
        ]);

        $response = $this->actingAs($user)->get('/dashboard');

        $response->assertOk();
        $response->assertInertia(fn ($page) => $page
            ->component('Dashboard')
            ->where('stats.active_checkouts', 2)
        );
    }

    public function test_pending_transfer_count_is_accurate(): void
    {
        $user = User::factory()->create();
        $location1 = Location::factory()->create();
        $location2 = Location::factory()->create();
        $location1->addUser($user, 'admin');
        $location2->addUser($user, 'admin');

        $item = $location1->items()->create([
            'name' => 'Transfer Item',
            'quantity_on_hand' => 10,
            'restock_threshold' => 5,
        ]);

        // Pending transfer (outbound)
        $pendingTransfer = Transfer::create([
            'source_location_id' => $location1->id,
            'destination_location_id' => $location2->id,
            'requested_by_user_id' => $user->id,
            'status' => 'pending',
            'quantity_requested' => 5,
        ]);
        TransferItem::create([
            'transfer_id' => $pendingTransfer->id,
            'source_item_id' => $item->id,
            'quantity' => 5,
            'source_item_name' => 'Transfer Item',
            'destination_item_name' => 'Transfer Item',
            'transfer_type' => 'permanent',
        ]);

        // Completed transfer (should not count)
        Transfer::create([
            'source_location_id' => $location1->id,
            'destination_location_id' => $location2->id,
            'requested_by_user_id' => $user->id,
            'status' => 'completed',
            'quantity_requested' => 3,
        ]);

        $response = $this->actingAs($user)->get('/dashboard');

        $response->assertOk();
        $response->assertInertia(fn ($page) => $page
            ->component('Dashboard')
            ->where('stats.pending_transfers', 1)
            ->has('pendingTransfers', 1)
        );
    }

    public function test_overdue_checkouts_shown_for_managers(): void
    {
        $manager = User::factory()->create();
        $otherUser = User::factory()->create();
        $location = Location::factory()->create();
        $location->addUser($manager, 'inventory_manager');
        $location->addUser($otherUser, 'member');

        $item = $location->items()->create([
            'name' => 'Overdue Item',
            'quantity_on_hand' => 10,
            'restock_threshold' => 5,
        ]);

        // Manager's own overdue checkout
        $item->checkouts()->create([
            'user_id' => $manager->id,
            'quantity' => 1,
            'checked_out_at' => now()->subDays(10),
            'expected_return_at' => now()->subDays(3),
            'returned_at' => null,
        ]);

        // Other user's overdue checkout (should appear in locationOverdueCheckouts)
        $item->checkouts()->create([
            'user_id' => $otherUser->id,
            'quantity' => 2,
            'checked_out_at' => now()->subDays(10),
            'expected_return_at' => now()->subDays(2),
            'returned_at' => null,
        ]);

        // Non-overdue active checkout (should not appear)
        $item->checkouts()->create([
            'user_id' => $otherUser->id,
            'quantity' => 1,
            'checked_out_at' => now(),
            'expected_return_at' => now()->addDays(5),
            'returned_at' => null,
        ]);

        $response = $this->actingAs($manager)->get('/dashboard');

        $response->assertOk();
        $response->assertInertia(fn ($page) => $page
            ->component('Dashboard')
            ->where('isManager', true)
            ->has('myOverdueCheckouts', 1)
            ->has('locationOverdueCheckouts', 1)
        );
    }

    public function test_overdue_checkouts_not_shown_for_regular_members(): void
    {
        $member = User::factory()->create();
        $location = Location::factory()->create();
        $location->addUser($member, 'member');

        $item = $location->items()->create([
            'name' => 'Item',
            'quantity_on_hand' => 10,
            'restock_threshold' => 5,
        ]);

        // Overdue checkout
        $item->checkouts()->create([
            'user_id' => $member->id,
            'quantity' => 1,
            'checked_out_at' => now()->subDays(10),
            'expected_return_at' => now()->subDays(3),
            'returned_at' => null,
        ]);

        $response = $this->actingAs($member)->get('/dashboard');

        $response->assertOk();
        $response->assertInertia(fn ($page) => $page
            ->component('Dashboard')
            ->where('isManager', false)
            ->where('myOverdueCheckouts', [])
            ->where('locationOverdueCheckouts', [])
        );
    }

    public function test_user_with_no_locations_sees_empty_dashboard(): void
    {
        $user = User::factory()->create();

        $response = $this->actingAs($user)->get('/dashboard');

        $response->assertOk();
        $response->assertInertia(fn ($page) => $page
            ->component('Dashboard')
            ->where('stats.total_locations', 0)
            ->where('stats.total_items', 0)
            ->where('stats.low_stock_items', 0)
            ->where('stats.active_checkouts', 0)
            ->where('stats.pending_transfers', 0)
            ->has('dashboardLocations', 0)
            ->has('recentCheckouts', 0)
            ->has('pendingTransfers', 0)
            ->has('lowStockItems', 0)
        );
    }

    public function test_location_admin_does_not_see_other_locations_items(): void
    {
        $user = User::factory()->create(['is_admin' => false]);
        $otherUser = User::factory()->create();

        $userLocation = Location::factory()->create();
        $userLocation->addUser($user, 'admin');

        $otherLocation = Location::factory()->create();
        $otherLocation->addUser($otherUser, 'admin');

        // Create items in other location
        $otherLocation->items()->create([
            'name' => 'Hidden Item',
            'quantity_on_hand' => 2,
            'restock_threshold' => 10,
        ]);

        $response = $this->actingAs($user)->get('/dashboard');

        $response->assertOk();
        $response->assertInertia(fn ($page) => $page
            ->component('Dashboard')
            ->where('stats.total_items', 0)
            ->where('stats.low_stock_items', 0)
            ->has('lowStockItems', 0)
        );
    }

    public function test_recent_checkouts_include_overdue_flag(): void
    {
        $user = User::factory()->create();
        $location = Location::factory()->create();
        $location->addUser($user, 'admin');

        $item = $location->items()->create([
            'name' => 'Test Item',
            'quantity_on_hand' => 10,
            'restock_threshold' => 5,
        ]);

        // Overdue checkout
        $item->checkouts()->create([
            'user_id' => $user->id,
            'quantity' => 1,
            'checked_out_at' => now()->subDays(10),
            'expected_return_at' => now()->subDays(3),
            'returned_at' => null,
        ]);

        $response = $this->actingAs($user)->get('/dashboard');

        $response->assertOk();
        $response->assertInertia(fn ($page) => $page
            ->component('Dashboard')
            ->has('recentCheckouts', 1, fn ($checkout) => $checkout
                ->where('is_overdue', true)
                ->etc()
            )
        );
    }

    public function test_global_admin_sees_locations_they_are_not_member_of(): void
    {
        $admin = User::factory()->create(['is_admin' => true]);
        $otherUser = User::factory()->create();

        // Location the admin is NOT a member of
        $otherLocation = Location::factory()->create(['name' => 'Other Location']);
        $otherLocation->addUser($otherUser, 'admin');

        $otherLocation->items()->create([
            'name' => 'Other Item',
            'quantity_on_hand' => 5,
            'restock_threshold' => 10,
        ]);

        $response = $this->actingAs($admin)->get('/dashboard');

        $response->assertOk();
        $response->assertInertia(fn ($page) => $page
            ->component('Dashboard')
            ->where('isGlobalAdmin', true)
            ->where('stats.total_locations', 1)
            ->where('stats.total_items', 1)
            ->where('stats.low_stock_items', 1)
        );
    }
}
