<?php

namespace Tests\Feature;

use App\Models\Item;
use App\Models\ItemHistory;
use App\Models\Location;
use App\Models\StorageLocation;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class PerformanceTest extends TestCase
{
    use RefreshDatabase;

    public function test_large_hierarchical_storage_location_tree_performance(): void
    {
        $location = Location::factory()->create();

        $startTime = microtime(true);

        // Create a tree with 5 levels and multiple branches
        $root = $location->storageLocations()->create(['name' => 'Root']);

        // Level 1: 5 children
        $level1Nodes = [];
        for ($i = 1; $i <= 5; $i++) {
            $level1Nodes[] = $location->storageLocations()->create([
                'name' => "L1-{$i}",
                'parent_id' => $root->id,
            ]);
        }

        // Level 2: 3 children per level 1 node (15 total)
        $level2Nodes = [];
        foreach ($level1Nodes as $parent) {
            for ($i = 1; $i <= 3; $i++) {
                $level2Nodes[] = $location->storageLocations()->create([
                    'name' => "L2-{$parent->name}-{$i}",
                    'parent_id' => $parent->id,
                ]);
            }
        }

        // Level 3: 2 children per level 2 node (30 total)
        $level3Nodes = [];
        foreach ($level2Nodes as $parent) {
            for ($i = 1; $i <= 2; $i++) {
                $level3Nodes[] = $location->storageLocations()->create([
                    'name' => "L3-{$parent->name}-{$i}",
                    'parent_id' => $parent->id,
                ]);
            }
        }

        $endTime = microtime(true);
        $executionTime = $endTime - $startTime;

        // Total: 1 + 5 + 15 + 30 = 51 nodes
        $totalNodes = StorageLocation::where('location_id', $location->id)->count();
        $this->assertEquals(51, $totalNodes);

        // Verify depth calculations are correct
        $this->assertEquals(0, $root->depth);
        $this->assertEquals(1, $level1Nodes[0]->depth);
        $this->assertEquals(2, $level2Nodes[0]->depth);
        $this->assertEquals(3, $level3Nodes[0]->depth);

        // Verify path building works for deep nodes
        $deepNode = $level3Nodes[0];
        $deepNode->refresh();
        $pathParts = explode(' > ', $deepNode->path);
        $this->assertCount(4, $pathParts); // Root > L1 > L2 > L3

        // Performance assertion: should complete in reasonable time (< 5 seconds)
        $this->assertLessThan(5, $executionTime, "Tree creation took {$executionTime} seconds");
    }

    public function test_bulk_item_operations_with_history_logging(): void
    {
        $user = User::factory()->create();
        $location = Location::factory()->create();
        $location->addUser($user, 'admin');

        $startTime = microtime(true);

        // Create 100 items
        $items = [];
        for ($i = 1; $i <= 100; $i++) {
            $item = $location->items()->create([
                'name' => "Bulk Item {$i}",
                'quantity_on_hand' => 10,
                'sku' => "BULK-{$i}",
            ]);
            
            // Log creation
            ItemHistory::log($item, 'created', $user);
            
            $items[] = $item;
        }

        // Perform bulk adjustments
        foreach ($items as $item) {
            ItemHistory::log($item, 'adjustment', $user, 5, 'Bulk restock');
        }

        $endTime = microtime(true);
        $executionTime = $endTime - $startTime;

        // Verify all items were created
        $this->assertEquals(100, Item::where('location_id', $location->id)->count());

        // Verify all history entries were logged (100 created + 100 adjustments = 200)
        $historyCount = ItemHistory::whereIn('item_id', collect($items)->pluck('id'))->count();
        $this->assertEquals(200, $historyCount);

        // Performance assertion: should complete in reasonable time (< 10 seconds)
        $this->assertLessThan(10, $executionTime, "Bulk operations took {$executionTime} seconds");
    }

    public function test_bulk_checkout_operations_performance(): void
    {
        $user = User::factory()->create();
        $location = Location::factory()->create();
        $location->addUser($user, 'admin');

        // Create 50 items
        $items = [];
        for ($i = 1; $i <= 50; $i++) {
            $items[] = $location->items()->create([
                'name' => "Checkout Item {$i}",
                'quantity_on_hand' => 100,
            ]);
        }

        $startTime = microtime(true);

        // Perform 50 checkouts
        foreach ($items as $item) {
            $this->actingAs($user)->post(route('locations.items.checkout', [$location, $item]), [
                'quantity' => 5,
                'expected_return_at' => now()->addDays(7)->toDateTimeString(),
            ]);
        }

        $endTime = microtime(true);
        $executionTime = $endTime - $startTime;

        // Verify all checkouts were created
        $checkoutCount = \App\Models\ItemCheckout::whereIn('item_id', collect($items)->pluck('id'))
            ->where('returned_at', null)
            ->count();
        $this->assertEquals(50, $checkoutCount);

        // Performance assertion
        $this->assertLessThan(15, $executionTime, "Bulk checkouts took {$executionTime} seconds");
    }

    public function test_query_performance_for_items_with_many_history_entries(): void
    {
        $user = User::factory()->create();
        $location = Location::factory()->create();
        $location->addUser($user, 'admin');

        $item = $location->items()->create([
            'name' => 'High Activity Item',
            'quantity_on_hand' => 1000,
        ]);

        // Create 500 history entries
        for ($i = 1; $i <= 500; $i++) {
            ItemHistory::log($item, 'adjustment', $user, 1, "Entry {$i}");
        }

        $startTime = microtime(true);

        // Query the history
        $history = ItemHistory::where('item_id', $item->id)
            ->orderBy('created_at', 'desc')
            ->limit(50)
            ->get();

        $endTime = microtime(true);
        $executionTime = $endTime - $startTime;

        $this->assertCount(50, $history);

        // Performance assertion: query should be fast (< 1 second)
        $this->assertLessThan(1, $executionTime, "History query took {$executionTime} seconds");
    }

    public function test_storage_location_path_building_performance_for_deep_nesting(): void
    {
        $location = Location::factory()->create();

        // Create a very deep hierarchy (10 levels)
        $parent = null;
        $nodes = [];
        for ($i = 0; $i < 10; $i++) {
            $node = $location->storageLocations()->create([
                'name' => "Level {$i}",
                'parent_id' => $parent?->id,
            ]);
            $nodes[] = $node;
            $parent = $node;
        }

        $startTime = microtime(true);

        // Build path for the deepest node
        $deepestNode = $nodes[9];
        $deepestNode->refresh();
        $path = $deepestNode->buildPath();

        $endTime = microtime(true);
        $executionTime = $endTime - $startTime;

        // Verify path is correct
        $pathParts = explode(' > ', $path);
        $this->assertCount(10, $pathParts);
        $this->assertEquals('Level 0', $pathParts[0]);
        $this->assertEquals('Level 9', $pathParts[9]);

        // Performance assertion
        $this->assertLessThan(0.5, $executionTime, "Path building took {$executionTime} seconds");
    }
}

