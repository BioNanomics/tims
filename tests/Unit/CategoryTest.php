<?php

namespace Tests\Unit;

use App\Models\Category;
use App\Models\Item;
use App\Models\Location;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class CategoryTest extends TestCase
{
    use RefreshDatabase;

    public function test_is_root_returns_true_when_parent_id_is_null(): void
    {
        $location = Location::factory()->create();

        $category = $location->categories()->create([
            'name' => 'Root Category',
        ]);

        $this->assertTrue($category->isRoot());
    }

    public function test_is_root_returns_false_when_parent_id_is_set(): void
    {
        $location = Location::factory()->create();

        $parent = $location->categories()->create([
            'name' => 'Parent',
        ]);

        $child = $location->categories()->create([
            'name' => 'Child',
            'parent_id' => $parent->id,
        ]);

        $this->assertFalse($child->isRoot());
    }

    public function test_has_children_returns_true_when_children_exist(): void
    {
        $location = Location::factory()->create();

        $parent = $location->categories()->create([
            'name' => 'Parent',
        ]);

        $location->categories()->create([
            'name' => 'Child',
            'parent_id' => $parent->id,
        ]);

        $this->assertTrue($parent->hasChildren());
    }

    public function test_has_children_returns_false_when_no_children(): void
    {
        $location = Location::factory()->create();

        $category = $location->categories()->create([
            'name' => 'Leaf',
        ]);

        $this->assertFalse($category->hasChildren());
    }

    public function test_get_ancestors_returns_ordered_array(): void
    {
        $location = Location::factory()->create();

        $grandparent = $location->categories()->create(['name' => 'Grandparent']);
        $parent = $location->categories()->create([
            'name' => 'Parent',
            'parent_id' => $grandparent->id,
        ]);
        $child = $location->categories()->create([
            'name' => 'Child',
            'parent_id' => $parent->id,
        ]);

        $ancestors = $child->getAncestors();

        $this->assertCount(2, $ancestors);
        $this->assertEquals('Grandparent', $ancestors[0]->name);
        $this->assertEquals('Parent', $ancestors[1]->name);
    }

    public function test_get_ancestors_returns_empty_for_root(): void
    {
        $location = Location::factory()->create();

        $root = $location->categories()->create(['name' => 'Root']);

        $this->assertEmpty($root->getAncestors());
    }

    public function test_get_descendants_recursively_collects_children(): void
    {
        $location = Location::factory()->create();

        $root = $location->categories()->create(['name' => 'Root']);
        $child1 = $location->categories()->create([
            'name' => 'Child 1',
            'parent_id' => $root->id,
        ]);
        $child2 = $location->categories()->create([
            'name' => 'Child 2',
            'parent_id' => $root->id,
        ]);
        $grandchild = $location->categories()->create([
            'name' => 'Grandchild',
            'parent_id' => $child1->id,
        ]);

        $descendants = $root->getDescendants();

        $this->assertCount(3, $descendants);
        $descendantIds = array_map(fn($d) => $d->id, $descendants);
        $this->assertContains($child1->id, $descendantIds);
        $this->assertContains($child2->id, $descendantIds);
        $this->assertContains($grandchild->id, $descendantIds);
    }

    public function test_get_descendants_returns_empty_for_leaf(): void
    {
        $location = Location::factory()->create();

        $leaf = $location->categories()->create(['name' => 'Leaf']);

        $this->assertEmpty($leaf->getDescendants());
    }

    public function test_get_descendant_ids_includes_self(): void
    {
        $location = Location::factory()->create();

        $root = $location->categories()->create(['name' => 'Root']);
        $child = $location->categories()->create([
            'name' => 'Child',
            'parent_id' => $root->id,
        ]);

        $ids = $root->getDescendantIds();

        $this->assertContains($root->id, $ids);
        $this->assertContains($child->id, $ids);
        $this->assertCount(2, $ids);
    }

    public function test_expand_with_descendants_expands_id_array(): void
    {
        $location = Location::factory()->create();

        $root = $location->categories()->create(['name' => 'Root']);
        $child = $location->categories()->create([
            'name' => 'Child',
            'parent_id' => $root->id,
        ]);
        $grandchild = $location->categories()->create([
            'name' => 'Grandchild',
            'parent_id' => $child->id,
        ]);

        $expanded = Category::expandWithDescendants([$root->id]);

        $this->assertContains($root->id, $expanded);
        $this->assertContains($child->id, $expanded);
        $this->assertContains($grandchild->id, $expanded);
        $this->assertCount(3, $expanded);
    }

    public function test_expand_with_descendants_returns_unique_ids(): void
    {
        $location = Location::factory()->create();

        $root = $location->categories()->create(['name' => 'Root']);
        $child = $location->categories()->create([
            'name' => 'Child',
            'parent_id' => $root->id,
        ]);

        // Pass both root and child — child IDs should not be duplicated
        $expanded = Category::expandWithDescendants([$root->id, $child->id]);

        $this->assertCount(2, $expanded);
    }

    public function test_get_full_path_builds_breadcrumb_string(): void
    {
        $location = Location::factory()->create();

        $a = $location->categories()->create(['name' => 'Electronics']);
        $b = $location->categories()->create([
            'name' => 'Sensors',
            'parent_id' => $a->id,
        ]);
        $c = $location->categories()->create([
            'name' => 'Temperature',
            'parent_id' => $b->id,
        ]);

        $this->assertEquals('Electronics > Sensors > Temperature', $c->getFullPath());
    }

    public function test_get_full_path_for_root_returns_name_only(): void
    {
        $location = Location::factory()->create();

        $root = $location->categories()->create(['name' => 'Electronics']);

        $this->assertEquals('Electronics', $root->getFullPath());
    }

    public function test_custom_fields_cast_as_array(): void
    {
        $location = Location::factory()->create();

        $fields = [
            ['name' => 'Color', 'type' => 'text', 'required' => false, 'options' => []],
            ['name' => 'Size', 'type' => 'select', 'required' => true, 'options' => ['S', 'M', 'L']],
        ];

        $category = $location->categories()->create([
            'name' => 'Test',
            'custom_fields' => $fields,
        ]);

        $category->refresh();

        $this->assertIsArray($category->custom_fields);
        $this->assertCount(2, $category->custom_fields);
        $this->assertEquals('Color', $category->custom_fields[0]['name']);
    }

    public function test_location_relationship(): void
    {
        $location = Location::factory()->create();

        $category = $location->categories()->create(['name' => 'Test']);

        $this->assertInstanceOf(Location::class, $category->location);
        $this->assertEquals($location->id, $category->location->id);
    }

    public function test_parent_relationship(): void
    {
        $location = Location::factory()->create();

        $parent = $location->categories()->create(['name' => 'Parent']);
        $child = $location->categories()->create([
            'name' => 'Child',
            'parent_id' => $parent->id,
        ]);

        $this->assertInstanceOf(Category::class, $child->parent);
        $this->assertEquals($parent->id, $child->parent->id);
    }

    public function test_children_relationship(): void
    {
        $location = Location::factory()->create();

        $parent = $location->categories()->create(['name' => 'Parent']);
        $child1 = $location->categories()->create([
            'name' => 'Child 1',
            'parent_id' => $parent->id,
            'sort_order' => 1,
        ]);
        $child2 = $location->categories()->create([
            'name' => 'Child 2',
            'parent_id' => $parent->id,
            'sort_order' => 2,
        ]);

        $children = $parent->children;

        $this->assertCount(2, $children);
        $this->assertTrue($children->contains($child1));
        $this->assertTrue($children->contains($child2));
    }

    public function test_items_belongs_to_many_relationship(): void
    {
        $location = Location::factory()->create();

        $category = $location->categories()->create(['name' => 'Tools']);

        $item = $location->items()->create([
            'name' => 'Drill',
            'quantity_on_hand' => 1,
        ]);

        $category->items()->attach($item->id);

        $this->assertCount(1, $category->items);
        $this->assertEquals($item->id, $category->items->first()->id);
    }
}
