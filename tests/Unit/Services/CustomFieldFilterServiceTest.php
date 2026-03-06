<?php

namespace Tests\Unit\Services;

use App\Models\Category;
use App\Models\Item;
use App\Models\Location;
use App\Services\CustomFieldFilterService;
use App\Services\FilterMetadataService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class CustomFieldFilterServiceTest extends TestCase
{
    use RefreshDatabase;

    protected CustomFieldFilterService $service;
    protected Location $location;

    protected function setUp(): void
    {
        parent::setUp();
        $this->service = new CustomFieldFilterService();
        $this->location = Location::factory()->create();
    }

    // ---------------------------------------------------------------
    // parseFilters
    // ---------------------------------------------------------------

    public function test_parse_filters_decodes_json_string(): void
    {
        $json = json_encode(['Color' => 'Red']);
        $result = CustomFieldFilterService::parseFilters($json);

        $this->assertEquals(['Color' => 'Red'], $result);
    }

    public function test_parse_filters_passes_through_array(): void
    {
        $input = ['Color' => 'Red'];
        $result = CustomFieldFilterService::parseFilters($input);

        $this->assertEquals(['Color' => 'Red'], $result);
    }

    public function test_parse_filters_returns_empty_array_for_invalid_json(): void
    {
        $result = CustomFieldFilterService::parseFilters('not-json');

        $this->assertEquals([], $result);
    }

    public function test_parse_filters_returns_empty_array_for_null(): void
    {
        $result = CustomFieldFilterService::parseFilters(null);

        $this->assertEquals([], $result);
    }

    // ---------------------------------------------------------------
    // buildFieldTypesMap
    // ---------------------------------------------------------------

    public function test_build_field_types_map_from_categories(): void
    {
        $categories = [
            ['custom_fields' => [
                ['name' => 'Color', 'type' => 'select'],
                ['name' => 'Weight', 'type' => 'number'],
            ]],
            ['custom_fields' => [
                ['name' => 'Notes', 'type' => 'text'],
            ]],
        ];

        $result = CustomFieldFilterService::buildFieldTypesMap($categories);

        $this->assertEquals([
            'Color' => 'select',
            'Weight' => 'number',
            'Notes' => 'text',
        ], $result);
    }

    public function test_build_field_types_map_handles_empty_categories(): void
    {
        $result = CustomFieldFilterService::buildFieldTypesMap([]);

        $this->assertEquals([], $result);
    }

    // ---------------------------------------------------------------
    // apply — skips invalid field names (security check)
    // ---------------------------------------------------------------

    public function test_apply_skips_field_names_not_in_category_definitions(): void
    {
        $category = Category::create([
            'location_id' => $this->location->id,
            'name' => 'Parts',
            'custom_fields' => [
                ['name' => 'Color', 'type' => 'text'],
            ],
        ]);

        Item::factory()->create([
            'location_id' => $this->location->id,
            'custom_field_values' => ['Color' => 'Red'],
        ]);

        $categories = [
            ['custom_fields' => [['name' => 'Color', 'type' => 'text']]],
        ];

        $query = Item::query()->where('location_id', $this->location->id);
        $this->service->apply($query, ['InvalidField' => 'test'], $this->location, $categories);

        // Should not filter anything since the field name is invalid
        $this->assertEquals(1, $query->count());
    }

    // ---------------------------------------------------------------
    // apply — text search filter (partial match)
    // ---------------------------------------------------------------

    public function test_apply_text_search_filters_by_partial_match(): void
    {
        $category = Category::create([
            'location_id' => $this->location->id,
            'name' => 'Parts',
            'custom_fields' => [
                ['name' => 'Manufacturer', 'type' => 'text'],
            ],
        ]);

        Item::factory()->create([
            'location_id' => $this->location->id,
            'custom_field_values' => ['Manufacturer' => 'Fluke Electronics'],
        ]);
        Item::factory()->create([
            'location_id' => $this->location->id,
            'custom_field_values' => ['Manufacturer' => 'Agilent'],
        ]);

        $categories = [
            ['custom_fields' => [['name' => 'Manufacturer', 'type' => 'text']]],
        ];

        $query = Item::query()->where('location_id', $this->location->id);
        $this->service->apply($query, ['Manufacturer' => 'Fluke'], $this->location, $categories);

        $this->assertEquals(1, $query->count());
    }

    // ---------------------------------------------------------------
    // apply — boolean filter
    // ---------------------------------------------------------------

    public function test_apply_boolean_filter(): void
    {
        $category = Category::create([
            'location_id' => $this->location->id,
            'name' => 'Parts',
            'custom_fields' => [
                ['name' => 'Hazardous', 'type' => 'boolean'],
            ],
        ]);

        Item::factory()->create([
            'location_id' => $this->location->id,
            'custom_field_values' => ['Hazardous' => true],
        ]);
        Item::factory()->create([
            'location_id' => $this->location->id,
            'custom_field_values' => ['Hazardous' => false],
        ]);

        $categories = [
            ['custom_fields' => [['name' => 'Hazardous', 'type' => 'boolean']]],
        ];

        $query = Item::query()->where('location_id', $this->location->id);
        $this->service->apply($query, ['Hazardous' => 'true'], $this->location, $categories);

        $this->assertEquals(1, $query->count());
    }

    // ---------------------------------------------------------------
    // apply — number range filter
    // ---------------------------------------------------------------

    public function test_apply_number_range_filter(): void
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
            'custom_field_values' => ['Weight' => '5'],
        ]);
        Item::factory()->create([
            'location_id' => $this->location->id,
            'custom_field_values' => ['Weight' => '15'],
        ]);
        Item::factory()->create([
            'location_id' => $this->location->id,
            'custom_field_values' => ['Weight' => '25'],
        ]);

        $categories = [
            ['custom_fields' => [['name' => 'Weight', 'type' => 'number']]],
        ];

        $query = Item::query()->where('location_id', $this->location->id);
        $this->service->apply($query, ['Weight' => ['min' => '10', 'max' => '20']], $this->location, $categories);

        $this->assertEquals(1, $query->count());
    }

    public function test_apply_number_range_filter_with_fractions(): void
    {
        $category = Category::create([
            'location_id' => $this->location->id,
            'name' => 'Parts',
            'custom_fields' => [
                ['name' => 'Size', 'type' => 'number'],
            ],
        ]);

        Item::factory()->create([
            'location_id' => $this->location->id,
            'custom_field_values' => ['Size' => '1/4'],
        ]);
        Item::factory()->create([
            'location_id' => $this->location->id,
            'custom_field_values' => ['Size' => '3/4'],
        ]);
        Item::factory()->create([
            'location_id' => $this->location->id,
            'custom_field_values' => ['Size' => '1-1/2'],
        ]);

        $categories = [
            ['custom_fields' => [['name' => 'Size', 'type' => 'number']]],
        ];

        $query = Item::query()->where('location_id', $this->location->id);
        $this->service->apply($query, ['Size' => ['min' => '1/2', 'max' => '1']], $this->location, $categories);

        // Only 3/4 should match (0.5 <= 0.75 <= 1.0)
        $this->assertEquals(1, $query->count());
    }

    // ---------------------------------------------------------------
    // apply — date range filter
    // ---------------------------------------------------------------

    public function test_apply_date_range_filter(): void
    {
        $category = Category::create([
            'location_id' => $this->location->id,
            'name' => 'Parts',
            'custom_fields' => [
                ['name' => 'PurchaseDate', 'type' => 'date'],
            ],
        ]);

        Item::factory()->create([
            'location_id' => $this->location->id,
            'custom_field_values' => ['PurchaseDate' => '2024-01-15'],
        ]);
        Item::factory()->create([
            'location_id' => $this->location->id,
            'custom_field_values' => ['PurchaseDate' => '2024-06-15'],
        ]);
        Item::factory()->create([
            'location_id' => $this->location->id,
            'custom_field_values' => ['PurchaseDate' => '2024-12-15'],
        ]);

        $categories = [
            ['custom_fields' => [['name' => 'PurchaseDate', 'type' => 'date']]],
        ];

        $query = Item::query()->where('location_id', $this->location->id);
        $this->service->apply($query, ['PurchaseDate' => ['min' => '2024-03-01', 'max' => '2024-09-01']], $this->location, $categories);

        $this->assertEquals(1, $query->count());
    }

    // ---------------------------------------------------------------
    // apply — value list filter (number)
    // ---------------------------------------------------------------

    public function test_apply_number_value_list_filter(): void
    {
        $category = Category::create([
            'location_id' => $this->location->id,
            'name' => 'Parts',
            'custom_fields' => [
                ['name' => 'Gauge', 'type' => 'number'],
            ],
        ]);

        Item::factory()->create([
            'location_id' => $this->location->id,
            'custom_field_values' => ['Gauge' => '10'],
        ]);
        Item::factory()->create([
            'location_id' => $this->location->id,
            'custom_field_values' => ['Gauge' => '12'],
        ]);
        Item::factory()->create([
            'location_id' => $this->location->id,
            'custom_field_values' => ['Gauge' => '14'],
        ]);

        $categories = [
            ['custom_fields' => [['name' => 'Gauge', 'type' => 'number']]],
        ];

        $query = Item::query()->where('location_id', $this->location->id);
        $this->service->apply($query, ['Gauge' => ['values' => ['10', '14']]], $this->location, $categories);

        $this->assertEquals(2, $query->count());
    }

    // ---------------------------------------------------------------
    // apply — value list filter (non-number, multiselect)
    // ---------------------------------------------------------------

    public function test_apply_multiselect_value_list_filter(): void
    {
        $category = Category::create([
            'location_id' => $this->location->id,
            'name' => 'Parts',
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
            'custom_field_values' => ['Tags' => ['Hazardous']],
        ]);
        Item::factory()->create([
            'location_id' => $this->location->id,
            'custom_field_values' => ['Tags' => ['Heavy']],
        ]);

        $categories = [
            ['custom_fields' => [['name' => 'Tags', 'type' => 'multiselect']]],
        ];

        $query = Item::query()->where('location_id', $this->location->id);
        $this->service->apply($query, ['Tags' => ['values' => ['Fragile']]], $this->location, $categories);

        // Only the first item has "Fragile"
        $this->assertEquals(1, $query->count());
    }

    // ---------------------------------------------------------------
    // apply — empty filters do not filter
    // ---------------------------------------------------------------

    public function test_apply_with_empty_filter_value_does_not_filter(): void
    {
        Item::factory()->create([
            'location_id' => $this->location->id,
            'custom_field_values' => ['Color' => 'Red'],
        ]);

        $categories = [
            ['custom_fields' => [['name' => 'Color', 'type' => 'text']]],
        ];

        $query = Item::query()->where('location_id', $this->location->id);
        $this->service->apply($query, ['Color' => ''], $this->location, $categories);

        $this->assertEquals(1, $query->count());
    }

    // ---------------------------------------------------------------
    // buildCustomFieldDefinitions — basic structure
    // ---------------------------------------------------------------

    public function test_build_custom_field_definitions_returns_enriched_fields(): void
    {
        $filteredCategories = [
            [
                'custom_fields' => [
                    ['name' => 'Color', 'type' => 'select', 'options' => ['Red', 'Blue']],
                    ['name' => 'Weight', 'type' => 'number'],
                    ['name' => 'Notes', 'type' => 'text'],
                ],
            ],
        ];

        $customFieldOptions = [
            'Color' => ['Red', 'Blue'],
            'Weight' => ['10', '20'],
            'Notes' => ['note1', 'note2'],
        ];

        $metadataService = new FilterMetadataService();
        $result = $metadataService->buildCustomFieldDefinitions($filteredCategories, $customFieldOptions);

        $this->assertCount(3, $result);

        // Check Color has filtered_options
        $colorField = collect($result)->firstWhere('name', 'Color');
        $this->assertEquals(['Red', 'Blue'], $colorField['filtered_options']);

        // Check Weight has unique_values
        $weightField = collect($result)->firstWhere('name', 'Weight');
        $this->assertArrayHasKey('unique_values', $weightField);

        // Check Notes has filtered_text_values
        $notesField = collect($result)->firstWhere('name', 'Notes');
        $this->assertEquals(['note1', 'note2'], $notesField['filtered_text_values']);
    }

    // ---------------------------------------------------------------
    // buildCustomFieldDefinitions — merges options from multiple categories
    // ---------------------------------------------------------------

    public function test_build_custom_field_definitions_merges_options(): void
    {
        $filteredCategories = [
            [
                'custom_fields' => [
                    ['name' => 'Color', 'type' => 'select', 'options' => ['Red', 'Blue']],
                ],
            ],
            [
                'custom_fields' => [
                    ['name' => 'Color', 'type' => 'select', 'options' => ['Blue', 'Green']],
                ],
            ],
        ];

        $metadataService = new FilterMetadataService();
        $result = $metadataService->buildCustomFieldDefinitions($filteredCategories, []);

        $this->assertCount(1, $result);
        $colorField = $result[0];
        $this->assertContains('Red', $colorField['options']);
        $this->assertContains('Blue', $colorField['options']);
        $this->assertContains('Green', $colorField['options']);
    }

    // ---------------------------------------------------------------
    // buildCustomFieldDefinitions — respects maxUniqueValues
    // ---------------------------------------------------------------

    public function test_build_custom_field_definitions_respects_max_unique_values(): void
    {
        $filteredCategories = [
            [
                'custom_fields' => [
                    ['name' => 'Gauge', 'type' => 'number'],
                ],
            ],
        ];

        // Create more unique values than the max
        $values = array_map(fn($i) => (string) $i, range(1, 20));

        $metadataService = new FilterMetadataService();
        $result = $metadataService->buildCustomFieldDefinitions(
            $filteredCategories,
            ['Gauge' => $values],
            5 // maxUniqueValues = 5
        );

        // Should NOT have unique_values because 20 > 5
        $gaugeField = $result[0];
        $this->assertArrayNotHasKey('unique_values', $gaugeField);
    }

    public function test_build_custom_field_definitions_includes_unique_values_within_limit(): void
    {
        $filteredCategories = [
            [
                'custom_fields' => [
                    ['name' => 'Gauge', 'type' => 'number'],
                ],
            ],
        ];

        $metadataService = new FilterMetadataService();
        $result = $metadataService->buildCustomFieldDefinitions(
            $filteredCategories,
            ['Gauge' => ['10', '12', '14']],
            15
        );

        $gaugeField = $result[0];
        $this->assertArrayHasKey('unique_values', $gaugeField);
        $this->assertCount(3, $gaugeField['unique_values']);
        // Check sorted order
        $this->assertEquals(10, $gaugeField['unique_values'][0]['decimal']);
        $this->assertEquals(12, $gaugeField['unique_values'][1]['decimal']);
        $this->assertEquals(14, $gaugeField['unique_values'][2]['decimal']);
    }

    // ---------------------------------------------------------------
    // buildCustomFieldDefinitions — empty options
    // ---------------------------------------------------------------

    public function test_build_custom_field_definitions_handles_empty_options(): void
    {
        $filteredCategories = [
            [
                'custom_fields' => [
                    ['name' => 'Color', 'type' => 'select', 'options' => ['Red']],
                    ['name' => 'Weight', 'type' => 'number'],
                    ['name' => 'Notes', 'type' => 'text'],
                ],
            ],
        ];

        $metadataService = new FilterMetadataService();
        $result = $metadataService->buildCustomFieldDefinitions($filteredCategories, []);

        $colorField = collect($result)->firstWhere('name', 'Color');
        $this->assertEquals([], $colorField['filtered_options']);

        $weightField = collect($result)->firstWhere('name', 'Weight');
        $this->assertEquals([], $weightField['unique_values']);

        $notesField = collect($result)->firstWhere('name', 'Notes');
        $this->assertEquals([], $notesField['filtered_text_values']);
    }
}
