<?php

namespace Tests\Feature;

use App\Models\Item;
use App\Models\ItemHistory;
use App\Models\Location;
use App\Models\Transfer;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class LocationTransactionHistoryTest extends TestCase
{
    use RefreshDatabase;

    // ========== AUTHORIZATION TESTS ==========

    public function test_member_cannot_view_transaction_history(): void
    {
        $user = User::factory()->create();
        $location = Location::factory()->create();
        $location->addUser($user, 'member');

        $response = $this->actingAs($user)->get(route('locations.show', $location));

        $response->assertOk();
        $response->assertInertia(fn ($page) => $page
            ->component('Locations/Show')
            ->where('can.viewTransactionHistory', false)
            ->where('transactionHistory', null)
            ->where('transactionFilters', null)
        );
    }

    public function test_inventory_manager_can_view_transaction_history(): void
    {
        $user = User::factory()->create();
        $location = Location::factory()->create();
        $location->addUser($user, 'inventory_manager');

        $response = $this->actingAs($user)->get(route('locations.show', $location));

        $response->assertOk();
        $response->assertInertia(fn ($page) => $page
            ->component('Locations/Show')
            ->where('can.viewTransactionHistory', true)
            ->has('transactionHistory')
            ->has('transactionFilters')
        );
    }

    public function test_admin_can_view_transaction_history(): void
    {
        $user = User::factory()->create();
        $location = Location::factory()->create();
        $location->addUser($user, 'admin');

        $response = $this->actingAs($user)->get(route('locations.show', $location));

        $response->assertOk();
        $response->assertInertia(fn ($page) => $page
            ->component('Locations/Show')
            ->where('can.viewTransactionHistory', true)
            ->has('transactionHistory')
        );
    }

    public function test_global_admin_can_view_transaction_history(): void
    {
        $globalAdmin = User::factory()->create(['is_admin' => true]);
        $regularUser = User::factory()->create();
        $location = Location::factory()->create();
        $location->addUser($regularUser, 'member');

        $response = $this->actingAs($globalAdmin)->get(route('locations.show', $location));

        $response->assertOk();
        $response->assertInertia(fn ($page) => $page
            ->component('Locations/Show')
            ->where('can.viewTransactionHistory', true)
            ->has('transactionHistory')
        );
    }

    // ========== DATA AGGREGATION TESTS ==========

    public function test_transaction_history_includes_stock_adjustments(): void
    {
        $user = User::factory()->create();
        $location = Location::factory()->create();
        $location->addUser($user, 'inventory_manager');

        $item = Item::factory()->create(['location_id' => $location->id]);
        
        ItemHistory::create([
            'item_id' => $item->id,
            'location_id' => $location->id,
            'event_type' => 'stock_adjustment',
            'user_id' => $user->id,
            'quantity_change' => 10,
            'notes' => 'Added stock',
        ]);

        $response = $this->actingAs($user)->get(route('locations.show', $location));

        $response->assertOk();
        $response->assertInertia(fn ($page) => $page
            ->has('transactionHistory.data', 1)
            ->where('transactionHistory.data.0.transaction_type', 'stock_adjustment')
            ->where('transactionHistory.data.0.quantity_change', 10)
        );
    }

    public function test_transaction_history_includes_checkouts(): void
    {
        $user = User::factory()->create();
        $location = Location::factory()->create();
        $location->addUser($user, 'inventory_manager');

        $item = Item::factory()->create(['location_id' => $location->id]);
        
        ItemHistory::create([
            'item_id' => $item->id,
            'location_id' => $location->id,
            'event_type' => 'checkout',
            'user_id' => $user->id,
            'quantity_change' => -5,
            'notes' => 'Checked out for project',
        ]);

        $response = $this->actingAs($user)->get(route('locations.show', $location));

        $response->assertOk();
        $response->assertInertia(fn ($page) => $page
            ->has('transactionHistory.data', 1)
            ->where('transactionHistory.data.0.transaction_type', 'checkout')
            ->where('transactionHistory.data.0.quantity_change', -5)
        );
    }

    public function test_transaction_history_includes_transfers_out(): void
    {
        $user = User::factory()->create();
        $sourceLocation = Location::factory()->create();
        $destLocation = Location::factory()->create();
        $sourceLocation->addUser($user, 'inventory_manager');

        $sourceItem = Item::factory()->create(['location_id' => $sourceLocation->id]);
        $destItem = Item::factory()->create(['location_id' => $destLocation->id]);

        $transfer = Transfer::create([
            'source_location_id' => $sourceLocation->id,
            'destination_location_id' => $destLocation->id,
            'requested_by_user_id' => $user->id,
            'quantity_requested' => 3,
            'status' => 'completed',
            'notes' => 'Transfer to lab B',
        ]);

        $transfer->transferItems()->create([
            'source_item_id' => $sourceItem->id,
            'destination_item_id' => $destItem->id,
            'quantity' => 3,
        ]);

        $response = $this->actingAs($user)->get(route('locations.show', $sourceLocation));

        $response->assertOk();
        $response->assertInertia(fn ($page) => $page
            ->has('transactionHistory.data', 1)
            ->where('transactionHistory.data.0.transaction_type', 'transfer_out')
            ->where('transactionHistory.data.0.source_type', 'transfer')
        );
    }

    public function test_transaction_history_includes_transfers_in(): void
    {
        $user = User::factory()->create();
        $sourceLocation = Location::factory()->create();
        $destLocation = Location::factory()->create();
        $destLocation->addUser($user, 'inventory_manager');

        $sourceItem = Item::factory()->create(['location_id' => $sourceLocation->id]);
        $destItem = Item::factory()->create(['location_id' => $destLocation->id]);

        $transfer = Transfer::create([
            'source_location_id' => $sourceLocation->id,
            'destination_location_id' => $destLocation->id,
            'requested_by_user_id' => $user->id,
            'quantity_requested' => 5,
            'status' => 'completed',
            'notes' => 'Transfer from lab A',
        ]);

        $transfer->transferItems()->create([
            'source_item_id' => $sourceItem->id,
            'destination_item_id' => $destItem->id,
            'quantity' => 5,
        ]);

        $response = $this->actingAs($user)->get(route('locations.show', $destLocation));

        $response->assertOk();
        $response->assertInertia(fn ($page) => $page
            ->has('transactionHistory.data', 1)
            ->where('transactionHistory.data.0.transaction_type', 'transfer_in')
            ->where('transactionHistory.data.0.source_type', 'transfer')
        );
    }

    // ========== FILTERING TESTS ==========

    public function test_can_filter_by_date_range(): void
    {
        $user = User::factory()->create();
        $location = Location::factory()->create();
        $location->addUser($user, 'inventory_manager');

        $item = Item::factory()->create(['location_id' => $location->id]);

        // Create old transaction (outside filter range)
        $old = new ItemHistory([
            'item_id' => $item->id,
            'location_id' => $location->id,
            'event_type' => 'stock_adjustment',
            'user_id' => $user->id,
            'quantity_change' => 5,
        ]);
        $old->created_at = now()->subDays(10)->startOfDay();
        $old->save();

        // Create recent transaction (inside filter range)
        $recent = new ItemHistory([
            'item_id' => $item->id,
            'location_id' => $location->id,
            'event_type' => 'stock_adjustment',
            'user_id' => $user->id,
            'quantity_change' => 10,
        ]);
        $recent->created_at = now()->subDay()->startOfDay();
        $recent->save();

        // Filter to only show transactions from the last 3 days
        $response = $this->actingAs($user)->get(route('locations.show', [
            'location' => $location->id,
            'date_from' => now()->subDays(3)->format('Y-m-d'),
            'date_to' => now()->subDay()->format('Y-m-d'),
        ]));

        $response->assertOk();
        $response->assertInertia(fn ($page) => $page
            ->has('transactionHistory.data', 1)
            ->where('transactionHistory.data.0.quantity_change', 10)
        );
    }

    public function test_can_filter_by_transaction_type(): void
    {
        $user = User::factory()->create();
        $location = Location::factory()->create();
        $location->addUser($user, 'inventory_manager');

        $item = Item::factory()->create(['location_id' => $location->id]);

        ItemHistory::create([
            'item_id' => $item->id,
            'location_id' => $location->id,
            'event_type' => 'stock_adjustment',
            'user_id' => $user->id,
            'quantity_change' => 5,
        ]);

        ItemHistory::create([
            'item_id' => $item->id,
            'location_id' => $location->id,
            'event_type' => 'checkout',
            'user_id' => $user->id,
            'quantity_change' => -3,
        ]);

        $response = $this->actingAs($user)->get(route('locations.show', [
            'location' => $location->id,
            'transaction_type' => 'stock_adjustments',
        ]));

        $response->assertOk();
        $response->assertInertia(fn ($page) => $page
            ->has('transactionHistory.data', 1)
            ->where('transactionHistory.data.0.transaction_type', 'stock_adjustment')
        );
    }

    public function test_can_filter_by_item_search(): void
    {
        $user = User::factory()->create();
        $location = Location::factory()->create();
        $location->addUser($user, 'inventory_manager');

        $item1 = Item::factory()->create([
            'location_id' => $location->id,
            'name' => 'Arduino Uno',
        ]);
        $item2 = Item::factory()->create([
            'location_id' => $location->id,
            'name' => 'Raspberry Pi',
        ]);

        ItemHistory::create([
            'item_id' => $item1->id,
            'location_id' => $location->id,
            'event_type' => 'stock_adjustment',
            'user_id' => $user->id,
            'quantity_change' => 5,
        ]);

        ItemHistory::create([
            'item_id' => $item2->id,
            'location_id' => $location->id,
            'event_type' => 'stock_adjustment',
            'user_id' => $user->id,
            'quantity_change' => 3,
        ]);

        $response = $this->actingAs($user)->get(route('locations.show', [
            'location' => $location->id,
            'item_search' => 'Arduino',
        ]));

        $response->assertOk();
        $response->assertInertia(fn ($page) => $page
            ->has('transactionHistory.data', 1)
            ->where('transactionHistory.data.0.item.name', 'Arduino Uno')
        );
    }

    // ========== PAGINATION TESTS ==========

    public function test_transaction_history_is_paginated(): void
    {
        $user = User::factory()->create();
        $location = Location::factory()->create();
        $location->addUser($user, 'inventory_manager');

        $item = Item::factory()->create(['location_id' => $location->id]);

        // Create 25 transactions
        for ($i = 0; $i < 25; $i++) {
            ItemHistory::create([
                'item_id' => $item->id,
                'location_id' => $location->id,
                'event_type' => 'stock_adjustment',
                'user_id' => $user->id,
                'quantity_change' => 1,
            ]);
        }

        $response = $this->actingAs($user)->get(route('locations.show', $location));

        $response->assertOk();
        $response->assertInertia(fn ($page) => $page
            ->has('transactionHistory.data', 20) // First page
            ->where('transactionHistory.current_page', 1)
            ->where('transactionHistory.last_page', 2)
            ->where('transactionHistory.total', 25)
        );

        // Test second page
        $response = $this->actingAs($user)->get(route('locations.show', [
            'location' => $location->id,
            'page' => 2,
        ]));

        $response->assertOk();
        $response->assertInertia(fn ($page) => $page
            ->has('transactionHistory.data', 5) // Remaining items
            ->where('transactionHistory.current_page', 2)
        );
    }

    public function test_filters_persist_across_pagination(): void
    {
        $user = User::factory()->create();
        $location = Location::factory()->create();
        $location->addUser($user, 'inventory_manager');

        $item = Item::factory()->create(['location_id' => $location->id]);

        // Create 25 stock adjustments
        for ($i = 0; $i < 25; $i++) {
            ItemHistory::create([
                'item_id' => $item->id,
                'location_id' => $location->id,
                'event_type' => 'stock_adjustment',
                'user_id' => $user->id,
                'quantity_change' => 1,
            ]);
        }

        $response = $this->actingAs($user)->get(route('locations.show', [
            'location' => $location->id,
            'transaction_type' => 'stock_adjustments',
            'page' => 2,
        ]));

        $response->assertOk();
        $response->assertInertia(fn ($page) => $page
            ->has('transactionHistory.data', 5)
            ->where('transactionFilters.transaction_type', 'stock_adjustments')
        );
    }

    // ========== DATA INTEGRITY TESTS ==========

    public function test_transaction_history_includes_related_data(): void
    {
        $user = User::factory()->create();
        $location = Location::factory()->create();
        $location->addUser($user, 'inventory_manager');

        $item = Item::factory()->create([
            'location_id' => $location->id,
            'name' => 'Test Item',
        ]);

        ItemHistory::create([
            'item_id' => $item->id,
            'location_id' => $location->id,
            'event_type' => 'stock_adjustment',
            'user_id' => $user->id,
            'quantity_change' => 10,
            'notes' => 'Test notes',
        ]);

        $response = $this->actingAs($user)->get(route('locations.show', $location));

        $response->assertOk();
        $response->assertInertia(fn ($page) => $page
            ->has('transactionHistory.data', 1)
            ->has('transactionHistory.data.0.item')
            ->where('transactionHistory.data.0.item.name', 'Test Item')
            ->has('transactionHistory.data.0.user')
            ->where('transactionHistory.data.0.user.name', $user->name)
            ->where('transactionHistory.data.0.details', 'Test notes')
        );
    }

    public function test_transaction_history_ordered_by_date_descending(): void
    {
        $user = User::factory()->create();
        $location = Location::factory()->create();
        $location->addUser($user, 'inventory_manager');

        $item = Item::factory()->create(['location_id' => $location->id]);

        // Create old transaction first
        $oldTimestamp = now()->subDays(5)->startOfDay();
        $old = new ItemHistory([
            'item_id' => $item->id,
            'location_id' => $location->id,
            'event_type' => 'stock_adjustment',
            'user_id' => $user->id,
            'quantity_change' => 5,
        ]);
        $old->created_at = $oldTimestamp;
        $old->save();

        // Create recent transaction second
        $recentTimestamp = now()->subDay()->startOfDay();
        $recent = new ItemHistory([
            'item_id' => $item->id,
            'location_id' => $location->id,
            'event_type' => 'stock_adjustment',
            'user_id' => $user->id,
            'quantity_change' => 10,
        ]);
        $recent->created_at = $recentTimestamp;
        $recent->save();

        $response = $this->actingAs($user)->get(route('locations.show', $location));

        $response->assertOk();
        $response->assertInertia(fn ($page) => $page
            ->has('transactionHistory.data', 2)
            ->where('transactionHistory.data.0.quantity_change', 10) // Most recent first
            ->where('transactionHistory.data.1.quantity_change', 5)
        );
    }
}

