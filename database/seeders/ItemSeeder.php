<?php

namespace Database\Seeders;

use App\Models\Category;
use App\Models\Item;
use App\Models\Location;
use App\Models\StorageLocation;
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

        // Vendors
        $revRobotics = Vendor::where('name', 'REV Robotics')->first();
        $andyMark = Vendor::where('name', 'AndyMark')->first();
        $wcProducts = Vendor::where('name', 'West Coast Products')->first();
        $vexRobotics = Vendor::where('name', 'VEX Robotics')->first();
        $mcMaster = Vendor::where('name', 'McMaster-Carr')->first();

        // Categories
        $motors = Category::where('name', 'Motors')->first();
        $controllers = Category::where('name', 'Controllers')->first();
        $sensors = Category::where('name', 'Sensors')->first();
        $structural = Category::where('name', 'Structural')->first();
        $gears = Category::where('name', 'Gears')->first();
        $fasteners = Category::where('name', 'Fasteners')->first();
        $pneumatics = Category::where('name', 'Pneumatics')->first();

        // Storage Locations - Central Supply
        $warehouseShelfABin1 = StorageLocation::where('name', 'Bin A1')
            ->whereHas('location', fn($q) => $q->where('name', 'Central Supply'))
            ->first();
        $warehouseShelfABin2 = StorageLocation::where('name', 'Bin A2')
            ->whereHas('location', fn($q) => $q->where('name', 'Central Supply'))
            ->first();
        $warehouseShelfBBin1 = StorageLocation::where('name', 'Bin B1')
            ->whereHas('location', fn($q) => $q->where('name', 'Central Supply'))
            ->first();
        $warehouseShelfBBin2 = StorageLocation::where('name', 'Bin B2')
            ->whereHas('location', fn($q) => $q->where('name', 'Central Supply'))
            ->first();
        $coldStorage = StorageLocation::where('name', 'Cold Storage')
            ->whereHas('location', fn($q) => $q->where('name', 'Central Supply'))
            ->first();

        // Storage Locations - Team Alpha
        $redToolboxDrawer1 = StorageLocation::where('name', 'Drawer 1')
            ->whereHas('parent', fn($q) => $q->where('name', 'Red Toolbox'))
            ->first();
        $blueToolboxTop = StorageLocation::where('name', 'Top Drawer')
            ->whereHas('parent', fn($q) => $q->where('name', 'Blue Toolbox'))
            ->first();
        $materialRack = StorageLocation::where('name', 'Material Rack')
            ->whereHas('location', fn($q) => $q->where('name', 'Team Alpha'))
            ->first();
        $hardwareCabinet = StorageLocation::where('name', 'Hardware Cabinet')
            ->whereHas('location', fn($q) => $q->where('name', 'Team Alpha'))
            ->first();

        // ========================================
        // Central Supply Inventory - Motors
        // ========================================

        // NEO Brushless Motor - with custom fields
        $neo = Item::create([
            'location_id' => $supplier->id,
            'name' => 'NEO Brushless Motor',
            'sku' => 'REV-21-1650',
            'price' => 60.00,
            'cost' => 48.00,
            'quantity_on_hand' => 25,
            'restock_threshold' => 10,
            'consumable' => false,
            'notes' => 'High-performance brushless motor for FRC applications',
            'custom_field_values' => [
                'Motor Type' => 'Brushless',
                'Voltage' => 12,
                'RPM' => 5676,
                'Stall Current (A)' => 105,
            ],
        ]);
        $neo->categories()->attach($motors);
        $neo->vendors()->attach($revRobotics->id, [
            'item_number' => 'REV-21-1650',
            'product_link' => 'https://www.revrobotics.com/rev-21-1650/',
            'preference' => 'preferred',
        ]);
        if ($warehouseShelfABin2) {
            $neo->storageLocations()->attach($warehouseShelfABin2->id);
        }

        // Falcon 500 Motor - with custom fields and multiple vendors
        $falcon = Item::create([
            'location_id' => $supplier->id,
            'name' => 'Falcon 500 Motor',
            'sku' => 'am-6515',
            'price' => 140.00,
            'cost' => 115.00,
            'quantity_on_hand' => 15,
            'restock_threshold' => 5,
            'consumable' => false,
            'notes' => 'Integrated motor controller, high torque',
            'custom_field_values' => [
                'Motor Type' => 'Brushless',
                'Voltage' => 12,
                'RPM' => 6380,
                'Stall Current (A)' => 257,
            ],
        ]);
        $falcon->categories()->attach($motors);
        $falcon->vendors()->attach($andyMark->id, [
            'item_number' => 'am-6515',
            'product_link' => 'https://www.andymark.com/products/falcon-500-powered-by-talon-fx',
            'preference' => 'preferred',
        ]);
        $falcon->vendors()->attach($wcProducts->id, [
            'item_number' => 'WCP-0862',
            'product_link' => 'https://www.wcproducts.com/products/falcon-500',
            'preference' => null,
        ]);
        if ($warehouseShelfABin2) {
            $falcon->storageLocations()->attach($warehouseShelfABin2->id);
        }

        // ========================================
        // Central Supply Inventory - Controllers
        // ========================================

        $roborio = Item::create([
            'location_id' => $supplier->id,
            'name' => 'RoboRIO 2',
            'sku' => 'NI-RIO2',
            'price' => 500.00,
            'cost' => 425.00,
            'quantity_on_hand' => 5,
            'restock_threshold' => 2,
            'consumable' => false,
            'notes' => 'Main robot controller for FRC',
        ]);
        $roborio->categories()->attach($controllers);
        $roborio->vendors()->attach($andyMark->id, [
            'item_number' => 'am-3000',
            'product_link' => 'https://www.andymark.com/products/roborio-2-0',
            'preference' => 'preferred',
        ]);
        if ($warehouseShelfBBin1) {
            $roborio->storageLocations()->attach($warehouseShelfBBin1->id);
        }

        $sparkMax = Item::create([
            'location_id' => $supplier->id,
            'name' => 'SPARK MAX Motor Controller',
            'sku' => 'REV-11-2158',
            'price' => 90.00,
            'cost' => 72.00,
            'quantity_on_hand' => 20,
            'restock_threshold' => 8,
            'consumable' => false,
            'notes' => 'Brushless motor controller with CAN support',
        ]);
        $sparkMax->categories()->attach($controllers);
        $sparkMax->vendors()->attach($revRobotics->id, [
            'item_number' => 'REV-11-2158',
            'product_link' => 'https://www.revrobotics.com/rev-11-2158/',
            'preference' => 'preferred',
        ]);
        if ($warehouseShelfBBin1) {
            $sparkMax->storageLocations()->attach($warehouseShelfBBin1->id);
        }

        // Swerve Drive Module
        $swerve = Item::create([
            'location_id' => $supplier->id,
            'name' => 'Swerve Drive Module',
            'sku' => 'SDS-MK4I',
            'price' => 350.00,
            'cost' => 280.00,
            'quantity_on_hand' => 12,
            'restock_threshold' => 4,
            'consumable' => false,
            'notes' => 'MK4i swerve module with NEO motor',
        ]);
        $swerve->categories()->attach($structural);
        $swerve->vendors()->attach($wcProducts->id, [
            'item_number' => 'SDS-MK4I-L2',
            'product_link' => 'https://www.swervedrivespecialties.com/products/mk4i-swerve-module',
            'preference' => 'preferred',
        ]);
        if ($warehouseShelfBBin2) {
            $swerve->storageLocations()->attach($warehouseShelfBBin2->id);
        }

        // ========================================
        // Central Supply Inventory - Sensors
        // ========================================

        $colorSensor = Item::create([
            'location_id' => $supplier->id,
            'name' => 'Color Sensor V3',
            'sku' => 'REV-31-1557',
            'price' => 35.00,
            'cost' => 28.00,
            'quantity_on_hand' => 12,
            'restock_threshold' => 5,
            'consumable' => false,
            'notes' => 'I2C color and proximity sensor',
        ]);
        $colorSensor->categories()->attach($sensors);
        $colorSensor->vendors()->attach($revRobotics->id, [
            'item_number' => 'REV-31-1557',
            'product_link' => 'https://www.revrobotics.com/rev-31-1557/',
            'preference' => 'preferred',
        ]);
        if ($warehouseShelfBBin2) {
            $colorSensor->storageLocations()->attach($warehouseShelfBBin2->id);
        }

        $encoder = Item::create([
            'location_id' => $supplier->id,
            'name' => 'Through Bore Encoder',
            'sku' => 'REV-11-1271',
            'price' => 45.00,
            'cost' => 36.00,
            'quantity_on_hand' => 18,
            'restock_threshold' => 6,
            'consumable' => false,
            'notes' => 'Absolute encoder with 8192 counts per revolution',
        ]);
        $encoder->categories()->attach($sensors);
        $encoder->vendors()->attach($revRobotics->id, [
            'item_number' => 'REV-11-1271',
            'product_link' => 'https://www.revrobotics.com/rev-11-1271/',
            'preference' => 'preferred',
        ]);
        if ($warehouseShelfBBin2) {
            $encoder->storageLocations()->attach($warehouseShelfBBin2->id);
        }

        // ========================================
        // Central Supply Inventory - Gears
        // ========================================

        $gear20tooth = Item::create([
            'location_id' => $supplier->id,
            'name' => '20 Tooth Gear - 20DP',
            'sku' => 'VEX-276-2164',
            'price' => 3.50,
            'cost' => 2.80,
            'quantity_on_hand' => 40,
            'restock_threshold' => 15,
            'consumable' => false,
            'notes' => 'Standard 20DP gear with 1/2" hex bore',
            'custom_field_values' => [
                'Tooth Count' => 20,
                'Pitch' => '20DP',
                'Bore Size' => '1/2" hex',
            ],
        ]);
        $gear20tooth->categories()->attach($gears);
        $gear20tooth->vendors()->attach($vexRobotics->id, [
            'item_number' => '276-2164',
            'product_link' => 'https://www.vexrobotics.com/276-2164.html',
            'preference' => 'preferred',
        ]);
        if ($warehouseShelfABin1) {
            $gear20tooth->storageLocations()->attach($warehouseShelfABin1->id);
        }

        $gear60tooth = Item::create([
            'location_id' => $supplier->id,
            'name' => '60 Tooth Gear - 20DP',
            'sku' => 'VEX-276-2166',
            'price' => 8.00,
            'cost' => 6.40,
            'quantity_on_hand' => 25,
            'restock_threshold' => 10,
            'consumable' => false,
            'notes' => 'Large 20DP gear for high reduction',
            'custom_field_values' => [
                'Tooth Count' => 60,
                'Pitch' => '20DP',
                'Bore Size' => '1/2" hex',
            ],
        ]);
        $gear60tooth->categories()->attach($gears);
        $gear60tooth->vendors()->attach($vexRobotics->id, [
            'item_number' => '276-2166',
            'product_link' => 'https://www.vexrobotics.com/276-2166.html',
            'preference' => 'preferred',
        ]);
        if ($warehouseShelfABin1) {
            $gear60tooth->storageLocations()->attach($warehouseShelfABin1->id);
        }

        // ========================================
        // Central Supply Inventory - Pneumatics
        // ========================================

        $pneumaticCylinder = Item::create([
            'location_id' => $supplier->id,
            'name' => 'Pneumatic Cylinder - 1.5" Bore x 2" Stroke',
            'sku' => 'AM-3551',
            'price' => 45.00,
            'cost' => 36.00,
            'quantity_on_hand' => 12,
            'restock_threshold' => 4,
            'consumable' => false,
            'notes' => 'Double-acting pneumatic cylinder',
            'custom_field_values' => [
                'Working Pressure (PSI)' => 60,
                'Port Size' => '1/8 NPT',
                'Stroke Length' => '2 inches',
            ],
        ]);
        $pneumaticCylinder->categories()->attach($pneumatics);
        $pneumaticCylinder->vendors()->attach($andyMark->id, [
            'item_number' => 'am-3551',
            'product_link' => 'https://www.andymark.com/products/1-5-bore-x-2-stroke-pneumatic-cylinder',
            'preference' => 'preferred',
        ]);
        if ($coldStorage) {
            $pneumaticCylinder->storageLocations()->attach($coldStorage->id);
        }

        $solenoidValve = Item::create([
            'location_id' => $supplier->id,
            'name' => 'Solenoid Valve - Single',
            'sku' => 'AM-2005',
            'price' => 18.00,
            'cost' => 14.40,
            'quantity_on_hand' => 20,
            'restock_threshold' => 8,
            'consumable' => false,
            'notes' => '12V DC solenoid valve for pneumatic control',
            'custom_field_values' => [
                'Working Pressure (PSI)' => 120,
                'Port Size' => '1/8 NPT',
            ],
        ]);
        $solenoidValve->categories()->attach($pneumatics);
        $solenoidValve->vendors()->attach($andyMark->id, [
            'item_number' => 'am-2005',
            'product_link' => 'https://www.andymark.com/products/single-solenoid-valve',
            'preference' => 'preferred',
        ]);
        if ($coldStorage) {
            $solenoidValve->storageLocations()->attach($coldStorage->id);
        }

        // ========================================
        // Central Supply Inventory - Fasteners
        // ========================================

        $buttonHeadScrews = Item::create([
            'location_id' => $supplier->id,
            'name' => '10-32 x 1/2" Button Head Screws (100pk)',
            'sku' => 'MCM-92095A115',
            'price' => 12.00,
            'cost' => 9.60,
            'quantity_on_hand' => 30,
            'restock_threshold' => 10,
            'consumable' => true,
            'notes' => 'Stainless steel, hex socket',
        ]);
        $buttonHeadScrews->categories()->attach($fasteners);
        $buttonHeadScrews->vendors()->attach($mcMaster->id, [
            'item_number' => '92095A115',
            'product_link' => 'https://www.mcmaster.com/92095A115/',
            'preference' => 'preferred',
        ]);
        if ($warehouseShelfABin1) {
            $buttonHeadScrews->storageLocations()->attach($warehouseShelfABin1->id);
        }

        // ========================================
        // Central Supply Inventory - Structural
        // ========================================

        $aluminumExtrusion = Item::create([
            'location_id' => $supplier->id,
            'name' => 'Aluminum Extrusion 1x1 - 48" Length',
            'sku' => 'WCP-0001',
            'price' => 18.00,
            'cost' => 14.40,
            'quantity_on_hand' => 60,
            'restock_threshold' => 20,
            'consumable' => false,
            'notes' => '1" x 1" aluminum extrusion, 0.125" wall thickness',
        ]);
        $aluminumExtrusion->categories()->attach($structural);
        $aluminumExtrusion->vendors()->attach($wcProducts->id, [
            'item_number' => 'WCP-0001',
            'product_link' => 'https://www.wcproducts.com/products/1x1-extrusion',
            'preference' => 'preferred',
        ]);
        $aluminumExtrusion->vendors()->attach($andyMark->id, [
            'item_number' => 'am-3500',
            'product_link' => 'https://www.andymark.com/products/1-x-1-extrusion',
            'preference' => null,
        ]);

        // ========================================
        // Team Alpha Inventory
        // ========================================

        $robotParts = Category::where('name', 'Robot Parts')
            ->where('location_id', $teamAlpha->id)->first();
        $tools = Category::where('name', 'Tools')
            ->where('location_id', $teamAlpha->id)->first();
        $consumables = Category::where('name', 'Consumables')
            ->where('location_id', $teamAlpha->id)->first();

        $drillBits = Item::create([
            'location_id' => $teamAlpha->id,
            'name' => 'Drill Bit Set - Metric',
            'sku' => 'DEWALT-DW1177',
            'price' => 45.00,
            'cost' => 36.00,
            'quantity_on_hand' => 2,
            'restock_threshold' => 1,
            'consumable' => false,
            'notes' => '13-piece metric drill bit set',
        ]);
        $drillBits->categories()->attach($tools);
        if ($redToolboxDrawer1) {
            $drillBits->storageLocations()->attach($redToolboxDrawer1->id);
        }

        $zipTies = Item::create([
            'location_id' => $teamAlpha->id,
            'name' => 'Cable Ties 8" (100pk)',
            'sku' => 'MCM-7130K13',
            'price' => 6.00,
            'cost' => 4.80,
            'quantity_on_hand' => 25,
            'restock_threshold' => 10,
            'consumable' => true,
            'notes' => 'Black nylon cable ties',
        ]);
        $zipTies->categories()->attach($consumables);
        if ($hardwareCabinet) {
            $zipTies->storageLocations()->attach($hardwareCabinet->id);
        }

        $teamScrews = Item::create([
            'location_id' => $teamAlpha->id,
            'name' => '1/4-20 x 1" Socket Head Screws (50pk)',
            'price' => 10.00,
            'cost' => 8.00,
            'quantity_on_hand' => 18,
            'restock_threshold' => 5,
            'consumable' => true,
            'notes' => 'For robot assembly',
        ]);
        $teamScrews->categories()->attach($robotParts);
        if ($hardwareCabinet) {
            $teamScrews->storageLocations()->attach($hardwareCabinet->id);
        }

        $teamAluminumPlate = Item::create([
            'location_id' => $teamAlpha->id,
            'name' => 'Aluminum Plate 12x12x0.25"',
            'sku' => 'WCP-0250',
            'price' => 25.00,
            'cost' => 20.00,
            'quantity_on_hand' => 8,
            'restock_threshold' => 3,
            'consumable' => false,
            'notes' => '6061 aluminum plate for custom fabrication',
        ]);
        $teamAluminumPlate->categories()->attach($robotParts);
        if ($materialRack) {
            $teamAluminumPlate->storageLocations()->attach($materialRack->id);
        }

        // ========================================
        // LOW STOCK ITEMS - For testing low stock alerts
        // ========================================

        // Low stock item 1 - Central Supply: Bearings (2 on hand, threshold 5)
        $lowStockBearings = Item::create([
            'location_id' => $supplier->id,
            'name' => '1/2" Flanged Ball Bearings (2pk)',
            'sku' => 'BEARING-FLANGE-05',
            'price' => 12.00,
            'cost' => 8.00,
            'quantity_on_hand' => 2,
            'restock_threshold' => 5,
            'consumable' => false,
            'notes' => 'LOW STOCK - Need to reorder soon',
        ]);
        $lowStockBearings->categories()->attach($structural);
        $lowStockBearings->vendors()->attach($mcMaster->id, [
            'item_number' => '6383K91',
            'product_link' => 'https://www.mcmaster.com/6383K91',
        ]);
        if ($warehouseShelfBBin1) {
            $lowStockBearings->storageLocations()->attach($warehouseShelfBBin1->id);
        }

        // Low stock item 2 - Central Supply: Zip ties (1 on hand, threshold 3)
        $lowStockZipTies = Item::create([
            'location_id' => $supplier->id,
            'name' => 'Heavy Duty Cable Ties 12" (50pk)',
            'sku' => 'ZIP-HEAVY-12',
            'price' => 8.00,
            'cost' => 5.00,
            'quantity_on_hand' => 1,
            'restock_threshold' => 3,
            'consumable' => true,
            'notes' => 'CRITICAL LOW STOCK - Reorder immediately',
        ]);
        $lowStockZipTies->categories()->attach($fasteners);
        $lowStockZipTies->vendors()->attach($mcMaster->id, [
            'item_number' => '7130K73',
            'product_link' => 'https://www.mcmaster.com/7130K73',
        ]);
        if ($warehouseShelfABin2) {
            $lowStockZipTies->storageLocations()->attach($warehouseShelfABin2->id);
        }

        // Low stock item 3 - Team Alpha: Pneumatic fittings (0 on hand, threshold 2)
        $lowStockFittings = Item::create([
            'location_id' => $teamAlpha->id,
            'name' => '1/4" Push-to-Connect Fittings (10pk)',
            'sku' => 'FITTING-PTC-025',
            'price' => 15.00,
            'cost' => 10.00,
            'quantity_on_hand' => 0,
            'restock_threshold' => 2,
            'consumable' => true,
            'notes' => 'OUT OF STOCK - Need for pneumatic system',
        ]);
        $lowStockFittings->categories()->attach($pneumatics);
        $lowStockFittings->vendors()->attach($andyMark->id, [
            'item_number' => 'am-3705',
            'product_link' => 'https://www.andymark.com/products/push-to-connect-fittings',
        ]);
        if ($hardwareCabinet) {
            $lowStockFittings->storageLocations()->attach($hardwareCabinet->id);
        }
    }
}

