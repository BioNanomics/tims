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

    // ========== HasHierarchy trait ==========

    public function test_get_descendant_ids_includes_self(): void
    {
        $location = Location::factory()->create();

        $warehouse = $location->storageLocations()->create([
            'name' => 'Warehouse A',
        ]);

        $shelf = $location->storageLocations()->create([
            'name' => 'Shelf 1',
            'parent_id' => $warehouse->id,
        ]);

        $ids = $warehouse->getDescendantIds();

        $this->assertContains($warehouse->id, $ids);
        $this->assertContains($shelf->id, $ids);
        $this->assertCount(2, $ids);
    }

    public function test_get_descendant_ids_returns_only_self_for_leaf(): void
    {
        $location = Location::factory()->create();

        $warehouse = $location->storageLocations()->create([
            'name' => 'Warehouse A',
        ]);

        $ids = $warehouse->getDescendantIds();

        $this->assertEquals([$warehouse->id], $ids);
    }

    public function test_get_descendant_ids_traverses_deep_hierarchy(): void
    {
        $location = Location::factory()->create();

        $warehouse = $location->storageLocations()->create(['name' => 'Warehouse']);
        $shelf = $location->storageLocations()->create([
            'name' => 'Shelf',
            'parent_id' => $warehouse->id,
        ]);
        $bin = $location->storageLocations()->create([
            'name' => 'Bin',
            'parent_id' => $shelf->id,
        ]);

        $ids = $warehouse->getDescendantIds();

        $this->assertCount(3, $ids);
        $this->assertContains($warehouse->id, $ids);
        $this->assertContains($shelf->id, $ids);
        $this->assertContains($bin->id, $ids);
    }

    public function test_expand_with_descendants_expands_id_array(): void
    {
        $location = Location::factory()->create();

        $warehouse = $location->storageLocations()->create(['name' => 'Warehouse']);
        $shelf = $location->storageLocations()->create([
            'name' => 'Shelf',
            'parent_id' => $warehouse->id,
        ]);
        $bin = $location->storageLocations()->create([
            'name' => 'Bin',
            'parent_id' => $shelf->id,
        ]);

        $expanded = StorageLocation::expandWithDescendants([$warehouse->id]);

        $this->assertContains($warehouse->id, $expanded);
        $this->assertContains($shelf->id, $expanded);
        $this->assertContains($bin->id, $expanded);
        $this->assertCount(3, $expanded);
    }

    public function test_expand_with_descendants_returns_unique_ids(): void
    {
        $location = Location::factory()->create();

        $warehouse = $location->storageLocations()->create(['name' => 'Warehouse']);
        $shelf = $location->storageLocations()->create([
            'name' => 'Shelf',
            'parent_id' => $warehouse->id,
        ]);

        // Pass both — shelf IDs should not be duplicated
        $expanded = StorageLocation::expandWithDescendants([$warehouse->id, $shelf->id]);

        $this->assertCount(2, $expanded);
    }

    public function test_expand_with_descendants_handles_empty_array(): void
    {
        $expanded = StorageLocation::expandWithDescendants([]);

        $this->assertEmpty($expanded);
    }
}

