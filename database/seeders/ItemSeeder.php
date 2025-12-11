<?php

namespace Database\Seeders;

use App\Models\Category;
use App\Models\Item;
use App\Models\Location;
use App\Models\Vendor;
use Illuminate\Database\Seeder;

class ItemSeeder extends Seeder
{
    /**
     * Seed items for testing.
     */
    public function run(): void
    {
        $supplier = Location::where('name', 'Central Supply')->first();
        $teamAlpha = Location::where('name', 'Team Alpha')->first();

        $revRobotics = Vendor::where('name', 'REV Robotics')->first();
        $andyMark = Vendor::where('name', 'AndyMark')->first();
        $wcProducts = Vendor::where('name', 'West Coast Products')->first();

        $motors = Category::where('name', 'Motors')->first();
        $controllers = Category::where('name', 'Controllers')->first();
        $sensors = Category::where('name', 'Sensors')->first();
        $structural = Category::where('name', 'Structural')->first();

        // Central Supply inventory
        $swerve = Item::create([
            'location_id' => $supplier->id,
            'name' => 'Swerve Drive Module',
            'item_number' => 'SWV-001',
            'sku' => 'MAXSwerve-Complete',
            'price' => 509.00,
            'quantity_on_hand' => 10,
            'restock_threshold' => 4,
            'consumable' => false,
            'vendor_id' => $revRobotics->id,
            'product_link' => 'https://www.revrobotics.com/maxswerve/',
            'notes' => 'Complete swerve module with NEO motor',
            'storage_location' => 'Shelf A1',
        ]);

        $neo = Item::create([
            'location_id' => $supplier->id,
            'name' => 'NEO Brushless Motor',
            'item_number' => 'MTR-001',
            'sku' => 'REV-21-1650',
            'price' => 60.00,
            'quantity_on_hand' => 25,
            'restock_threshold' => 10,
            'consumable' => false,
            'vendor_id' => $revRobotics->id,
            'storage_location' => 'Shelf A2',
        ]);
        $neo->categories()->attach($motors);

        $falcon = Item::create([
            'location_id' => $supplier->id,
            'name' => 'Falcon 500 Motor',
            'item_number' => 'MTR-002',
            'sku' => 'am-6515',
            'price' => 140.00,
            'quantity_on_hand' => 15,
            'restock_threshold' => 5,
            'consumable' => false,
            'vendor_id' => $andyMark->id,
            'storage_location' => 'Shelf A2',
        ]);
        $falcon->categories()->attach($motors);

        $roborio = Item::create([
            'location_id' => $supplier->id,
            'name' => 'RoboRIO 2',
            'item_number' => 'CTL-001',
            'price' => 500.00,
            'quantity_on_hand' => 5,
            'restock_threshold' => 2,
            'consumable' => false,
            'storage_location' => 'Shelf B1',
        ]);
        $roborio->categories()->attach($controllers);

        $sparkMax = Item::create([
            'location_id' => $supplier->id,
            'name' => 'SPARK MAX Motor Controller',
            'item_number' => 'CTL-002',
            'sku' => 'REV-11-2158',
            'price' => 90.00,
            'quantity_on_hand' => 20,
            'restock_threshold' => 8,
            'consumable' => false,
            'vendor_id' => $revRobotics->id,
            'storage_location' => 'Shelf B1',
        ]);
        $sparkMax->categories()->attach($controllers);

        Item::create([
            'location_id' => $supplier->id,
            'name' => 'Color Sensor V3',
            'item_number' => 'SNS-001',
            'sku' => 'REV-31-1557',
            'price' => 35.00,
            'quantity_on_hand' => 12,
            'restock_threshold' => 5,
            'consumable' => false,
            'vendor_id' => $revRobotics->id,
            'storage_location' => 'Shelf B2',
        ]);

        Item::create([
            'location_id' => $supplier->id,
            'name' => 'Through Bore Encoder',
            'item_number' => 'SNS-002',
            'sku' => 'REV-11-1271',
            'price' => 45.00,
            'quantity_on_hand' => 18,
            'restock_threshold' => 6,
            'consumable' => false,
            'vendor_id' => $revRobotics->id,
            'storage_location' => 'Shelf B2',
        ]);

        // Team Alpha inventory
        $robotParts = Category::where('name', 'Robot Parts')
            ->where('location_id', $teamAlpha->id)->first();

        Item::create([
            'location_id' => $teamAlpha->id,
            'name' => 'Aluminum Extrusion 1x1',
            'item_number' => 'STR-001',
            'price' => 15.00,
            'quantity_on_hand' => 50,
            'restock_threshold' => 10,
            'consumable' => false,
            'storage_location' => 'Rack 1',
            'notes' => '1 meter lengths',
        ]);

        Item::create([
            'location_id' => $teamAlpha->id,
            'name' => '10-32 Button Head Screws (100pk)',
            'item_number' => 'FST-001',
            'price' => 8.00,
            'quantity_on_hand' => 15,
            'restock_threshold' => 5,
            'consumable' => true,
            'storage_location' => 'Hardware Bin 1',
        ]);
    }
}

