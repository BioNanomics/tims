<?php

namespace Tests\Unit\Services;

use App\Models\Category;
use App\Models\Item;
use App\Models\Location;
use App\Models\StorageLocation;
use App\Models\Vendor;
use App\Services\FilterMetadataService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class FilterMetadataServiceTest extends TestCase
{
    use RefreshDatabase;

    protected FilterMetadataService $service;
    protected Location $location;

    protected function setUp(): void
    {
        parent::setUp();
        $this->service = new FilterMetadataService();
        $this->location = Location::factory()->create();
    }

    // ---------------------------------------------------------------
    // computeFilteredMetadata — basic structure
    // ---------------------------------------------------------------

    public function test_empty_filtered_results_returns_empty_metadata(): void
    {
        $query = Item::query()->where('location_id', $this->location->id);

        $result = $this->service->computeFilteredMetadata($query, $this->location, []);

        $this->assertIsArray($result);
        $this->assertArrayHasKey('categories', $result);
        $this->assertArrayHasKey('vendors', $result);
        $this->assertArrayHasKey('storageLocations', $result);
        $this->assertArrayHasKey('customFieldOptions', $result);
        $this->assertEmpty($result['categories']);
        $this->assertEmpty($result['vendors']);
        $this->assertNull($result['storageLocations']);
        $this->assertEmpty($result['customFieldOptions']);
    }

    // ---------------------------------------------------------------
    // Categories
    // ---------------------------------------------------------------

    public function test_returns_correct_category_list(): void
    {
        $category = Category::create([
            'location_id' => $this->location->id,
            'name' => 'Electronics',
        ]);

        $item = Item::factory()->create(['location_id' => $this->location->id]);
        $item->categories()->attach($category->id);

        $categories = [
            ['id' => $category->id, 'name' => 'Electronics', 'parent_id' => null],
        ];

        $query = Item::query()->where('location_id', $this->location->id);
        $result = $this->service->computeFilteredMetadata($query, $this->location, $categories);

        $this->assertCount(1, $result['categories']);
        $this->assertEquals($category->id, $result['categories'][0]['id']);
    }

    public function test_category_not_included_when_no_matching_items(): void
    {
        $catWithItems = Category::create([
            'location_id' => $this->location->id,
            'name' => 'Used',
        ]);
        $catWithoutItems = Category::create([
            'location_id' => $this->location->id,
            'name' => 'Unused',
        ]);

        $item = Item::factory()->create(['location_id' => $this->location->id]);
        $item->categories()->attach($catWithItems->id);

        $categories = [
            ['id' => $catWithItems->id, 'name' => 'Used', 'parent_id' => null],
            ['id' => $catWithoutItems->id, 'name' => 'Unused', 'parent_id' => null],
        ];

        $query = Item::query()->where('location_id', $this->location->id);
        $result = $this->service->computeFilteredMetadata($query, $this->location, $categories);

        $this->assertCount(1, $result['categories']);
        $this->assertEquals($catWithItems->id, $result['categories'][0]['id']);
    }

    public function test_category_ancestor_expansion_parent_shown_when_child_has_items(): void
    {
        $parent = Category::create([
            'location_id' => $this->location->id,
            'name' => 'Electronics',
        ]);
        $child = Category::create([
            'location_id' => $this->location->id,
            'parent_id' => $parent->id,
            'name' => 'Sensors',
        ]);

        $item = Item::factory()->create(['location_id' => $this->location->id]);
        // Item is in child category only
        $item->categories()->attach($child->id);

        $categories = [
            ['id' => $parent->id, 'name' => 'Electronics', 'parent_id' => null],
            ['id' => $child->id, 'name' => 'Sensors', 'parent_id' => $parent->id],
        ];

        $query = Item::query()->where('location_id', $this->location->id);
        $result = $this->service->computeFilteredMetadata($query, $this->location, $categories);

        // Both parent and child should appear
        $categoryIds = array_column($result['categories'], 'id');
        $this->assertContains($parent->id, $categoryIds);
        $this->assertContains($child->id, $categoryIds);
    }

    public function test_category_ancestor_expansion_grandparent_included(): void
    {
        $grandparent = Category::create([
            'location_id' => $this->location->id,
            'name' => 'Root',
        ]);
        $parent = Category::create([
            'location_id' => $this->location->id,
            'parent_id' => $grandparent->id,
            'name' => 'Mid',
        ]);
        $child = Category::create([
            'location_id' => $this->location->id,
            'parent_id' => $parent->id,
            'name' => 'Leaf',
        ]);

        $item = Item::factory()->create(['location_id' => $this->location->id]);
        $item->categories()->attach($child->id);

        $categories = [
            ['id' => $grandparent->id, 'name' => 'Root', 'parent_id' => null],
            ['id' => $parent->id, 'name' => 'Mid', 'parent_id' => $grandparent->id],
            ['id' => $child->id, 'name' => 'Leaf', 'parent_id' => $parent->id],
        ];

        $query = Item::query()->where('location_id', $this->location->id);
        $result = $this->service->computeFilteredMetadata($query, $this->location, $categories);

        $categoryIds = array_column($result['categories'], 'id');
        $this->assertContains($grandparent->id, $categoryIds);
        $this->assertContains($parent->id, $categoryIds);
        $this->assertContains($child->id, $categoryIds);
    }

    public function test_accepts_collection_for_categories_parameter(): void
    {
        $category = Category::create([
            'location_id' => $this->location->id,
            'name' => 'Tools',
        ]);

        $item = Item::factory()->create(['location_id' => $this->location->id]);
        $item->categories()->attach($category->id);

        // Pass as Collection instead of array
        $categories = collect([
            ['id' => $category->id, 'name' => 'Tools', 'parent_id' => null],
        ]);

        $query = Item::query()->where('location_id', $this->location->id);
        $result = $this->service->computeFilteredMetadata($query, $this->location, $categories);

        $this->assertCount(1, $result['categories']);
    }

    // ---------------------------------------------------------------
    // Vendors
    // ---------------------------------------------------------------

    public function test_vendor_list_matches_filtered_items(): void
    {
        $vendor = Vendor::factory()->create([
            'location_id' => $this->location->id,
            'name' => 'Acme Corp',
        ]);

        $item = Item::factory()->create(['location_id' => $this->location->id]);
        $item->vendors()->attach($vendor->id);

        $query = Item::query()->where('location_id', $this->location->id);
        $result = $this->service->computeFilteredMetadata($query, $this->location, []);

        $this->assertCount(1, $result['vendors']);
        $this->assertEquals($vendor->id, $result['vendors'][0]['id']);
        $this->assertEquals('Acme Corp', $result['vendors'][0]['name']);
    }

    public function test_vendors_are_unique_and_sorted_by_name(): void
    {
        $vendorB = Vendor::factory()->create([
            'location_id' => $this->location->id,
            'name' => 'Beta Supplies',
        ]);
        $vendorA = Vendor::factory()->create([
            'location_id' => $this->location->id,
            'name' => 'Alpha Inc',
        ]);

        $item1 = Item::factory()->create(['location_id' => $this->location->id]);
        $item2 = Item::factory()->create(['location_id' => $this->location->id]);
        $item1->vendors()->attach($vendorA->id);
        $item1->vendors()->attach($vendorB->id);
        $item2->vendors()->attach($vendorA->id); // duplicate vendor across items

        $query = Item::query()->where('location_id', $this->location->id);
        $result = $this->service->computeFilteredMetadata($query, $this->location, []);

        $this->assertCount(2, $result['vendors']);
        $this->assertEquals('Alpha Inc', $result['vendors'][0]['name']);
        $this->assertEquals('Beta Supplies', $result['vendors'][1]['name']);
    }

    // ---------------------------------------------------------------
    // Storage Locations
    // ---------------------------------------------------------------

    public function test_storage_location_ancestor_expansion(): void
    {
        $root = StorageLocation::create([
            'location_id' => $this->location->id,
            'name' => 'Warehouse',
            'sort_order' => 0,
        ]);
        $child = StorageLocation::create([
            'location_id' => $this->location->id,
            'parent_id' => $root->id,
            'name' => 'Shelf A',
            'sort_order' => 0,
        ]);

        $item = Item::factory()->create(['location_id' => $this->location->id]);
        $item->storageLocations()->attach($child->id);

        $query = Item::query()->where('location_id', $this->location->id);
        $result = $this->service->computeFilteredMetadata($query, $this->location, []);

        $this->assertNotNull($result['storageLocations']);
        // Root should be included because child has items
        $rootIds = array_column($result['storageLocations'], 'id');
        $this->assertContains($root->id, $rootIds);
        // Child should be in root's children
        $rootEntry = collect($result['storageLocations'])->firstWhere('id', $root->id);
        $this->assertArrayHasKey('children', $rootEntry);
        $childIds = array_column($rootEntry['children'], 'id');
        $this->assertContains($child->id, $childIds);
    }

    public function test_storage_locations_null_when_no_items_have_storage(): void
    {
        StorageLocation::create([
            'location_id' => $this->location->id,
            'name' => 'Empty Room',
            'sort_order' => 0,
        ]);

        Item::factory()->create(['location_id' => $this->location->id]);

        $query = Item::query()->where('location_id', $this->location->id);
        $result = $this->service->computeFilteredMetadata($query, $this->location, []);

        $this->assertNull($result['storageLocations']);
    }

    // ---------------------------------------------------------------
    // Custom Field Options — select
    // ---------------------------------------------------------------

    public function test_custom_field_options_for_select_type(): void
    {
        $category = Category::create([
            'location_id' => $this->location->id,
            'name' => 'Parts',
            'custom_fields' => [
                ['name' => 'Color', 'type' => 'select', 'options' => ['Red', 'Blue', 'Green']],
            ],
        ]);

        $item1 = Item::factory()->create([
            'location_id' => $this->location->id,
            'custom_field_values' => ['Color' => 'Red'],
        ]);
        $item2 = Item::factory()->create([
            'location_id' => $this->location->id,
            'custom_field_values' => ['Color' => 'Blue'],
        ]);

        $categories = [
            [
                'id' => $category->id,
                'name' => 'Parts',
                'parent_id' => null,
                'custom_fields' => [
                    ['name' => 'Color', 'type' => 'select', 'options' => ['Red', 'Blue', 'Green']],
                ],
            ],
        ];

        $query = Item::query()->where('location_id', $this->location->id);
        $result = $this->service->computeFilteredMetadata($query, $this->location, $categories);

        $this->assertArrayHasKey('Color', $result['customFieldOptions']);
        $this->assertContains('Red', $result['customFieldOptions']['Color']);
        $this->assertContains('Blue', $result['customFieldOptions']['Color']);
        // Green is not present in any item
        $this->assertNotContains('Green', $result['customFieldOptions']['Color']);
    }

    public function test_custom_field_select_ignores_empty_and_null_values(): void
    {
        $category = Category::create([
            'location_id' => $this->location->id,
            'name' => 'Parts',
            'custom_fields' => [
                ['name' => 'Size', 'type' => 'select', 'options' => ['S', 'M', 'L']],
            ],
        ]);

        Item::factory()->create([
            'location_id' => $this->location->id,
            'custom_field_values' => ['Size' => ''],
        ]);
        Item::factory()->create([
            'location_id' => $this->location->id,
            'custom_field_values' => ['Size' => null],
        ]);
        Item::factory()->create([
            'location_id' => $this->location->id,
            'custom_field_values' => ['Size' => 'M'],
        ]);

        $categories = [
            [
                'id' => $category->id,
                'name' => 'Parts',
                'parent_id' => null,
                'custom_fields' => [
                    ['name' => 'Size', 'type' => 'select', 'options' => ['S', 'M', 'L']],
                ],
            ],
        ];

        $query = Item::query()->where('location_id', $this->location->id);
        $result = $this->service->computeFilteredMetadata($query, $this->location, $categories);

        $this->assertCount(1, $result['customFieldOptions']['Size']);
        $this->assertEquals(['M'], $result['customFieldOptions']['Size']);
    }

    // ---------------------------------------------------------------
    // Custom Field Options — multiselect
    // ---------------------------------------------------------------

    public function test_custom_field_options_for_multiselect_type(): void
    {
        $category = Category::create([
            'location_id' => $this->location->id,
            'name' => 'Materials',
            'custom_fields' => [
                ['name' => 'Tags', 'type' => 'multiselect', 'options' => ['Fragile', 'Heavy', 'Hazardous']],
            ],
        ]);

        Item::factory()->create([
            'location_id' => $this->location->id,
            'custom_field_values' => ['Tags' => ['Fragile', 'Heavy']],
        ]);
        Item::factory()->create([
            'location_id' => $this->location->id,
            'custom_field_values' => ['Tags' => ['Heavy', 'Hazardous']],
        ]);

        $categories = [
            [
                'id' => $category->id,
                'name' => 'Materials',
                'parent_id' => null,
                'custom_fields' => [
                    ['name' => 'Tags', 'type' => 'multiselect', 'options' => ['Fragile', 'Heavy', 'Hazardous']],
                ],
            ],
        ];

        $query = Item::query()->where('location_id', $this->location->id);
        $result = $this->service->computeFilteredMetadata($query, $this->location, $categories);

        $this->assertArrayHasKey('Tags', $result['customFieldOptions']);
        $options = $result['customFieldOptions']['Tags'];
        $this->assertCount(3, $options);
        $this->assertContains('Fragile', $options);
        $this->assertContains('Heavy', $options);
        $this->assertContains('Hazardous', $options);
    }

    public function test_custom_field_multiselect_ignores_empty_values(): void
    {
        $category = Category::create([
            'location_id' => $this->location->id,
            'name' => 'Materials',
            'custom_fields' => [
                ['name' => 'Tags', 'type' => 'multiselect'],
            ],
        ]);

        Item::factory()->create([
            'location_id' => $this->location->id,
            'custom_field_values' => ['Tags' => ['Valid', '', null]],
        ]);

        $categories = [
            [
                'id' => $category->id,
                'name' => 'Materials',
                'parent_id' => null,
                'custom_fields' => [
                    ['name' => 'Tags', 'type' => 'multiselect'],
                ],
            ],
        ];

        $query = Item::query()->where('location_id', $this->location->id);
        $result = $this->service->computeFilteredMetadata($query, $this->location, $categories);

        $this->assertCount(1, $result['customFieldOptions']['Tags']);
        $this->assertEquals(['Valid'], $result['customFieldOptions']['Tags']);
    }

    // ---------------------------------------------------------------
    // Custom Field Options — number (with fraction parsing)
    // ---------------------------------------------------------------

    public function test_custom_field_options_for_number_type_with_fractions(): void
    {
        $category = Category::create([
            'location_id' => $this->location->id,
            'name' => 'Hardware',
            'custom_fields' => [
                ['name' => 'Diameter', 'type' => 'number'],
            ],
        ]);

        Item::factory()->create([
            'location_id' => $this->location->id,
            'custom_field_values' => ['Diameter' => '1/2'],
        ]);
        Item::factory()->create([
            'location_id' => $this->location->id,
            'custom_field_values' => ['Diameter' => '3/4'],
        ]);
        Item::factory()->create([
            'location_id' => $this->location->id,
            'custom_field_values' => ['Diameter' => '1-1/4'],
        ]);

        $categories = [
            [
                'id' => $category->id,
                'name' => 'Hardware',
                'parent_id' => null,
                'custom_fields' => [
                    ['name' => 'Diameter', 'type' => 'number'],
                ],
            ],
        ];

        $query = Item::query()->where('location_id', $this->location->id);
        $result = $this->service->computeFilteredMetadata($query, $this->location, $categories);

        $this->assertArrayHasKey('Diameter', $result['customFieldOptions']);
        $options = $result['customFieldOptions']['Diameter'];
        $this->assertCount(3, $options);
        // Should be sorted numerically: 1/2 (0.5), 3/4 (0.75), 1-1/4 (1.25)
        $this->assertEquals('1/2', $options[0]);
        $this->assertEquals('3/4', $options[1]);
        $this->assertEquals('1-1/4', $options[2]);
    }

    public function test_custom_field_number_type_with_numeric_values(): void
    {
        $category = Category::create([
            'location_id' => $this->location->id,
            'name' => 'Wire',
            'custom_fields' => [
                ['name' => 'Gauge', 'type' => 'number'],
            ],
        ]);

        Item::factory()->create([
            'location_id' => $this->location->id,
            'custom_field_values' => ['Gauge' => 14],
        ]);
        Item::factory()->create([
            'location_id' => $this->location->id,
            'custom_field_values' => ['Gauge' => 10],
        ]);
        Item::factory()->create([
            'location_id' => $this->location->id,
            'custom_field_values' => ['Gauge' => 12],
        ]);

        $categories = [
            [
                'id' => $category->id,
                'name' => 'Wire',
                'parent_id' => null,
                'custom_fields' => [
                    ['name' => 'Gauge', 'type' => 'number'],
                ],
            ],
        ];

        $query = Item::query()->where('location_id', $this->location->id);
        $result = $this->service->computeFilteredMetadata($query, $this->location, $categories);

        $options = $result['customFieldOptions']['Gauge'];
        $this->assertCount(3, $options);
        // Should be sorted numerically: 10, 12, 14
        $this->assertEquals('10', $options[0]);
        $this->assertEquals('12', $options[1]);
        $this->assertEquals('14', $options[2]);
    }

    // ---------------------------------------------------------------
    // Custom Field Options — text
    // ---------------------------------------------------------------

    public function test_custom_field_options_for_text_type(): void
    {
        $category = Category::create([
            'location_id' => $this->location->id,
            'name' => 'Lab',
            'custom_fields' => [
                ['name' => 'Manufacturer', 'type' => 'text'],
            ],
        ]);

        Item::factory()->create([
            'location_id' => $this->location->id,
            'custom_field_values' => ['Manufacturer' => 'Fluke'],
        ]);
        Item::factory()->create([
            'location_id' => $this->location->id,
            'custom_field_values' => ['Manufacturer' => 'Agilent'],
        ]);
        Item::factory()->create([
            'location_id' => $this->location->id,
            'custom_field_values' => ['Manufacturer' => 'Fluke'], // duplicate
        ]);

        $categories = [
            [
                'id' => $category->id,
                'name' => 'Lab',
                'parent_id' => null,
                'custom_fields' => [
                    ['name' => 'Manufacturer', 'type' => 'text'],
                ],
            ],
        ];

        $query = Item::query()->where('location_id', $this->location->id);
        $result = $this->service->computeFilteredMetadata($query, $this->location, $categories);

        $options = $result['customFieldOptions']['Manufacturer'];
        $this->assertCount(2, $options);
        // Sorted case-insensitively
        $this->assertEquals('Agilent', $options[0]);
        $this->assertEquals('Fluke', $options[1]);
    }

    public function test_custom_field_text_trims_whitespace(): void
    {
        $category = Category::create([
            'location_id' => $this->location->id,
            'name' => 'Lab',
            'custom_fields' => [
                ['name' => 'Note', 'type' => 'text'],
            ],
        ]);

        Item::factory()->create([
            'location_id' => $this->location->id,
            'custom_field_values' => ['Note' => '  padded  '],
        ]);
        Item::factory()->create([
            'location_id' => $this->location->id,
            'custom_field_values' => ['Note' => '   '], // whitespace only
        ]);

        $categories = [
            [
                'id' => $category->id,
                'name' => 'Lab',
                'parent_id' => null,
                'custom_fields' => [
                    ['name' => 'Note', 'type' => 'text'],
                ],
            ],
        ];

        $query = Item::query()->where('location_id', $this->location->id);
        $result = $this->service->computeFilteredMetadata($query, $this->location, $categories);

        $this->assertArrayHasKey('Note', $result['customFieldOptions']);
        $this->assertCount(1, $result['customFieldOptions']['Note']);
        $this->assertEquals('padded', $result['customFieldOptions']['Note'][0]);
    }

    // ---------------------------------------------------------------
    // Custom Field — field without items having values
    // ---------------------------------------------------------------

    public function test_custom_field_not_included_when_no_items_have_values(): void
    {
        $category = Category::create([
            'location_id' => $this->location->id,
            'name' => 'Parts',
            'custom_fields' => [
                ['name' => 'Weight', 'type' => 'number'],
            ],
        ]);

        Item::factory()->create([
            'location_id' => $this->location->id,
            'custom_field_values' => [],
        ]);

        $categories = [
            [
                'id' => $category->id,
                'name' => 'Parts',
                'parent_id' => null,
                'custom_fields' => [
                    ['name' => 'Weight', 'type' => 'number'],
                ],
            ],
        ];

        $query = Item::query()->where('location_id', $this->location->id);
        $result = $this->service->computeFilteredMetadata($query, $this->location, $categories);

        $this->assertArrayNotHasKey('Weight', $result['customFieldOptions']);
    }
}
