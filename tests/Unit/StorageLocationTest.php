<?php

namespace Tests\Unit;

use App\Models\Location;
use App\Models\StorageLocation;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class StorageLocationTest extends TestCase
{
    use RefreshDatabase;

    public function test_build_path_for_root_location(): void
    {
        $location = Location::factory()->create();
        $storageLocation = $location->storageLocations()->create([
            'name' => 'Warehouse A',
        ]);

        $path = $storageLocation->buildPath();

        $this->assertEquals('Warehouse A', $path);
    }

    public function test_build_path_for_nested_location(): void
    {
        $location = Location::factory()->create();
        
        $warehouse = $location->storageLocations()->create([
            'name' => 'Warehouse A',
        ]);

        $shelf = $location->storageLocations()->create([
            'name' => 'Shelf 1',
            'parent_id' => $warehouse->id,
        ]);

        $bin = $location->storageLocations()->create([
            'name' => 'Bin 3',
            'parent_id' => $shelf->id,
        ]);

        // Refresh to get updated paths
        $bin->refresh();

        $path = $bin->buildPath();

        $this->assertEquals('Warehouse A > Shelf 1 > Bin 3', $path);
    }

    public function test_depth_is_calculated_on_save(): void
    {
        $location = Location::factory()->create();
        
        $warehouse = $location->storageLocations()->create([
            'name' => 'Warehouse A',
        ]);

        $this->assertEquals(0, $warehouse->depth);

        $shelf = $location->storageLocations()->create([
            'name' => 'Shelf 1',
            'parent_id' => $warehouse->id,
        ]);

        $this->assertEquals(1, $shelf->depth);

        $bin = $location->storageLocations()->create([
            'name' => 'Bin 3',
            'parent_id' => $shelf->id,
        ]);

        $this->assertEquals(2, $bin->depth);
    }

    public function test_path_is_updated_on_save(): void
    {
        $location = Location::factory()->create();
        
        $warehouse = $location->storageLocations()->create([
            'name' => 'Warehouse A',
        ]);

        $warehouse->refresh();
        $this->assertEquals('Warehouse A', $warehouse->path);

        $shelf = $location->storageLocations()->create([
            'name' => 'Shelf 1',
            'parent_id' => $warehouse->id,
        ]);

        $shelf->refresh();
        $this->assertEquals('Warehouse A > Shelf 1', $shelf->path);
    }

    public function test_children_relationship(): void
    {
        $location = Location::factory()->create();
        
        $warehouse = $location->storageLocations()->create([
            'name' => 'Warehouse A',
        ]);

        $shelf1 = $location->storageLocations()->create([
            'name' => 'Shelf 1',
            'parent_id' => $warehouse->id,
        ]);

        $shelf2 = $location->storageLocations()->create([
            'name' => 'Shelf 2',
            'parent_id' => $warehouse->id,
        ]);

        $children = $warehouse->children;

        $this->assertCount(2, $children);
        $this->assertTrue($children->contains($shelf1));
        $this->assertTrue($children->contains($shelf2));
    }

    public function test_parent_relationship(): void
    {
        $location = Location::factory()->create();
        
        $warehouse = $location->storageLocations()->create([
            'name' => 'Warehouse A',
        ]);

        $shelf = $location->storageLocations()->create([
            'name' => 'Shelf 1',
            'parent_id' => $warehouse->id,
        ]);

        $this->assertInstanceOf(StorageLocation::class, $shelf->parent);
        $this->assertEquals($warehouse->id, $shelf->parent->id);
    }

    public function test_location_relationship(): void
    {
        $location = Location::factory()->create();

        $storageLocation = $location->storageLocations()->create([
            'name' => 'Warehouse A',
        ]);

        $this->assertInstanceOf(Location::class, $storageLocation->location);
        $this->assertEquals($location->id, $storageLocation->location->id);
    }

    public function test_root_location_has_null_parent(): void
    {
        $location = Location::factory()->create();

        $warehouse = $location->storageLocations()->create([
            'name' => 'Warehouse A',
        ]);

        $shelf = $location->storageLocations()->create([
            'name' => 'Shelf 1',
            'parent_id' => $warehouse->id,
        ]);

        $this->assertNull($warehouse->parent_id);
        $this->assertNotNull($shelf->parent_id);
        $this->assertEquals($warehouse->id, $shelf->parent_id);
    }
}

