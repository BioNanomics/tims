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
            'sku' => 'MAXSwerve-Complete',
            'price' => 509.00,
            'cost' => 450.00,
            'quantity_on_hand' => 10,
            'restock_threshold' => 4,
            'consumable' => false,
            'notes' => 'Complete swerve module with NEO motor',
            'storage_location' => 'Shelf A1',
        ]);
        $swerve->vendors()->attach($revRobotics->id, [
            'item_number' => 'SWV-001',
            'product_link' => 'https://www.revrobotics.com/maxswerve/',
        ]);

        $neo = Item::create([
            'location_id' => $supplier->id,
            'name' => 'NEO Brushless Motor',
            'sku' => 'REV-21-1650',
            'price' => 60.00,
            'cost' => 48.00,
            'quantity_on_hand' => 25,
            'restock_threshold' => 10,
            'consumable' => false,
            'storage_location' => 'Shelf A2',
        ]);
        $neo->categories()->attach($motors);
        $neo->vendors()->attach($revRobotics->id, ['item_number' => 'MTR-001']);

        $falcon = Item::create([
            'location_id' => $supplier->id,
            'name' => 'Falcon 500 Motor',
            'sku' => 'am-6515',
            'price' => 140.00,
            'cost' => 115.00,
            'quantity_on_hand' => 15,
            'restock_threshold' => 5,
            'consumable' => false,
            'storage_location' => 'Shelf A2',
        ]);
        $falcon->categories()->attach($motors);
        $falcon->vendors()->attach($andyMark->id, ['item_number' => 'MTR-002']);

        $roborio = Item::create([
            'location_id' => $supplier->id,
            'name' => 'RoboRIO 2',
            'price' => 500.00,
            'cost' => 425.00,
            'quantity_on_hand' => 5,
            'restock_threshold' => 2,
            'consumable' => false,
            'storage_location' => 'Shelf B1',
        ]);
        $roborio->categories()->attach($controllers);

        $sparkMax = Item::create([
            'location_id' => $supplier->id,
            'name' => 'SPARK MAX Motor Controller',
            'sku' => 'REV-11-2158',
            'price' => 90.00,
            'cost' => 72.00,
            'quantity_on_hand' => 20,
            'restock_threshold' => 8,
            'consumable' => false,
            'storage_location' => 'Shelf B1',
        ]);
        $sparkMax->categories()->attach($controllers);
        $sparkMax->vendors()->attach($revRobotics->id, ['item_number' => 'CTL-002']);

        $colorSensor = Item::create([
            'location_id' => $supplier->id,
            'name' => 'Color Sensor V3',
            'sku' => 'REV-31-1557',
            'price' => 35.00,
            'cost' => 28.00,
            'quantity_on_hand' => 12,
            'restock_threshold' => 5,
            'consumable' => false,
            'storage_location' => 'Shelf B2',
        ]);
        $colorSensor->vendors()->attach($revRobotics->id, ['item_number' => 'SNS-001']);

        $encoder = Item::create([
            'location_id' => $supplier->id,
            'name' => 'Through Bore Encoder',
            'sku' => 'REV-11-1271',
            'price' => 45.00,
            'cost' => 36.00,
            'quantity_on_hand' => 18,
            'restock_threshold' => 6,
            'consumable' => false,
            'storage_location' => 'Shelf B2',
        ]);
        $encoder->vendors()->attach($revRobotics->id, ['item_number' => 'SNS-002']);

        // Team Alpha inventory
        $robotParts = Category::where('name', 'Robot Parts')
            ->where('location_id', $teamAlpha->id)->first();

        Item::create([
            'location_id' => $teamAlpha->id,
            'name' => 'Aluminum Extrusion 1x1',
            'price' => 15.00,
            'cost' => 12.00,
            'quantity_on_hand' => 50,
            'restock_threshold' => 10,
            'consumable' => false,
            'storage_location' => 'Rack 1',
            'notes' => '1 meter lengths',
        ]);

        Item::create([
            'location_id' => $teamAlpha->id,
            'name' => '10-32 Button Head Screws (100pk)',
            'price' => 8.00,
            'cost' => 6.00,
            'quantity_on_hand' => 15,
            'restock_threshold' => 5,
            'consumable' => true,
            'storage_location' => 'Hardware Bin 1',
        ]);
    }
}

