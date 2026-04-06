<?php

namespace Tests\Unit;

use App\Models\Category;
use App\Models\Location;
use App\Services\CategoryHierarchyService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class CategoryHierarchyServiceTest extends TestCase
{
    use RefreshDatabase;

    public function test_builds_full_path_and_depth_for_nested_categories(): void
    {
        $location = Location::factory()->create();
        $parent = Category::create([
            'location_id' => $location->id,
            'parent_id' => null,
            'name' => 'Parent',
            'description' => null,
            'custom_fields' => null,
            'sort_order' => 0,
        ]);
        $child = Category::create([
            'location_id' => $location->id,
            'parent_id' => $parent->id,
            'name' => 'Child',
            'description' => null,
            'custom_fields' => null,
            'sort_order' => 0,
        ]);

        $service = new CategoryHierarchyService;
        $flat = $service->forLocation($location)->keyBy('id');

        $this->assertSame('Parent', $flat[$parent->id]['full_path']);
        $this->assertSame(0, $flat[$parent->id]['depth']);
        $this->assertSame('Parent > Child', $flat[$child->id]['full_path']);
        $this->assertSame(1, $flat[$child->id]['depth']);
    }
}
