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

