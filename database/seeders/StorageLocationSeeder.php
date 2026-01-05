<?php

namespace Database\Seeders;

use App\Models\Location;
use App\Models\StorageLocation;
use Illuminate\Database\Seeder;

class StorageLocationSeeder extends Seeder
{
    /**
     * Seed storage locations for testing.
     */
    public function run(): void
    {
        $supplier = Location::where('name', 'Central Supply')->first();
        $teamAlpha = Location::where('name', 'Team Alpha')->first();

        // Central Supply hierarchical storage
        $warehouse = StorageLocation::create([
            'location_id' => $supplier->id,
            'name' => 'Warehouse',
            'sort_order' => 1,
        ]);

        $shelfA = StorageLocation::create([
            'location_id' => $supplier->id,
            'parent_id' => $warehouse->id,
            'name' => 'Shelf A',
            'sort_order' => 1,
        ]);

        StorageLocation::create([
            'location_id' => $supplier->id,
            'parent_id' => $shelfA->id,
            'name' => 'Bin A1',
            'sort_order' => 1,
        ]);

        StorageLocation::create([
            'location_id' => $supplier->id,
            'parent_id' => $shelfA->id,
            'name' => 'Bin A2',
            'sort_order' => 2,
        ]);

        $shelfB = StorageLocation::create([
            'location_id' => $supplier->id,
            'parent_id' => $warehouse->id,
            'name' => 'Shelf B',
            'sort_order' => 2,
        ]);

        StorageLocation::create([
            'location_id' => $supplier->id,
            'parent_id' => $shelfB->id,
            'name' => 'Bin B1',
            'sort_order' => 1,
        ]);

        StorageLocation::create([
            'location_id' => $supplier->id,
            'parent_id' => $shelfB->id,
            'name' => 'Bin B2',
            'sort_order' => 2,
        ]);

        $coldStorage = StorageLocation::create([
            'location_id' => $supplier->id,
            'parent_id' => $warehouse->id,
            'name' => 'Cold Storage',
            'sort_order' => 3,
        ]);

        // Team Alpha hierarchical storage
        $pit = StorageLocation::create([
            'location_id' => $teamAlpha->id,
            'name' => 'Pit Area',
            'sort_order' => 1,
        ]);

        $redToolbox = StorageLocation::create([
            'location_id' => $teamAlpha->id,
            'parent_id' => $pit->id,
            'name' => 'Red Toolbox',
            'sort_order' => 1,
        ]);

        StorageLocation::create([
            'location_id' => $teamAlpha->id,
            'parent_id' => $redToolbox->id,
            'name' => 'Drawer 1',
            'sort_order' => 1,
        ]);

        StorageLocation::create([
            'location_id' => $teamAlpha->id,
            'parent_id' => $redToolbox->id,
            'name' => 'Drawer 2',
            'sort_order' => 2,
        ]);

        $blueToolbox = StorageLocation::create([
            'location_id' => $teamAlpha->id,
            'parent_id' => $pit->id,
            'name' => 'Blue Toolbox',
            'sort_order' => 2,
        ]);

        StorageLocation::create([
            'location_id' => $teamAlpha->id,
            'parent_id' => $blueToolbox->id,
            'name' => 'Top Drawer',
            'sort_order' => 1,
        ]);

        StorageLocation::create([
            'location_id' => $teamAlpha->id,
            'parent_id' => $blueToolbox->id,
            'name' => 'Bottom Drawer',
            'sort_order' => 2,
        ]);

        $partsCart = StorageLocation::create([
            'location_id' => $teamAlpha->id,
            'parent_id' => $pit->id,
            'name' => 'Parts Cart',
            'sort_order' => 3,
        ]);

        $workshop = StorageLocation::create([
            'location_id' => $teamAlpha->id,
            'name' => 'Workshop',
            'sort_order' => 2,
        ]);

        StorageLocation::create([
            'location_id' => $teamAlpha->id,
            'parent_id' => $workshop->id,
            'name' => 'Material Rack',
            'sort_order' => 1,
        ]);

        StorageLocation::create([
            'location_id' => $teamAlpha->id,
            'parent_id' => $workshop->id,
            'name' => 'Hardware Cabinet',
            'sort_order' => 2,
        ]);
    }
}

