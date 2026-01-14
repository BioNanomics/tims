<?php

namespace Tests\Unit;

use App\Models\Category;
use App\Models\Location;
use App\Models\User;
use App\Services\ItemImportService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class ItemImportDebugTest extends TestCase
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

    public function test_debug_head_type_validation(): void
    {
        // Create category with Head Type select field exactly as you have it
        $category = Category::create([
            'location_id' => $this->location->id,
            'name' => 'Fasteners',
            'custom_fields' => [
                [
                    'name' => 'Head Type',
                    'type' => 'select',
                    'required' => false,
                    'options' => ['Flat', 'Button', 'Cap', 'Hex', 'Shaft End'],
                ],
            ],
        ]);

        // Test with exact value "Button"
        $rows = [
            ['Name' => 'Test Screw', 'Qty' => '10', 'Head Type' => 'Button', 'Categories' => 'Fasteners'],
        ];
        $mappings = [
            'Name' => 'name',
            'Qty' => 'quantity_on_hand',
            'Head Type' => 'custom:Head Type',
            'Categories' => 'categories',
        ];

        dump('Testing with exact value "Button"');
        $result = $this->service->validateData($rows, $mappings, $this->location);
        dump('Result:', $result);

        $this->assertEquals(1, $result['summary']['valid'], 'Exact match "Button" should be valid');
        $this->assertEquals(0, $result['summary']['invalid']);

        // Test with lowercase "button"
        $rows2 = [
            ['Name' => 'Test Screw 2', 'Qty' => '10', 'Head Type' => 'button', 'Categories' => 'Fasteners'],
        ];

        dump('Testing with lowercase "button"');
        $result2 = $this->service->validateData($rows2, $mappings, $this->location);
        dump('Result:', $result2);

        $this->assertEquals(1, $result2['summary']['valid'], 'Lowercase "button" should match "Button"');
        $this->assertEquals(0, $result2['summary']['invalid']);

        // Test with whitespace " Button "
        $rows3 = [
            ['Name' => 'Test Screw 3', 'Qty' => '10', 'Head Type' => ' Button ', 'Categories' => 'Fasteners'],
        ];

        dump('Testing with whitespace " Button "');
        $result3 = $this->service->validateData($rows3, $mappings, $this->location);
        dump('Result:', $result3);

        $this->assertEquals(1, $result3['summary']['valid'], 'Whitespace " Button " should match "Button"');
        $this->assertEquals(0, $result3['summary']['invalid']);
    }

    public function test_full_import_flow_with_select_field(): void
    {
        // Create category with Head Type select field
        $category = Category::create([
            'location_id' => $this->location->id,
            'name' => 'Fasteners',
            'custom_fields' => [
                [
                    'name' => 'Head Type',
                    'type' => 'select',
                    'required' => false,
                    'options' => ['Flat', 'Button', 'Cap', 'Hex', 'Shaft End'],
                ],
            ],
        ]);

        // Test data with lowercase value
        $rows = [
            ['Name' => 'Test Screw', 'Qty' => '10', 'Head Type' => 'button', 'Categories' => 'Fasteners'],
        ];
        $mappings = [
            'Name' => 'name',
            'Qty' => 'quantity_on_hand',
            'Head Type' => 'custom:Head Type',
            'Categories' => 'categories',
        ];

        // Step 1: Validate
        $validationResult = $this->service->validateData($rows, $mappings, $this->location);

        dump('Validation result:', $validationResult);

        $this->assertEquals(1, $validationResult['summary']['valid']);
        $this->assertEquals(0, $validationResult['summary']['invalid']);

        // Step 2: Execute import
        $importResult = $this->service->executeImport(
            $validationResult['valid_rows'],
            [],
            $this->location,
            $this->user
        );

        dump('Import result:', $importResult);

        $this->assertEquals(1, $importResult['created']);
        $this->assertEquals(0, $importResult['failed']);

        // Step 3: Verify the item was created with correct value
        $item = $this->location->items()->first();
        $this->assertNotNull($item);

        dump('Created item custom fields:', $item->custom_field_values);

        // The value should be normalized to "Button" (with capital B)
        $this->assertEquals('Button', $item->custom_field_values['Head Type']);
    }

    public function test_options_with_trailing_spaces_cause_validation_failure(): void
    {
        // This test reproduces the exact issue you're experiencing
        // Create category with options that have TRAILING SPACES (the bug)
        $category = Category::create([
            'location_id' => $this->location->id,
            'name' => 'Fasteners',
            'custom_fields' => [
                [
                    'name' => 'Head Type',
                    'type' => 'select',
                    'required' => false,
                    'options' => ['Flat ', 'Button ', 'Cap ', 'Hex ', 'Shaft End '], // TRAILING SPACES!
                ],
            ],
        ]);

        // Test data with correct value (no trailing space)
        $rows = [
            ['Name' => 'Test Screw', 'Qty' => '10', 'Head Type' => 'Button', 'Categories' => 'Fasteners'],
        ];
        $mappings = [
            'Name' => 'name',
            'Qty' => 'quantity_on_hand',
            'Head Type' => 'custom:Head Type',
            'Categories' => 'categories',
        ];

        dump('Testing with options that have trailing spaces');
        dump('Options in DB:', $category->custom_fields[0]['options']);
        dump('Value in CSV:', 'Button');

        $validationResult = $this->service->validateData($rows, $mappings, $this->location);

        dump('Validation result:', $validationResult);

        // This SHOULD FAIL because "Button" doesn't match "Button " (with trailing space)
        // But our case-insensitive validation should handle this!

        if ($validationResult['summary']['invalid'] > 0) {
            dump('VALIDATION FAILED (as expected with buggy data)');
            dump('Error:', $validationResult['invalid_rows'][0]['errors'][0]['message']);

            // This is the bug - the options have trailing spaces
            $this->fail('Options with trailing spaces cause validation to fail. Fix: trim the options in the database.');
        } else {
            dump('VALIDATION PASSED (our code handles trailing spaces!)');
            $this->assertEquals(1, $validationResult['summary']['valid']);
        }
    }
}

