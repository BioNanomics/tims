<?php

namespace Database\Seeders;

use App\Models\Category;
use App\Models\Location;
use Illuminate\Database\Seeder;

class CategorySeeder extends Seeder
{
    /**
     * Seed categories for testing.
     */
    public function run(): void
    {
        $supplier = Location::where('name', 'Central Supply')->first();
        $teamAlpha = Location::where('name', 'Team Alpha')->first();

        // Categories for Central Supply
        $electronics = Category::create([
            'location_id' => $supplier->id,
            'name' => 'Electronics',
            'description' => 'Electronic components and control systems',
        ]);

        Category::create([
            'location_id' => $supplier->id,
            'parent_id' => $electronics->id,
            'name' => 'Sensors',
            'description' => 'Various sensors for robot feedback',
        ]);

        Category::create([
            'location_id' => $supplier->id,
            'parent_id' => $electronics->id,
            'name' => 'Motors',
            'description' => 'Drive and mechanism motors',
            'custom_fields' => [
                [
                    'name' => 'Motor Type',
                    'type' => 'select',
                    'required' => true,
                    'options' => ['Brushed', 'Brushless', 'Stepper', 'Servo'],
                    'sort_order' => 1,
                ],
                [
                    'name' => 'Voltage',
                    'type' => 'number',
                    'required' => true,
                    'options' => [],
                    'sort_order' => 2,
                ],
                [
                    'name' => 'RPM',
                    'type' => 'number',
                    'required' => false,
                    'options' => [],
                    'sort_order' => 3,
                ],
                [
                    'name' => 'Stall Current (A)',
                    'type' => 'number',
                    'required' => false,
                    'options' => [],
                    'sort_order' => 4,
                ],
            ],
        ]);

        Category::create([
            'location_id' => $supplier->id,
            'parent_id' => $electronics->id,
            'name' => 'Controllers',
            'description' => 'Motor controllers and main controllers',
        ]);

        $mechanical = Category::create([
            'location_id' => $supplier->id,
            'name' => 'Mechanical',
            'description' => 'Mechanical components and structural parts',
        ]);

        Category::create([
            'location_id' => $supplier->id,
            'parent_id' => $mechanical->id,
            'name' => 'Fasteners',
            'description' => 'Bolts, nuts, screws, and other fasteners',
        ]);

        Category::create([
            'location_id' => $supplier->id,
            'parent_id' => $mechanical->id,
            'name' => 'Gears',
            'description' => 'Gears and gearboxes',
            'custom_fields' => [
                [
                    'name' => 'Tooth Count',
                    'type' => 'number',
                    'required' => true,
                    'options' => [],
                    'sort_order' => 1,
                ],
                [
                    'name' => 'Pitch',
                    'type' => 'select',
                    'required' => true,
                    'options' => ['20DP', '32DP', 'MOD 1.0', 'MOD 1.5', 'MOD 2.0'],
                    'sort_order' => 2,
                ],
                [
                    'name' => 'Bore Size',
                    'type' => 'text',
                    'required' => false,
                    'options' => [],
                    'sort_order' => 3,
                ],
            ],
        ]);

        Category::create([
            'location_id' => $supplier->id,
            'parent_id' => $mechanical->id,
            'name' => 'Structural',
            'description' => 'Aluminum extrusion, tubing, and plates',
        ]);

        Category::create([
            'location_id' => $supplier->id,
            'name' => 'Pneumatics',
            'description' => 'Pneumatic cylinders, valves, and fittings',
            'custom_fields' => [
                [
                    'name' => 'Working Pressure (PSI)',
                    'type' => 'number',
                    'required' => false,
                    'options' => [],
                    'sort_order' => 1,
                ],
                [
                    'name' => 'Port Size',
                    'type' => 'select',
                    'required' => false,
                    'options' => ['1/8 NPT', '1/4 NPT', '1/8 Push-to-Connect', '1/4 Push-to-Connect'],
                    'sort_order' => 2,
                ],
                [
                    'name' => 'Stroke Length',
                    'type' => 'text',
                    'required' => false,
                    'options' => [],
                    'sort_order' => 3,
                ],
            ],
        ]);

        // Categories for Team Alpha
        Category::create([
            'location_id' => $teamAlpha->id,
            'name' => 'Robot Parts',
            'description' => 'Parts currently on or for the competition robot',
        ]);

        Category::create([
            'location_id' => $teamAlpha->id,
            'name' => 'Tools',
            'description' => 'Hand tools and power tools',
        ]);

        Category::create([
            'location_id' => $teamAlpha->id,
            'name' => 'Consumables',
            'description' => 'Zip ties, tape, lubricants, etc.',
        ]);
    }
}

