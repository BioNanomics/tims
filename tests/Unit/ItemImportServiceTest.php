<?php

namespace Tests\Unit;

use App\Models\Category;
use App\Models\Item;
use App\Models\Location;
use App\Models\User;
use App\Services\ItemImportService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class ItemImportServiceTest extends TestCase
{
    use RefreshDatabase;

    protected ItemImportService $service;
    protected User $user;
    protected Location $location;

    protected function setUp(): void
    {
        parent::setUp();
        
        Storage::fake('local');
        
        $this->service = new ItemImportService();
        $this->user = User::factory()->create();
        $this->location = Location::factory()->create();
        $this->location->users()->attach($this->user->id, ['role' => 'admin']);
    }

    public function test_returns_importable_fields(): void
    {
        $fields = $this->service->getImportableFields($this->location);

        $this->assertArrayHasKey('name', $fields);
        $this->assertArrayHasKey('sku', $fields);
        $this->assertArrayHasKey('price', $fields);
        $this->assertArrayHasKey('quantity_on_hand', $fields);
        $this->assertArrayHasKey('restock_threshold', $fields);
        $this->assertArrayHasKey('consumable', $fields);
        $this->assertArrayHasKey('notes', $fields);
        $this->assertArrayHasKey('storage_location', $fields);

        $this->assertTrue($fields['name']['required']);
        $this->assertFalse($fields['quantity_on_hand']['required']); // Not required in UI (conditional validation in backend)
        $this->assertFalse($fields['sku']['required']);
    }

    public function test_includes_custom_field_headers_from_categories(): void
    {
        Category::create([
            'location_id' => $this->location->id,
            'name' => 'Electronics',
            'custom_fields' => [
                ['name' => 'Voltage', 'type' => 'number', 'required' => false],
                ['name' => 'Wattage', 'type' => 'number', 'required' => false],
            ],
        ]);

        $headers = $this->service->getCustomFieldHeaders($this->location);

        $this->assertContains('custom:Voltage', $headers);
        $this->assertContains('custom:Wattage', $headers);
    }

    public function test_generates_template_with_all_headers(): void
    {
        Category::create([
            'location_id' => $this->location->id,
            'name' => 'Tools',
            'custom_fields' => [
                ['name' => 'Brand', 'type' => 'text', 'required' => false],
            ],
        ]);

        $csv = $this->service->generateTemplate($this->location);

        $this->assertStringContainsString('name', $csv);
        $this->assertStringContainsString('sku', $csv);
        $this->assertStringContainsString('price', $csv);
        $this->assertStringContainsString('quantity_on_hand', $csv);
        $this->assertStringContainsString('custom:Brand', $csv);
    }

    public function test_parses_csv_file(): void
    {
        $csvContent = "name,sku,quantity_on_hand,price\n";
        $csvContent .= "Item 1,SKU-001,10,19.99\n";
        $csvContent .= "Item 2,SKU-002,20,29.99\n";
        
        Storage::disk('local')->put('imports/test.csv', $csvContent);

        $result = $this->service->parseFile('imports/test.csv', 'test.csv');

        $this->assertEquals(['name', 'sku', 'quantity_on_hand', 'price'], $result['headers']);
        $this->assertEquals(2, $result['total_rows']);
        $this->assertCount(2, $result['rows']);
        $this->assertEquals('Item 1', $result['rows'][0]['name']);
        $this->assertEquals('SKU-001', $result['rows'][0]['sku']);
    }

    public function test_throws_exception_for_unsupported_file_format(): void
    {
        Storage::disk('local')->put('imports/test.pdf', 'fake content');

        $this->expectException(\Exception::class);
        $this->expectExceptionMessage('Unsupported file format: pdf');

        $this->service->parseFile('imports/test.pdf', 'test.pdf');
    }

    public function test_get_sample_rows_limits_results(): void
    {
        $rows = [];
        for ($i = 1; $i <= 10; $i++) {
            $rows[] = ['name' => "Item $i"];
        }

        $sample = $this->service->getSampleRows($rows, 5);

        $this->assertCount(5, $sample);
        $this->assertEquals('Item 1', $sample[0]['name']);
        $this->assertEquals('Item 5', $sample[4]['name']);
    }

    public function test_csv_parsing_handles_empty_values(): void
    {
        $csvContent = "name,sku,quantity_on_hand,price\n";
        $csvContent .= "Item 1,,10,\n";

        Storage::disk('local')->put('imports/empty_values.csv', $csvContent);

        $result = $this->service->parseFile('imports/empty_values.csv', 'empty_values.csv');

        $this->assertEquals('Item 1', $result['rows'][0]['name']);
        $this->assertEquals('', $result['rows'][0]['sku']);
        $this->assertEquals('', $result['rows'][0]['price']);
    }

    // ========== Column Mapping Tests ==========

    public function test_auto_detects_exact_match_mappings(): void
    {
        $headers = ['name', 'sku', 'quantity_on_hand', 'price'];

        $mappings = $this->service->autoDetectMappings($headers, $this->location);

        $this->assertEquals('name', $mappings['name']);
        $this->assertEquals('sku', $mappings['sku']);
        $this->assertEquals('quantity_on_hand', $mappings['quantity_on_hand']);
        $this->assertEquals('price', $mappings['price']);
    }

    public function test_auto_detects_alias_mappings(): void
    {
        $headers = ['Product Name', 'Qty', 'Cost', 'Description'];

        $mappings = $this->service->autoDetectMappings($headers, $this->location);

        $this->assertEquals('name', $mappings['Product Name']);
        $this->assertEquals('quantity_on_hand', $mappings['Qty']);
        $this->assertEquals('cost', $mappings['Cost']);
        $this->assertEquals('notes', $mappings['Description']);
    }

    public function test_auto_detect_returns_null_for_unknown_headers(): void
    {
        $headers = ['name', 'unknown_field', 'random_column'];

        $mappings = $this->service->autoDetectMappings($headers, $this->location);

        $this->assertEquals('name', $mappings['name']);
        $this->assertNull($mappings['unknown_field']);
        $this->assertNull($mappings['random_column']);
    }

    public function test_auto_detects_custom_field_headers(): void
    {
        Category::create([
            'location_id' => $this->location->id,
            'name' => 'Electronics',
            'custom_fields' => [
                ['name' => 'Voltage', 'type' => 'number', 'required' => false],
            ],
        ]);

        $headers = ['name', 'quantity_on_hand', 'custom:Voltage'];

        $mappings = $this->service->autoDetectMappings($headers, $this->location);

        $this->assertEquals('name', $mappings['name']);
        $this->assertEquals('custom:Voltage', $mappings['custom:Voltage']);
    }

    public function test_validates_mappings_with_required_fields(): void
    {
        $mappings = [
            'Name' => 'name',
            'Qty' => 'quantity_on_hand',
            'Price' => 'price',
        ];

        $result = $this->service->validateMappings($mappings, $this->location);

        $this->assertTrue($result['valid']);
        $this->assertEmpty($result['errors']);
    }

    public function test_validates_mappings_fails_missing_required(): void
    {
        $mappings = [
            'SKU' => 'sku', // name and quantity_on_hand are missing
        ];

        $result = $this->service->validateMappings($mappings, $this->location);

        $this->assertFalse($result['valid']);
        $this->assertNotEmpty($result['errors']);
        $this->assertStringContainsString('Name', $result['errors'][0]);
    }

    public function test_validates_mappings_fails_duplicate_field(): void
    {
        $mappings = [
            'Name' => 'name',
            'Product' => 'name', // Duplicate
            'Qty' => 'quantity_on_hand',
        ];

        $result = $this->service->validateMappings($mappings, $this->location);

        $this->assertFalse($result['valid']);
        $this->assertStringContainsString('multiple columns', $result['errors'][0]);
    }

    public function test_validates_mappings_fails_invalid_field(): void
    {
        $mappings = [
            'Name' => 'name',
            'Qty' => 'quantity_on_hand',
            'Other' => 'invalid_field_name',
        ];

        $result = $this->service->validateMappings($mappings, $this->location);

        $this->assertFalse($result['valid']);
        $this->assertStringContainsString('Invalid database field', $result['errors'][0]);
    }

    public function test_get_suggested_mappings_returns_structure(): void
    {
        $headers = ['name', 'sku', 'unknown'];

        $suggestions = $this->service->getSuggestedMappings($headers, $this->location);

        $this->assertArrayHasKey('name', $suggestions);
        $this->assertArrayHasKey('suggested_field', $suggestions['name']);
        $this->assertArrayHasKey('confidence', $suggestions['name']);
        $this->assertArrayHasKey('available_fields', $suggestions['name']);

        $this->assertEquals('name', $suggestions['name']['suggested_field']);
        $this->assertEquals('high', $suggestions['name']['confidence']);
        $this->assertNull($suggestions['unknown']['suggested_field']);
        $this->assertEquals('none', $suggestions['unknown']['confidence']);
    }

    // ========== Data Validation Tests ==========

    public function test_validates_valid_data_rows(): void
    {
        $rows = [
            ['Name' => 'Item 1', 'Qty' => '10'],
            ['Name' => 'Item 2', 'Qty' => '5'],
        ];
        $mappings = [
            'Name' => 'name',
            'Qty' => 'quantity_on_hand',
        ];

        $result = $this->service->validateData($rows, $mappings, $this->location);

        $this->assertEquals(2, $result['summary']['valid']);
        $this->assertEquals(0, $result['summary']['invalid']);
        $this->assertCount(2, $result['valid_rows']);
        $this->assertEmpty($result['invalid_rows']);
    }

    public function test_validates_missing_required_name(): void
    {
        $rows = [
            ['Name' => '', 'Qty' => '10'], // Empty name
        ];
        $mappings = [
            'Name' => 'name',
            'Qty' => 'quantity_on_hand',
        ];

        $result = $this->service->validateData($rows, $mappings, $this->location);

        $this->assertEquals(0, $result['summary']['valid']);
        $this->assertEquals(1, $result['summary']['invalid']);
        $this->assertEquals('name', $result['invalid_rows'][0]['errors'][0]['field']);
        $this->assertStringContainsString('Name is required', $result['invalid_rows'][0]['errors'][0]['message']);
    }

    public function test_validates_missing_required_quantity(): void
    {
        $rows = [
            ['Name' => 'Item 1', 'Qty' => ''], // Empty quantity
        ];
        $mappings = [
            'Name' => 'name',
            'Qty' => 'quantity_on_hand',
        ];

        $result = $this->service->validateData($rows, $mappings, $this->location);

        $this->assertEquals(0, $result['summary']['valid']);
        $this->assertEquals(1, $result['summary']['invalid']);
        $this->assertEquals('quantity_on_hand', $result['invalid_rows'][0]['errors'][0]['field']);
        $this->assertStringContainsString('Quantity is required', $result['invalid_rows'][0]['errors'][0]['message']);
    }

    public function test_validates_invalid_quantity_type(): void
    {
        $rows = [
            ['Name' => 'Item 1', 'Qty' => 'abc'], // Non-numeric quantity
        ];
        $mappings = [
            'Name' => 'name',
            'Qty' => 'quantity_on_hand',
        ];

        $result = $this->service->validateData($rows, $mappings, $this->location);

        $this->assertEquals(0, $result['summary']['valid']);
        $this->assertEquals('quantity_on_hand', $result['invalid_rows'][0]['errors'][0]['field']);
        $this->assertStringContainsString('non-negative integer', $result['invalid_rows'][0]['errors'][0]['message']);
    }

    public function test_validates_negative_quantity(): void
    {
        $rows = [
            ['Name' => 'Item 1', 'Qty' => '-5'], // Negative quantity
        ];
        $mappings = [
            'Name' => 'name',
            'Qty' => 'quantity_on_hand',
        ];

        $result = $this->service->validateData($rows, $mappings, $this->location);

        $this->assertEquals(0, $result['summary']['valid']);
        $this->assertEquals('quantity_on_hand', $result['invalid_rows'][0]['errors'][0]['field']);
        $this->assertStringContainsString('non-negative integer', $result['invalid_rows'][0]['errors'][0]['message']);
    }

    public function test_validates_missing_quantity_for_new_item(): void
    {
        // New item without quantity should fail validation
        $rows = [
            ['Name' => 'New Item', 'SKU' => 'NEW-SKU-001', 'Price' => '19.99'],
        ];
        $mappings = [
            'Name' => 'name',
            'SKU' => 'sku',
            'Price' => 'price',
        ];

        $result = $this->service->validateData($rows, $mappings, $this->location);

        $this->assertEquals(0, $result['summary']['valid']);
        $this->assertEquals(1, $result['summary']['invalid']);
        $this->assertEquals('quantity_on_hand', $result['invalid_rows'][0]['errors'][0]['field']);
        $this->assertStringContainsString('Quantity is required for new items', $result['invalid_rows'][0]['errors'][0]['message']);
    }

    public function test_allows_missing_quantity_for_existing_item_update(): void
    {
        // Create an existing item
        $existingItem = Item::create([
            'location_id' => $this->location->id,
            'name' => 'Existing Widget',
            'sku' => 'WIDGET-001',
            'quantity_on_hand' => 50,
            'price' => 19.99,
        ]);

        // Update without quantity should pass validation
        $rows = [
            ['Name' => 'Existing Widget', 'SKU' => 'WIDGET-001', 'Price' => '24.99'],
        ];
        $mappings = [
            'Name' => 'name',
            'SKU' => 'sku',
            'Price' => 'price',
        ];

        $result = $this->service->validateData($rows, $mappings, $this->location);

        $this->assertEquals(1, $result['summary']['valid']);
        $this->assertEquals(0, $result['summary']['invalid']);
    }

    public function test_update_without_quantity_preserves_existing_quantity(): void
    {
        // Create an existing item
        $existingItem = Item::create([
            'location_id' => $this->location->id,
            'name' => 'Test Widget',
            'sku' => 'TEST-WIDGET-001',
            'quantity_on_hand' => 75,
            'price' => 29.99,
        ]);

        // Import update without quantity
        $validRows = [
            [
                'row_index' => 0,
                'original' => ['Name' => 'Test Widget', 'SKU' => 'TEST-WIDGET-001', 'Price' => '34.99'],
                'mapped' => [
                    'name' => 'Test Widget',
                    'sku' => 'TEST-WIDGET-001',
                    'price' => '34.99',
                    // Note: quantity_on_hand is intentionally omitted
                ],
            ],
        ];

        $results = $this->service->executeImport($validRows, [], $this->location, $this->user);

        $this->assertEquals(0, $results['created']);
        $this->assertEquals(1, $results['updated']);

        // Verify quantity was preserved
        $existingItem->refresh();
        $this->assertEquals(75, $existingItem->quantity_on_hand); // Should remain unchanged
        $this->assertEquals(34.99, $existingItem->price); // Should be updated
    }

    public function test_validates_invalid_price(): void
    {
        $rows = [
            ['Name' => 'Item 1', 'Qty' => '10', 'Price' => 'abc'],
        ];
        $mappings = [
            'Name' => 'name',
            'Qty' => 'quantity_on_hand',
            'Price' => 'price',
        ];

        $result = $this->service->validateData($rows, $mappings, $this->location);

        $this->assertEquals(0, $result['summary']['valid']);
        $this->assertEquals('price', $result['invalid_rows'][0]['errors'][0]['field']);
        $this->assertStringContainsString('non-negative number', $result['invalid_rows'][0]['errors'][0]['message']);
    }

    public function test_validates_price_with_currency_symbol(): void
    {
        $rows = [
            ['Name' => 'Item 1', 'Qty' => '10', 'Price' => '$19.99'],
        ];
        $mappings = [
            'Name' => 'name',
            'Qty' => 'quantity_on_hand',
            'Price' => 'price',
        ];

        $result = $this->service->validateData($rows, $mappings, $this->location);

        $this->assertEquals(1, $result['summary']['valid']);
        $this->assertEquals(0, $result['summary']['invalid']);
    }

    public function test_validates_duplicate_sku_in_file(): void
    {
        $rows = [
            ['Name' => 'Item 1', 'Qty' => '10', 'SKU' => 'SKU-001'],
            ['Name' => 'Item 2', 'Qty' => '5', 'SKU' => 'SKU-001'], // Duplicate
        ];
        $mappings = [
            'Name' => 'name',
            'Qty' => 'quantity_on_hand',
            'SKU' => 'sku',
        ];

        $result = $this->service->validateData($rows, $mappings, $this->location);

        $this->assertEquals(1, $result['summary']['valid']); // First row valid
        $this->assertEquals(1, $result['summary']['invalid']); // Second row invalid
        $this->assertEquals('sku', $result['invalid_rows'][0]['errors'][0]['field']);
        $this->assertStringContainsString('Duplicate SKU', $result['invalid_rows'][0]['errors'][0]['message']);
    }

    public function test_allows_sku_matching_existing_database_items(): void
    {
        // Create an existing item with a SKU in the location
        $this->location->items()->create([
            'name' => 'Existing Item',
            'sku' => 'EXISTING-SKU-001',
            'quantity_on_hand' => 10,
            'consumable' => false,
        ]);

        $rows = [
            ['Name' => 'New Item 1', 'Qty' => '10', 'SKU' => 'NEW-SKU-001'], // Valid - new SKU
            ['Name' => 'New Item 2', 'Qty' => '5', 'SKU' => 'EXISTING-SKU-001'], // Valid - duplicate SKUs now allowed
        ];
        $mappings = [
            'Name' => 'name',
            'Qty' => 'quantity_on_hand',
            'SKU' => 'sku',
        ];

        $result = $this->service->validateData($rows, $mappings, $this->location);

        $this->assertEquals(2, $result['summary']['valid']); // Both rows valid
        $this->assertEquals(0, $result['summary']['invalid']); // No invalid rows
    }

    public function test_allows_sku_matching_existing_items_case_insensitive(): void
    {
        // Create an existing item with a lowercase SKU
        $this->location->items()->create([
            'name' => 'Existing Item',
            'sku' => 'my-sku-001',
            'quantity_on_hand' => 10,
            'consumable' => false,
        ]);

        $rows = [
            ['Name' => 'New Item', 'Qty' => '10', 'SKU' => 'MY-SKU-001'], // Should pass - duplicate SKUs now allowed
        ];
        $mappings = [
            'Name' => 'name',
            'Qty' => 'quantity_on_hand',
            'SKU' => 'sku',
        ];

        $result = $this->service->validateData($rows, $mappings, $this->location);

        $this->assertEquals(1, $result['summary']['valid']);
        $this->assertEquals(0, $result['summary']['invalid']);
    }

    public function test_validates_name_length(): void
    {
        $rows = [
            ['Name' => str_repeat('a', 300), 'Qty' => '10'], // Too long
        ];
        $mappings = [
            'Name' => 'name',
            'Qty' => 'quantity_on_hand',
        ];

        $result = $this->service->validateData($rows, $mappings, $this->location);

        $this->assertEquals(0, $result['summary']['valid']);
        $this->assertEquals('name', $result['invalid_rows'][0]['errors'][0]['field']);
        $this->assertStringContainsString('255 characters', $result['invalid_rows'][0]['errors'][0]['message']);
    }

    public function test_validates_consumable_boolean(): void
    {
        $rows = [
            ['Name' => 'Item 1', 'Qty' => '10', 'Consumable' => 'yes'],
            ['Name' => 'Item 2', 'Qty' => '5', 'Consumable' => 'invalid'],
        ];
        $mappings = [
            'Name' => 'name',
            'Qty' => 'quantity_on_hand',
            'Consumable' => 'consumable',
        ];

        $result = $this->service->validateData($rows, $mappings, $this->location);

        $this->assertEquals(1, $result['summary']['valid']); // "yes" is valid
        $this->assertEquals(1, $result['summary']['invalid']); // "invalid" is not
        $this->assertEquals('consumable', $result['invalid_rows'][0]['errors'][0]['field']);
        $this->assertStringContainsString('true/false', $result['invalid_rows'][0]['errors'][0]['message']);
    }

    public function test_validates_required_custom_field_only_for_assigned_categories(): void
    {
        // Create two categories with different custom fields
        $categoryA = Category::create([
            'location_id' => $this->location->id,
            'name' => 'Electronics',
            'custom_fields' => [
                ['name' => 'Voltage', 'type' => 'text', 'required' => true],
            ],
        ]);

        $categoryB = Category::create([
            'location_id' => $this->location->id,
            'name' => 'Chemicals',
            'custom_fields' => [
                ['name' => 'CAS Number', 'type' => 'text', 'required' => true],
            ],
        ]);

        // Row 1: Assigned to Electronics, should require Voltage but not CAS Number
        // Row 2: Assigned to Chemicals, should require CAS Number but not Voltage
        // Row 3: No categories, should not require any custom fields
        $rows = [
            ['Name' => 'Resistor', 'Qty' => '10', 'Categories' => 'Electronics', 'custom:Voltage' => '', 'custom:CAS Number' => ''],
            ['Name' => 'Acetone', 'Qty' => '5', 'Categories' => 'Chemicals', 'custom:Voltage' => '', 'custom:CAS Number' => ''],
            ['Name' => 'Generic Item', 'Qty' => '3', 'Categories' => '', 'custom:Voltage' => '', 'custom:CAS Number' => ''],
        ];
        $mappings = [
            'Name' => 'name',
            'Qty' => 'quantity_on_hand',
            'Categories' => 'categories',
            'custom:Voltage' => 'custom:Voltage',
            'custom:CAS Number' => 'custom:CAS Number',
        ];

        $result = $this->service->validateData($rows, $mappings, $this->location);

        // Row 1 should fail (missing Voltage for Electronics)
        // Row 2 should fail (missing CAS Number for Chemicals)
        // Row 3 should pass (no categories, no required fields)
        $this->assertEquals(1, $result['summary']['valid']);
        $this->assertEquals(2, $result['summary']['invalid']);

        // Check that row 1 failed due to missing Voltage
        $row1Errors = collect($result['invalid_rows'])->firstWhere('row_index', 0);
        $this->assertNotNull($row1Errors);
        $voltageError = collect($row1Errors['errors'])->firstWhere('field', 'custom:Voltage');
        $this->assertNotNull($voltageError);
        $this->assertStringContainsString('required', $voltageError['message']);

        // Check that row 2 failed due to missing CAS Number
        $row2Errors = collect($result['invalid_rows'])->firstWhere('row_index', 1);
        $this->assertNotNull($row2Errors);
        $casError = collect($row2Errors['errors'])->firstWhere('field', 'custom:CAS Number');
        $this->assertNotNull($casError);
        $this->assertStringContainsString('required', $casError['message']);

        // Check that row 3 passed (no categories)
        $validRow = collect($result['valid_rows'])->firstWhere('row_index', 2);
        $this->assertNotNull($validRow);
    }

    public function test_validates_required_custom_field_passes_when_provided_for_assigned_category(): void
    {
        $category = Category::create([
            'location_id' => $this->location->id,
            'name' => 'Electronics',
            'custom_fields' => [
                ['name' => 'Voltage', 'type' => 'text', 'required' => true],
            ],
        ]);

        $rows = [
            ['Name' => 'Resistor', 'Qty' => '10', 'Categories' => 'Electronics', 'custom:Voltage' => '5V'],
        ];
        $mappings = [
            'Name' => 'name',
            'Qty' => 'quantity_on_hand',
            'Categories' => 'categories',
            'custom:Voltage' => 'custom:Voltage',
        ];

        $result = $this->service->validateData($rows, $mappings, $this->location);

        $this->assertEquals(1, $result['summary']['valid']);
        $this->assertEquals(0, $result['summary']['invalid']);
    }

    public function test_does_not_validate_required_custom_field_for_unassigned_category(): void
    {
        // Create two categories
        $categoryA = Category::create([
            'location_id' => $this->location->id,
            'name' => 'Electronics',
            'custom_fields' => [
                ['name' => 'Voltage', 'type' => 'text', 'required' => true],
            ],
        ]);

        $categoryB = Category::create([
            'location_id' => $this->location->id,
            'name' => 'Tools',
            'custom_fields' => [
                ['name' => 'Brand', 'type' => 'text', 'required' => false],
            ],
        ]);

        // Item assigned to Tools (not Electronics), so Voltage should NOT be required
        $rows = [
            ['Name' => 'Hammer', 'Qty' => '5', 'Categories' => 'Tools', 'custom:Voltage' => '', 'custom:Brand' => 'Stanley'],
        ];
        $mappings = [
            'Name' => 'name',
            'Qty' => 'quantity_on_hand',
            'Categories' => 'categories',
            'custom:Voltage' => 'custom:Voltage',
            'custom:Brand' => 'custom:Brand',
        ];

        $result = $this->service->validateData($rows, $mappings, $this->location);

        // Should pass because Voltage is not required for Tools category
        $this->assertEquals(1, $result['summary']['valid']);
        $this->assertEquals(0, $result['summary']['invalid']);
    }

    public function test_validates_required_custom_field_when_assigned_to_multiple_categories(): void
    {
        // Create two categories, one with required field
        $categoryA = Category::create([
            'location_id' => $this->location->id,
            'name' => 'Electronics',
            'custom_fields' => [
                ['name' => 'Voltage', 'type' => 'text', 'required' => true],
            ],
        ]);

        $categoryB = Category::create([
            'location_id' => $this->location->id,
            'name' => 'Lab Equipment',
            'custom_fields' => [
                ['name' => 'Voltage', 'type' => 'text', 'required' => false],
            ],
        ]);

        // Item assigned to both categories - Voltage should be required because Electronics requires it
        $rows = [
            ['Name' => 'Multimeter', 'Qty' => '2', 'Categories' => 'Electronics, Lab Equipment', 'custom:Voltage' => ''],
        ];
        $mappings = [
            'Name' => 'name',
            'Qty' => 'quantity_on_hand',
            'Categories' => 'categories',
            'custom:Voltage' => 'custom:Voltage',
        ];

        $result = $this->service->validateData($rows, $mappings, $this->location);

        // Should fail because Voltage is required in Electronics category
        $this->assertEquals(0, $result['summary']['valid']);
        $this->assertEquals(1, $result['summary']['invalid']);

        $voltageError = collect($result['invalid_rows'][0]['errors'])->firstWhere('field', 'custom:Voltage');
        $this->assertNotNull($voltageError);
        $this->assertStringContainsString('required', $voltageError['message']);
    }

    public function test_generates_error_report(): void
    {
        $invalidRows = [
            [
                'row_index' => 1,
                'original' => ['Name' => '', 'Qty' => '10'],
                'errors' => [['field' => 'name', 'message' => 'Name is required.']],
            ],
            [
                'row_index' => 3,
                'original' => ['Name' => 'Item', 'Qty' => 'abc'],
                'errors' => [['field' => 'quantity_on_hand', 'message' => 'Quantity must be a non-negative integer.']],
            ],
        ];
        $mappings = ['Name' => 'name', 'Qty' => 'quantity_on_hand'];

        $csv = $this->service->generateErrorReport($invalidRows, $mappings);

        $this->assertStringContainsString('Row Number', $csv);
        $this->assertStringContainsString('Field', $csv);
        $this->assertStringContainsString('Errors', $csv);
        $this->assertStringContainsString('Name is required', $csv);
        $this->assertStringContainsString('name', $csv); // Field name in CSV
    }

    public function test_parse_boolean_value(): void
    {
        $this->assertTrue($this->service->parseBooleanValue('yes'));
        $this->assertTrue($this->service->parseBooleanValue('true'));
        $this->assertTrue($this->service->parseBooleanValue('1'));
        $this->assertTrue($this->service->parseBooleanValue('Y'));
        $this->assertFalse($this->service->parseBooleanValue('no'));
        $this->assertFalse($this->service->parseBooleanValue('false'));
        $this->assertFalse($this->service->parseBooleanValue('0'));
        $this->assertFalse($this->service->parseBooleanValue(''));
    }

    public function test_parse_price_value(): void
    {
        $this->assertEquals(19.99, $this->service->parsePriceValue('$19.99'));
        $this->assertEquals(1000.00, $this->service->parsePriceValue('1,000.00'));
        $this->assertEquals(50.0, $this->service->parsePriceValue('50'));
        $this->assertNull($this->service->parsePriceValue(''));
        $this->assertNull($this->service->parsePriceValue(null));
    }

    // ========== Merge Detection Tests ==========

    public function test_finds_existing_item_by_exact_sku(): void
    {
        // Create an existing item
        $existingItem = Item::create([
            'location_id' => $this->location->id,
            'name' => 'Existing Item',
            'sku' => 'SKU-123',
            'quantity_on_hand' => 10,
        ]);

        $validRows = [
            [
                'row_index' => 0,
                'original' => ['Name' => 'New Name', 'SKU' => 'SKU-123', 'Qty' => '5'],
                'mapped' => ['name' => 'New Name', 'sku' => 'SKU-123', 'quantity_on_hand' => '5'],
            ],
        ];

        $preview = $this->service->generateImportPreview($validRows, $this->location);

        $this->assertEquals(0, $preview['summary']['creates']);
        $this->assertEquals(1, $preview['summary']['updates']);
        $this->assertEquals('sku', $preview['updates'][0]['match_type']);
        $this->assertEquals(1.0, $preview['updates'][0]['match_confidence']);
        $this->assertEquals($existingItem->id, $preview['updates'][0]['existing_item']->id);
    }

    public function test_finds_existing_item_by_exact_name(): void
    {
        $existingItem = Item::create([
            'location_id' => $this->location->id,
            'name' => 'Widget Pro',
            'quantity_on_hand' => 10,
        ]);

        $validRows = [
            [
                'row_index' => 0,
                'original' => ['Name' => 'Widget Pro', 'Qty' => '20'],
                'mapped' => ['name' => 'Widget Pro', 'quantity_on_hand' => '20'],
            ],
        ];

        $preview = $this->service->generateImportPreview($validRows, $this->location);

        $this->assertEquals(0, $preview['summary']['creates']);
        $this->assertEquals(1, $preview['summary']['updates']);
        $this->assertEquals('name_exact', $preview['updates'][0]['match_type']);
        $this->assertGreaterThanOrEqual(0.95, $preview['updates'][0]['match_confidence']);
    }

    public function test_finds_existing_item_by_fuzzy_name(): void
    {
        $existingItem = Item::create([
            'location_id' => $this->location->id,
            'name' => 'Industrial Widget Pro Max',
            'quantity_on_hand' => 10,
        ]);

        $validRows = [
            [
                'row_index' => 0,
                'original' => ['Name' => 'Industrial Widget Pro Max', 'Qty' => '15'],
                'mapped' => ['name' => 'industrial widget pro max', 'quantity_on_hand' => '15'], // lowercase
            ],
        ];

        $preview = $this->service->generateImportPreview($validRows, $this->location);

        $this->assertEquals(0, $preview['summary']['creates']);
        $this->assertEquals(1, $preview['summary']['updates']);
    }

    public function test_creates_new_item_when_no_match(): void
    {
        Item::create([
            'location_id' => $this->location->id,
            'name' => 'Existing Item',
            'quantity_on_hand' => 10,
        ]);

        $validRows = [
            [
                'row_index' => 0,
                'original' => ['Name' => 'Completely Different Item', 'Qty' => '5'],
                'mapped' => ['name' => 'Completely Different Item', 'quantity_on_hand' => '5'],
            ],
        ];

        $preview = $this->service->generateImportPreview($validRows, $this->location);

        $this->assertEquals(1, $preview['summary']['creates']);
        $this->assertEquals(0, $preview['summary']['updates']);
    }

    public function test_calculates_changes_for_update(): void
    {
        $existingItem = Item::create([
            'location_id' => $this->location->id,
            'name' => 'Widget',
            'sku' => 'SKU-001',
            'quantity_on_hand' => 10,
            'price' => 19.99,
        ]);

        $validRows = [
            [
                'row_index' => 0,
                'original' => ['Name' => 'Widget', 'SKU' => 'SKU-001', 'Qty' => '25', 'Price' => '24.99'],
                'mapped' => [
                    'name' => 'Widget',
                    'sku' => 'SKU-001',
                    'quantity_on_hand' => '25',
                    'price' => '24.99',
                ],
            ],
        ];

        $preview = $this->service->generateImportPreview($validRows, $this->location);

        $this->assertEquals(1, $preview['summary']['updates']);
        $changes = $preview['updates'][0]['changes'];

        // Should have changes for quantity and price
        $changedFields = array_column($changes, 'field');
        $this->assertContains('quantity_on_hand', $changedFields);
        $this->assertContains('price', $changedFields);
        $this->assertNotContains('name', $changedFields); // Name unchanged
    }

    public function test_sku_match_takes_priority_over_name(): void
    {
        // Create item with SKU
        $itemWithSku = Item::create([
            'location_id' => $this->location->id,
            'name' => 'Different Name',
            'sku' => 'SKU-MATCH',
            'quantity_on_hand' => 10,
        ]);

        // Create item with matching name
        Item::create([
            'location_id' => $this->location->id,
            'name' => 'Target Item',
            'quantity_on_hand' => 5,
        ]);

        $validRows = [
            [
                'row_index' => 0,
                'original' => ['Name' => 'Target Item', 'SKU' => 'SKU-MATCH', 'Qty' => '15'],
                'mapped' => ['name' => 'Target Item', 'sku' => 'SKU-MATCH', 'quantity_on_hand' => '15'],
            ],
        ];

        $preview = $this->service->generateImportPreview($validRows, $this->location);

        // Should match by SKU, not name
        $this->assertEquals(1, $preview['summary']['updates']);
        $this->assertEquals('sku', $preview['updates'][0]['match_type']);
        $this->assertEquals($itemWithSku->id, $preview['updates'][0]['existing_item']->id);
    }

    public function test_mixed_creates_and_updates(): void
    {
        Item::create([
            'location_id' => $this->location->id,
            'name' => 'Existing Item',
            'sku' => 'SKU-001',
            'quantity_on_hand' => 10,
        ]);

        $validRows = [
            [
                'row_index' => 0,
                'original' => ['Name' => 'Existing Item', 'SKU' => 'SKU-001', 'Qty' => '20'],
                'mapped' => ['name' => 'Existing Item', 'sku' => 'SKU-001', 'quantity_on_hand' => '20'],
            ],
            [
                'row_index' => 1,
                'original' => ['Name' => 'Brand New Item', 'Qty' => '5'],
                'mapped' => ['name' => 'Brand New Item', 'quantity_on_hand' => '5'],
            ],
        ];

        $preview = $this->service->generateImportPreview($validRows, $this->location);

        $this->assertEquals(2, $preview['summary']['total']);
        $this->assertEquals(1, $preview['summary']['creates']);
        $this->assertEquals(1, $preview['summary']['updates']);
    }

    // ========== Import Execution Tests ==========

    public function test_creates_new_item_on_import(): void
    {
        $validRows = [
            [
                'row_index' => 0,
                'original' => ['Name' => 'New Widget', 'Qty' => '15', 'Price' => '29.99'],
                'mapped' => [
                    'name' => 'New Widget',
                    'quantity_on_hand' => '15',
                    'price' => '29.99',
                ],
            ],
        ];

        $results = $this->service->executeImport($validRows, [], $this->location, $this->user);

        $this->assertEquals(1, $results['created']);
        $this->assertEquals(0, $results['updated']);
        $this->assertEquals(0, $results['failed']);

        // Verify item was created
        $item = Item::where('location_id', $this->location->id)
            ->where('name', 'New Widget')
            ->first();

        $this->assertNotNull($item);
        $this->assertEquals(15, $item->quantity_on_hand);
        $this->assertEquals(29.99, $item->price);

        // Verify history was logged
        $history = \App\Models\ItemHistory::where('item_id', $item->id)->first();
        $this->assertNotNull($history);
        $this->assertEquals('imported', $history->event_type);
        $this->assertEquals('create', $history->metadata['action']);
    }

    public function test_updates_existing_item_on_import(): void
    {
        $existingItem = Item::create([
            'location_id' => $this->location->id,
            'name' => 'Existing Widget',
            'sku' => 'WIDGET-001',
            'quantity_on_hand' => 10,
            'price' => 19.99,
        ]);

        $validRows = [
            [
                'row_index' => 0,
                'original' => ['Name' => 'Existing Widget', 'SKU' => 'WIDGET-001', 'Qty' => '25', 'Price' => '24.99'],
                'mapped' => [
                    'name' => 'Existing Widget',
                    'sku' => 'WIDGET-001',
                    'quantity_on_hand' => '25',
                    'price' => '24.99',
                ],
            ],
        ];

        $results = $this->service->executeImport($validRows, [], $this->location, $this->user);

        $this->assertEquals(0, $results['created']);
        $this->assertEquals(1, $results['updated']);

        // Verify item was updated
        $existingItem->refresh();
        $this->assertEquals(25, $existingItem->quantity_on_hand);
        $this->assertEquals(24.99, $existingItem->price);

        // Verify history was logged with quantity change
        $history = \App\Models\ItemHistory::where('item_id', $existingItem->id)
            ->where('event_type', 'imported')
            ->first();
        $this->assertNotNull($history);
        $this->assertEquals('update', $history->metadata['action']);
        $this->assertEquals(15, $history->quantity_change); // 25 - 10
    }

    public function test_skips_item_when_merge_decision_is_skip(): void
    {
        $existingItem = Item::create([
            'location_id' => $this->location->id,
            'name' => 'Existing Widget',
            'sku' => 'WIDGET-001',
            'quantity_on_hand' => 10,
        ]);

        $validRows = [
            [
                'row_index' => 0,
                'original' => ['Name' => 'Existing Widget', 'SKU' => 'WIDGET-001', 'Qty' => '25'],
                'mapped' => [
                    'name' => 'Existing Widget',
                    'sku' => 'WIDGET-001',
                    'quantity_on_hand' => '25',
                ],
            ],
        ];

        $mergeDecisions = [0 => 'skip'];

        $results = $this->service->executeImport($validRows, $mergeDecisions, $this->location, $this->user);

        $this->assertEquals(0, $results['created']);
        $this->assertEquals(0, $results['updated']);
        $this->assertEquals(1, $results['skipped']);

        // Verify item was NOT updated
        $existingItem->refresh();
        $this->assertEquals(10, $existingItem->quantity_on_hand);
    }

    public function test_creates_new_when_merge_decision_is_create_new(): void
    {
        $existingItem = Item::create([
            'location_id' => $this->location->id,
            'name' => 'Existing Widget',
            'sku' => 'WIDGET-001',
            'quantity_on_hand' => 10,
        ]);

        $validRows = [
            [
                'row_index' => 0,
                'original' => ['Name' => 'Existing Widget', 'SKU' => 'WIDGET-001', 'Qty' => '25'],
                'mapped' => [
                    'name' => 'Existing Widget',
                    'sku' => 'WIDGET-001',
                    'quantity_on_hand' => '25',
                ],
            ],
        ];

        $mergeDecisions = [0 => 'create_new'];

        $results = $this->service->executeImport($validRows, $mergeDecisions, $this->location, $this->user);

        $this->assertEquals(1, $results['created']);
        $this->assertEquals(0, $results['updated']);

        // Verify we now have 2 items with the same name
        $items = Item::where('location_id', $this->location->id)
            ->where('name', 'Existing Widget')
            ->get();
        $this->assertCount(2, $items);
    }

    public function test_imports_custom_fields(): void
    {
        $validRows = [
            [
                'row_index' => 0,
                'original' => ['Name' => 'Custom Item', 'Qty' => '5', 'custom:Voltage' => '120V'],
                'mapped' => [
                    'name' => 'Custom Item',
                    'quantity_on_hand' => '5',
                    'custom:Voltage' => '120V',
                ],
            ],
        ];

        $results = $this->service->executeImport($validRows, [], $this->location, $this->user);

        $this->assertEquals(1, $results['created']);

        $item = Item::where('location_id', $this->location->id)
            ->where('name', 'Custom Item')
            ->first();

        $this->assertNotNull($item);
        $this->assertEquals(['Voltage' => '120V'], $item->custom_field_values);
    }

    public function test_imports_boolean_and_numeric_fields(): void
    {
        $validRows = [
            [
                'row_index' => 0,
                'original' => ['Name' => 'Test Item', 'Qty' => '10', 'Consumable' => 'yes', 'Restock' => '5'],
                'mapped' => [
                    'name' => 'Test Item',
                    'quantity_on_hand' => '10',
                    'consumable' => 'yes',
                    'restock_threshold' => '5',
                ],
            ],
        ];

        $results = $this->service->executeImport($validRows, [], $this->location, $this->user);

        $item = Item::where('name', 'Test Item')->first();

        $this->assertNotNull($item);
        $this->assertTrue($item->consumable);
        $this->assertEquals(5, $item->restock_threshold);
    }

    public function test_imports_custom_field_with_decimal_number(): void
    {
        // Create category with number-type custom field
        $category = Category::create([
            'location_id' => $this->location->id,
            'name' => 'Electronics',
            'custom_fields' => [
                ['name' => 'Voltage', 'type' => 'number', 'required' => false],
            ],
        ]);

        $validRows = [
            [
                'row_index' => 0,
                'original' => ['Name' => 'Power Supply', 'Qty' => '5', 'custom:Voltage' => '12.5'],
                'mapped' => [
                    'name' => 'Power Supply',
                    'quantity_on_hand' => '5',
                    'custom:Voltage' => '12.5',
                ],
            ],
        ];

        $results = $this->service->executeImport($validRows, [], $this->location, $this->user);

        $this->assertEquals(1, $results['created']);

        $item = Item::where('name', 'Power Supply')->first();
        $this->assertNotNull($item);
        $this->assertEquals(12.5, $item->custom_field_values['Voltage']);
    }

    public function test_imports_custom_field_with_simple_fraction(): void
    {
        // Create category with number-type custom field
        $category = Category::create([
            'location_id' => $this->location->id,
            'name' => 'Hardware',
            'custom_fields' => [
                ['name' => 'Diameter', 'type' => 'number', 'required' => false],
            ],
        ]);

        $validRows = [
            [
                'row_index' => 0,
                'original' => ['Name' => 'Bolt', 'Qty' => '100', 'custom:Diameter' => '3/4'],
                'mapped' => [
                    'name' => 'Bolt',
                    'quantity_on_hand' => '100',
                    'custom:Diameter' => '3/4',
                ],
            ],
        ];

        $results = $this->service->executeImport($validRows, [], $this->location, $this->user);

        $this->assertEquals(1, $results['created']);

        $item = Item::where('name', 'Bolt')->first();
        $this->assertNotNull($item);
        $this->assertEquals(0.75, $item->custom_field_values['Diameter']);
    }

    public function test_imports_custom_field_with_mixed_fraction(): void
    {
        // Create category with number-type custom field
        $category = Category::create([
            'location_id' => $this->location->id,
            'name' => 'Plumbing',
            'custom_fields' => [
                ['name' => 'Size', 'type' => 'number', 'required' => false],
            ],
        ]);

        $validRows = [
            [
                'row_index' => 0,
                'original' => ['Name' => 'Pipe', 'Qty' => '50', 'custom:Size' => '1-1/4'],
                'mapped' => [
                    'name' => 'Pipe',
                    'quantity_on_hand' => '50',
                    'custom:Size' => '1-1/4',
                ],
            ],
        ];

        $results = $this->service->executeImport($validRows, [], $this->location, $this->user);

        $this->assertEquals(1, $results['created']);

        $item = Item::where('name', 'Pipe')->first();
        $this->assertNotNull($item);
        $this->assertEquals(1.25, $item->custom_field_values['Size']);
    }

    public function test_validates_invalid_fraction_in_custom_field(): void
    {
        // Create category with number-type custom field
        $category = Category::create([
            'location_id' => $this->location->id,
            'name' => 'Tools',
            'custom_fields' => [
                ['name' => 'Weight', 'type' => 'number', 'required' => false],
            ],
        ]);

        $rows = [
            ['Name' => 'Hammer', 'Qty' => '10', 'custom:Weight' => 'not-a-number'],
        ];
        $mappings = [
            'Name' => 'name',
            'Qty' => 'quantity_on_hand',
            'custom:Weight' => 'custom:Weight',
        ];

        $result = $this->service->validateData($rows, $mappings, $this->location);

        $this->assertEquals(0, $result['summary']['valid']);
        $this->assertEquals(1, $result['summary']['invalid']);
        $this->assertStringContainsString('must be a number', $result['invalid_rows'][0]['errors'][0]['message']);
    }

    public function test_imports_multiple_items_with_mixed_number_formats(): void
    {
        // Create category with number-type custom field
        $category = Category::create([
            'location_id' => $this->location->id,
            'name' => 'Fasteners',
            'custom_fields' => [
                ['name' => 'Thread', 'type' => 'number', 'required' => false],
            ],
        ]);

        $validRows = [
            [
                'row_index' => 0,
                'original' => ['Name' => 'Screw A', 'Qty' => '100', 'custom:Thread' => '0.5'],
                'mapped' => [
                    'name' => 'Screw A',
                    'quantity_on_hand' => '100',
                    'custom:Thread' => '0.5',
                ],
            ],
            [
                'row_index' => 1,
                'original' => ['Name' => 'Screw B', 'Qty' => '200', 'custom:Thread' => '1/2'],
                'mapped' => [
                    'name' => 'Screw B',
                    'quantity_on_hand' => '200',
                    'custom:Thread' => '1/2',
                ],
            ],
            [
                'row_index' => 2,
                'original' => ['Name' => 'Screw C', 'Qty' => '150', 'custom:Thread' => '1-1/2'],
                'mapped' => [
                    'name' => 'Screw C',
                    'quantity_on_hand' => '150',
                    'custom:Thread' => '1-1/2',
                ],
            ],
        ];

        $results = $this->service->executeImport($validRows, [], $this->location, $this->user);

        $this->assertEquals(3, $results['created']);

        $screwA = Item::where('name', 'Screw A')->first();
        $screwB = Item::where('name', 'Screw B')->first();
        $screwC = Item::where('name', 'Screw C')->first();

        $this->assertEquals(0.5, $screwA->custom_field_values['Thread']);
        $this->assertEquals(0.5, $screwB->custom_field_values['Thread']);
        $this->assertEquals(1.5, $screwC->custom_field_values['Thread']);
    }

    public function test_mixed_import_results(): void
    {
        // Create existing item
        Item::create([
            'location_id' => $this->location->id,
            'name' => 'Existing Item',
            'sku' => 'SKU-001',
            'quantity_on_hand' => 10,
        ]);

        $validRows = [
            [
                'row_index' => 0,
                'original' => ['Name' => 'Existing Item', 'SKU' => 'SKU-001', 'Qty' => '20'],
                'mapped' => ['name' => 'Existing Item', 'sku' => 'SKU-001', 'quantity_on_hand' => '20'],
            ],
            [
                'row_index' => 1,
                'original' => ['Name' => 'New Item 1', 'Qty' => '5'],
                'mapped' => ['name' => 'New Item 1', 'quantity_on_hand' => '5'],
            ],
            [
                'row_index' => 2,
                'original' => ['Name' => 'New Item 2', 'Qty' => '3'],
                'mapped' => ['name' => 'New Item 2', 'quantity_on_hand' => '3'],
            ],
        ];

        $mergeDecisions = [0 => 'update'];

        $results = $this->service->executeImport($validRows, $mergeDecisions, $this->location, $this->user);

        $this->assertEquals(2, $results['created']);
        $this->assertEquals(1, $results['updated']);
        $this->assertEquals(0, $results['failed']);
    }

    // ========== Category Import Tests ==========

    public function test_validates_categories_field_with_valid_categories(): void
    {
        // Create categories for the location
        $category1 = Category::create([
            'location_id' => $this->location->id,
            'name' => 'Electronics',
            'sort_order' => 0,
        ]);
        $category2 = Category::create([
            'location_id' => $this->location->id,
            'name' => 'Lab Equipment',
            'sort_order' => 1,
        ]);

        $rows = [
            ['Name' => 'Item 1', 'Qty' => '10', 'Categories' => 'Electronics, Lab Equipment'],
        ];
        $mappings = [
            'Name' => 'name',
            'Qty' => 'quantity_on_hand',
            'Categories' => 'categories',
        ];

        $result = $this->service->validateData($rows, $mappings, $this->location);

        $this->assertEquals(1, $result['summary']['valid']);
        $this->assertEquals(0, $result['summary']['invalid']);
    }

    public function test_validates_categories_field_with_invalid_category(): void
    {
        // Create only one category
        Category::create([
            'location_id' => $this->location->id,
            'name' => 'Electronics',
            'sort_order' => 0,
        ]);

        $rows = [
            ['Name' => 'Item 1', 'Qty' => '10', 'Categories' => 'Electronics, NonExistent'],
        ];
        $mappings = [
            'Name' => 'name',
            'Qty' => 'quantity_on_hand',
            'Categories' => 'categories',
        ];

        $result = $this->service->validateData($rows, $mappings, $this->location);

        $this->assertEquals(0, $result['summary']['valid']);
        $this->assertEquals(1, $result['summary']['invalid']);
        $this->assertStringContainsString('NonExistent', $result['invalid_rows'][0]['errors'][0]['message']);
    }

    public function test_validates_categories_field_case_insensitive(): void
    {
        Category::create([
            'location_id' => $this->location->id,
            'name' => 'Electronics',
            'sort_order' => 0,
        ]);

        $rows = [
            ['Name' => 'Item 1', 'Qty' => '10', 'Categories' => 'electronics, ELECTRONICS'],
        ];
        $mappings = [
            'Name' => 'name',
            'Qty' => 'quantity_on_hand',
            'Categories' => 'categories',
        ];

        $result = $this->service->validateData($rows, $mappings, $this->location);

        $this->assertEquals(1, $result['summary']['valid']);
        $this->assertEquals(0, $result['summary']['invalid']);
    }

    public function test_validates_empty_categories_field(): void
    {
        $rows = [
            ['Name' => 'Item 1', 'Qty' => '10', 'Categories' => ''],
        ];
        $mappings = [
            'Name' => 'name',
            'Qty' => 'quantity_on_hand',
            'Categories' => 'categories',
        ];

        $result = $this->service->validateData($rows, $mappings, $this->location);

        $this->assertEquals(1, $result['summary']['valid']);
        $this->assertEquals(0, $result['summary']['invalid']);
    }

    public function test_imports_item_with_categories(): void
    {
        $category1 = Category::create([
            'location_id' => $this->location->id,
            'name' => 'Electronics',
            'sort_order' => 0,
        ]);
        $category2 = Category::create([
            'location_id' => $this->location->id,
            'name' => 'Lab Equipment',
            'sort_order' => 1,
        ]);

        $validRows = [
            [
                'row_index' => 0,
                'original' => ['Name' => 'Test Item', 'Qty' => '10', 'Categories' => 'Electronics, Lab Equipment'],
                'mapped' => [
                    'name' => 'Test Item',
                    'quantity_on_hand' => '10',
                    'categories' => 'Electronics, Lab Equipment',
                ],
            ],
        ];

        $results = $this->service->executeImport($validRows, [], $this->location, $this->user);

        $this->assertEquals(1, $results['created']);

        $item = Item::where('name', 'Test Item')->first();
        $this->assertNotNull($item);

        $categoryNames = $item->categories->pluck('name')->sort()->values()->toArray();
        $this->assertEquals(['Electronics', 'Lab Equipment'], $categoryNames);
    }

    public function test_imports_item_without_categories(): void
    {
        $validRows = [
            [
                'row_index' => 0,
                'original' => ['Name' => 'Test Item', 'Qty' => '10'],
                'mapped' => [
                    'name' => 'Test Item',
                    'quantity_on_hand' => '10',
                ],
            ],
        ];

        $results = $this->service->executeImport($validRows, [], $this->location, $this->user);

        $this->assertEquals(1, $results['created']);

        $item = Item::where('name', 'Test Item')->first();
        $this->assertNotNull($item);
        $this->assertCount(0, $item->categories);
    }

    public function test_updates_item_categories_on_import(): void
    {
        $category1 = Category::create([
            'location_id' => $this->location->id,
            'name' => 'Electronics',
            'sort_order' => 0,
        ]);
        $category2 = Category::create([
            'location_id' => $this->location->id,
            'name' => 'Lab Equipment',
            'sort_order' => 1,
        ]);
        $category3 = Category::create([
            'location_id' => $this->location->id,
            'name' => 'Safety',
            'sort_order' => 2,
        ]);

        $existingItem = Item::factory()->create([
            'location_id' => $this->location->id,
            'name' => 'Existing Item',
            'sku' => 'SKU-123',
            'quantity_on_hand' => 10,
        ]);
        $existingItem->categories()->attach([$category1->id]);

        $validRows = [
            [
                'row_index' => 0,
                'original' => ['Name' => 'Existing Item', 'SKU' => 'SKU-123', 'Qty' => '15', 'Categories' => 'Lab Equipment, Safety'],
                'mapped' => [
                    'name' => 'Existing Item',
                    'sku' => 'SKU-123',
                    'quantity_on_hand' => '15',
                    'categories' => 'Lab Equipment, Safety',
                ],
            ],
        ];

        $results = $this->service->executeImport($validRows, [], $this->location, $this->user);

        $this->assertEquals(0, $results['created']);
        $this->assertEquals(1, $results['updated']);

        $existingItem->refresh();
        $categoryNames = $existingItem->categories->pluck('name')->sort()->values()->toArray();
        $this->assertEquals(['Lab Equipment', 'Safety'], $categoryNames);
    }

    public function test_template_includes_categories_field(): void
    {
        $template = $this->service->generateTemplate($this->location);

        $this->assertStringContainsString('categories', $template);
        $this->assertStringContainsString('Electronics, Lab Equipment', $template);
    }

    public function test_auto_detects_category_column_aliases(): void
    {
        $fileHeaders = ['Name', 'Quantity', 'Category'];
        $mappings = $this->service->autoDetectMappings($fileHeaders, $this->location);

        $this->assertEquals('name', $mappings['Name']);
        $this->assertEquals('quantity_on_hand', $mappings['Quantity']);
        $this->assertEquals('categories', $mappings['Category']);
    }

    public function test_validates_select_field_with_exact_match(): void
    {
        $category = Category::create([
            'location_id' => $this->location->id,
            'name' => 'Clothing',
            'custom_fields' => [
                ['name' => 'Size', 'type' => 'select', 'required' => false, 'options' => ['Small', 'Medium', 'Large']],
            ],
        ]);

        $rows = [
            ['Name' => 'Test Item', 'Qty' => '10', 'Size' => 'Medium', 'Categories' => 'Clothing'],
        ];
        $mappings = [
            'Name' => 'name',
            'Qty' => 'quantity_on_hand',
            'Size' => 'custom:Size',
            'Categories' => 'categories',
        ];

        $result = $this->service->validateData($rows, $mappings, $this->location);

        $this->assertEquals(1, $result['summary']['valid']);
        $this->assertEquals(0, $result['summary']['invalid']);
    }

    public function test_validates_select_field_case_insensitive(): void
    {
        $category = Category::create([
            'location_id' => $this->location->id,
            'name' => 'Clothing',
            'custom_fields' => [
                ['name' => 'Size', 'type' => 'select', 'required' => false, 'options' => ['Small', 'Medium', 'Large']],
            ],
        ]);

        $rows = [
            ['Name' => 'Test Item', 'Qty' => '10', 'Size' => 'medium', 'Categories' => 'Clothing'],
        ];
        $mappings = [
            'Name' => 'name',
            'Qty' => 'quantity_on_hand',
            'Size' => 'custom:Size',
            'Categories' => 'categories',
        ];

        $result = $this->service->validateData($rows, $mappings, $this->location);

        $this->assertEquals(1, $result['summary']['valid']);
        $this->assertEquals(0, $result['summary']['invalid']);
    }

    public function test_validates_select_field_with_whitespace(): void
    {
        $category = Category::create([
            'location_id' => $this->location->id,
            'name' => 'Clothing',
            'custom_fields' => [
                ['name' => 'Size', 'type' => 'select', 'required' => false, 'options' => ['Small', 'Medium', 'Large']],
            ],
        ]);

        $rows = [
            ['Name' => 'Test Item', 'Qty' => '10', 'Size' => '  Medium  ', 'Categories' => 'Clothing'],
        ];
        $mappings = [
            'Name' => 'name',
            'Qty' => 'quantity_on_hand',
            'Size' => 'custom:Size',
            'Categories' => 'categories',
        ];

        $result = $this->service->validateData($rows, $mappings, $this->location);

        $this->assertEquals(1, $result['summary']['valid']);
        $this->assertEquals(0, $result['summary']['invalid']);
    }

    public function test_imports_select_field_normalized_case(): void
    {
        $category = Category::create([
            'location_id' => $this->location->id,
            'name' => 'Clothing',
            'custom_fields' => [
                ['name' => 'Size', 'type' => 'select', 'required' => false, 'options' => ['Small', 'Medium', 'Large']],
            ],
        ]);

        $validRows = [
            [
                'row_index' => 0,
                'original' => ['Name' => 'Test Item', 'Qty' => '10', 'Size' => 'medium', 'Categories' => 'Clothing'],
                'mapped' => ['name' => 'Test Item', 'quantity_on_hand' => '10', 'custom:Size' => 'medium', 'categories' => 'Clothing'],
            ],
        ];

        $results = $this->service->executeImport($validRows, [], $this->location, $this->user);

        $this->assertEquals(1, $results['created']);
        $item = Item::first();
        // Should be stored with correct case from options
        $this->assertEquals('Medium', $item->custom_field_values['Size']);
    }

    public function test_validates_multiselect_field_case_insensitive(): void
    {
        $category = Category::create([
            'location_id' => $this->location->id,
            'name' => 'Art Supplies',
            'custom_fields' => [
                ['name' => 'Colors', 'type' => 'multiselect', 'required' => false, 'options' => ['Red', 'Green', 'Blue']],
            ],
        ]);

        $rows = [
            ['Name' => 'Test Item', 'Qty' => '10', 'Colors' => 'red, BLUE', 'Categories' => 'Art Supplies'],
        ];
        $mappings = [
            'Name' => 'name',
            'Qty' => 'quantity_on_hand',
            'Colors' => 'custom:Colors',
            'Categories' => 'categories',
        ];

        $result = $this->service->validateData($rows, $mappings, $this->location);

        $this->assertEquals(1, $result['summary']['valid']);
        $this->assertEquals(0, $result['summary']['invalid']);
    }

    public function test_imports_multiselect_field_normalized_case(): void
    {
        $category = Category::create([
            'location_id' => $this->location->id,
            'name' => 'Art Supplies',
            'custom_fields' => [
                ['name' => 'Colors', 'type' => 'multiselect', 'required' => false, 'options' => ['Red', 'Green', 'Blue']],
            ],
        ]);

        $validRows = [
            [
                'row_index' => 0,
                'original' => ['Name' => 'Test Item', 'Qty' => '10', 'Colors' => 'red, BLUE', 'Categories' => 'Art Supplies'],
                'mapped' => ['name' => 'Test Item', 'quantity_on_hand' => '10', 'custom:Colors' => 'red, BLUE', 'categories' => 'Art Supplies'],
            ],
        ];

        $results = $this->service->executeImport($validRows, [], $this->location, $this->user);

        $this->assertEquals(1, $results['created']);
        $item = Item::first();
        // Should be stored as array with correct case from options (to match UI behavior)
        $this->assertIsArray($item->custom_field_values['Colors']);
        $this->assertEquals(['Red', 'Blue'], $item->custom_field_values['Colors']);
    }

    public function test_multiselect_values_are_stored_as_arrays_for_ui_compatibility(): void
    {
        $category = Category::create([
            'location_id' => $this->location->id,
            'name' => 'Electronics',
            'custom_fields' => [
                ['name' => 'Features', 'type' => 'multiselect', 'required' => false, 'options' => ['WiFi', 'Bluetooth', 'USB-C', 'HDMI']],
            ],
        ]);

        $validRows = [
            [
                'row_index' => 0,
                'original' => ['Name' => 'Laptop', 'Qty' => '5', 'Features' => 'WiFi, USB-C, HDMI', 'Categories' => 'Electronics'],
                'mapped' => ['name' => 'Laptop', 'quantity_on_hand' => '5', 'custom:Features' => 'WiFi, USB-C, HDMI', 'categories' => 'Electronics'],
            ],
        ];

        $results = $this->service->executeImport($validRows, [], $this->location, $this->user);

        $this->assertEquals(1, $results['created']);
        $item = Item::first();

        // Verify multiselect is stored as array (not comma-separated string)
        $this->assertIsArray($item->custom_field_values['Features']);
        $this->assertCount(3, $item->custom_field_values['Features']);
        $this->assertEquals(['WiFi', 'USB-C', 'HDMI'], $item->custom_field_values['Features']);

        // Verify the array can be used with in_array (as the UI component does)
        $this->assertTrue(in_array('WiFi', $item->custom_field_values['Features']));
        $this->assertTrue(in_array('USB-C', $item->custom_field_values['Features']));
        $this->assertFalse(in_array('Bluetooth', $item->custom_field_values['Features']));
    }

    public function test_preview_generation_with_existing_items_with_categories(): void
    {
        // Create categories
        $category1 = Category::create([
            'location_id' => $this->location->id,
            'name' => 'Electronics',
        ]);
        $category2 = Category::create([
            'location_id' => $this->location->id,
            'name' => 'Office Supplies',
        ]);

        // Create existing item with categories
        $existingItem = Item::create([
            'location_id' => $this->location->id,
            'name' => 'Laptop',
            'sku' => 'LAP-001',
            'quantity_on_hand' => 5,
            'price' => 999.99,
        ]);
        $existingItem->categories()->attach([$category1->id]);

        // Prepare import data that will match the existing item
        $validRows = [
            [
                'row_index' => 0,
                'original' => ['Name' => 'Laptop', 'SKU' => 'LAP-001', 'Qty' => '10', 'Price' => '1099.99', 'Categories' => 'Electronics, Office Supplies'],
                'mapped' => ['name' => 'Laptop', 'sku' => 'LAP-001', 'quantity_on_hand' => '10', 'price' => '1099.99', 'categories' => 'Electronics, Office Supplies'],
            ],
        ];

        // Generate preview
        $preview = $this->service->generateImportPreview($validRows, $this->location);

        // Verify preview structure
        $this->assertEquals(0, $preview['summary']['creates']);
        $this->assertEquals(1, $preview['summary']['updates']);
        $this->assertCount(1, $preview['updates']);

        // Verify match details
        $update = $preview['updates'][0];
        $this->assertEquals('sku', $update['match_type']);
        $this->assertEquals(1.0, $update['match_confidence']);
        $this->assertEquals($existingItem->id, $update['existing_item']->id);

        // Verify changes are calculated correctly
        $this->assertNotEmpty($update['changes']);

        // Check that quantity and price changes are detected
        $changeFields = array_column($update['changes'], 'field');
        $this->assertContains('quantity_on_hand', $changeFields);
        $this->assertContains('price', $changeFields);
        $this->assertContains('categories', $changeFields);

        // Verify category change details
        $categoryChange = collect($update['changes'])->firstWhere('field', 'categories');
        $this->assertNotNull($categoryChange);
        $this->assertEquals('Electronics', $categoryChange['old_value']);
        $this->assertEquals('Electronics, Office Supplies', $categoryChange['new_value']);
    }

    public function test_preview_generation_handles_items_without_categories(): void
    {
        // Create existing item WITHOUT categories
        $existingItem = Item::create([
            'location_id' => $this->location->id,
            'name' => 'Stapler',
            'sku' => 'STA-001',
            'quantity_on_hand' => 10,
        ]);

        // Prepare import data
        $validRows = [
            [
                'row_index' => 0,
                'original' => ['Name' => 'Stapler', 'SKU' => 'STA-001', 'Qty' => '15'],
                'mapped' => ['name' => 'Stapler', 'sku' => 'STA-001', 'quantity_on_hand' => '15'],
            ],
        ];

        // Generate preview - should not throw error even without categories
        $preview = $this->service->generateImportPreview($validRows, $this->location);

        // Verify preview works correctly
        $this->assertEquals(0, $preview['summary']['creates']);
        $this->assertEquals(1, $preview['summary']['updates']);

        $update = $preview['updates'][0];
        $this->assertEquals($existingItem->id, $update['existing_item']->id);

        // Should have quantity change but no category change
        $changeFields = array_column($update['changes'], 'field');
        $this->assertContains('quantity_on_hand', $changeFields);
        $this->assertNotContains('categories', $changeFields);
    }

    public function test_preview_generation_handles_multiselect_custom_fields(): void
    {
        // Create category with multiselect custom field
        $category = Category::create([
            'location_id' => $this->location->id,
            'name' => 'Electronics',
            'custom_fields' => [
                [
                    'name' => 'Features',
                    'type' => 'multiselect',
                    'required' => false,
                    'options' => ['WiFi', 'Bluetooth', 'USB-C', 'HDMI'],
                ],
            ],
        ]);

        // Create existing item with multiselect custom field values
        $existingItem = Item::create([
            'location_id' => $this->location->id,
            'name' => 'Laptop',
            'sku' => 'LAP-001',
            'quantity_on_hand' => 5,
            'custom_field_values' => [
                'Features' => ['WiFi', 'Bluetooth'],
            ],
        ]);
        $existingItem->categories()->attach([$category->id]);

        // Prepare import data with different multiselect values
        $validRows = [
            [
                'row_index' => 0,
                'original' => ['Name' => 'Laptop', 'SKU' => 'LAP-001', 'Qty' => '10', 'Features' => 'WiFi, USB-C'],
                'mapped' => [
                    'name' => 'Laptop',
                    'sku' => 'LAP-001',
                    'quantity_on_hand' => '10',
                    'custom:Features' => ['WiFi', 'USB-C'], // Array value for multiselect
                ],
            ],
        ];

        // Generate preview - should handle array values without "Array to string conversion" error
        $preview = $this->service->generateImportPreview($validRows, $this->location);

        // Verify preview works correctly
        $this->assertEquals(0, $preview['summary']['creates']);
        $this->assertEquals(1, $preview['summary']['updates']);

        $update = $preview['updates'][0];
        $this->assertEquals($existingItem->id, $update['existing_item']->id);

        // Verify custom field change is detected
        $changeFields = array_column($update['changes'], 'field');
        $this->assertContains('custom:Features', $changeFields);

        // Verify the change values are strings (not arrays)
        $featuresChange = collect($update['changes'])->firstWhere('field', 'custom:Features');
        $this->assertNotNull($featuresChange);
        $this->assertIsString($featuresChange['old_value']);
        $this->assertIsString($featuresChange['new_value']);
        $this->assertEquals('Bluetooth, WiFi', $featuresChange['old_value']); // Sorted alphabetically
        $this->assertEquals('USB-C, WiFi', $featuresChange['new_value']); // Sorted alphabetically
    }
}

