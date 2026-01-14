<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\Item;
use App\Models\Location;
use App\Models\User;
use App\Services\ItemImportService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class MultiselectImportIntegrationTest extends TestCase
{
    use RefreshDatabase;

    protected Location $location;
    protected User $user;
    protected ItemImportService $service;

    protected function setUp(): void
    {
        parent::setUp();

        $this->user = User::factory()->create();
        $this->location = Location::factory()->create();
        $this->location->addUser($this->user, 'admin');
        $this->service = new ItemImportService();
    }

    public function test_multiselect_import_displays_correctly_in_ui(): void
    {
        // Create category with multiselect field
        $category = Category::create([
            'location_id' => $this->location->id,
            'name' => 'Electronics',
            'custom_fields' => [
                [
                    'name' => 'Features',
                    'type' => 'multiselect',
                    'required' => false,
                    'options' => ['WiFi', 'Bluetooth', 'USB-C', 'HDMI', 'Ethernet'],
                ],
            ],
        ]);

        // Import item with multiselect values
        $validRows = [
            [
                'row_index' => 0,
                'original' => [
                    'Name' => 'Smart TV',
                    'Qty' => '3',
                    'Features' => 'WiFi, HDMI, Ethernet',
                    'Categories' => 'Electronics',
                ],
                'mapped' => [
                    'name' => 'Smart TV',
                    'quantity_on_hand' => '3',
                    'custom:Features' => 'WiFi, HDMI, Ethernet',
                    'categories' => 'Electronics',
                ],
            ],
        ];

        $results = $this->service->executeImport($validRows, [], $this->location, $this->user);

        // Verify import succeeded
        $this->assertEquals(1, $results['created']);
        $this->assertEquals(0, $results['updated']);
        $this->assertEquals(0, $results['skipped']);

        $item = Item::first();

        // Verify data is stored as array (not string)
        $this->assertIsArray($item->custom_field_values['Features']);
        $this->assertEquals(['WiFi', 'HDMI', 'Ethernet'], $item->custom_field_values['Features']);

        // Verify the data structure matches what the UI expects
        // The CustomFieldInput.vue component checks: Array.isArray(modelValue) && modelValue.includes(option)
        $this->assertTrue(is_array($item->custom_field_values['Features']));
        $this->assertTrue(in_array('WiFi', $item->custom_field_values['Features']));
        $this->assertTrue(in_array('HDMI', $item->custom_field_values['Features']));
        $this->assertTrue(in_array('Ethernet', $item->custom_field_values['Features']));
        $this->assertFalse(in_array('Bluetooth', $item->custom_field_values['Features']));
        $this->assertFalse(in_array('USB-C', $item->custom_field_values['Features']));

        // Verify the Show page would display correctly
        // Show.vue uses: if (Array.isArray(value)) { return value.join(', ') || '—'; }
        $displayValue = is_array($item->custom_field_values['Features'])
            ? implode(', ', $item->custom_field_values['Features'])
            : $item->custom_field_values['Features'];
        $this->assertEquals('WiFi, HDMI, Ethernet', $displayValue);
    }

    public function test_multiselect_with_unicode_normalization(): void
    {
        // Create category with multiselect field containing special characters
        $category = Category::create([
            'location_id' => $this->location->id,
            'name' => 'Hardware',
            'custom_fields' => [
                [
                    'name' => 'Dimensions',
                    'type' => 'multiselect',
                    'required' => false,
                    'options' => ['2" x 1" x 47"', '1" x 1" x 47"', '3" x 2" x 60"'],
                ],
            ],
        ]);

        // Import with curly quotes (should be normalized)
        $validRows = [
            [
                'row_index' => 0,
                'original' => [
                    'Name' => 'Lumber Pack',
                    'Qty' => '50',
                    'Dimensions' => '2" x 1" x 47", 3" x 2" x 60"', // Curly quotes
                    'Categories' => 'Hardware',
                ],
                'mapped' => [
                    'name' => 'Lumber Pack',
                    'quantity_on_hand' => '50',
                    'custom:Dimensions' => '2" x 1" x 47", 3" x 2" x 60"',
                    'categories' => 'Hardware',
                ],
            ],
        ];

        $results = $this->service->executeImport($validRows, [], $this->location, $this->user);

        $this->assertEquals(1, $results['created']);
        $item = Item::first();

        // Verify Unicode normalization worked and values are stored as array
        $this->assertIsArray($item->custom_field_values['Dimensions']);
        $this->assertCount(2, $item->custom_field_values['Dimensions']);
        
        // Values should be normalized to straight quotes
        $this->assertEquals(['2" x 1" x 47"', '3" x 2" x 60"'], $item->custom_field_values['Dimensions']);
    }
}

