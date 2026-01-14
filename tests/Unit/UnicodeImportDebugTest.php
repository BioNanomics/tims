<?php

namespace Tests\Unit;

use App\Models\Category;
use App\Models\Location;
use App\Models\User;
use App\Services\ItemImportService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class UnicodeImportDebugTest extends TestCase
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

    /**
     * Helper function to show detailed character analysis
     */
    protected function analyzeString(string $str, string $label): void
    {
        dump("=== {$label} ===");
        dump("String: '{$str}'");
        dump("Length: " . strlen($str));
        dump("Byte length: " . strlen($str));
        dump("Char count: " . mb_strlen($str, 'UTF-8'));
        
        // Show each character with its Unicode code point
        $chars = preg_split('//u', $str, -1, PREG_SPLIT_NO_EMPTY);
        foreach ($chars as $i => $char) {
            $ord = mb_ord($char, 'UTF-8');
            $hex = bin2hex($char);
            $name = $this->getUnicodeCharName($ord);
            dump("  [{$i}] '{$char}' U+{$this->toHex($ord)} (0x{$hex}) {$name}");
        }
        dump("");
    }

    protected function toHex(int $codePoint): string
    {
        return strtoupper(str_pad(dechex($codePoint), 4, '0', STR_PAD_LEFT));
    }

    protected function getUnicodeCharName(int $codePoint): string
    {
        $names = [
            0x0020 => 'SPACE',
            0x0022 => 'QUOTATION MARK (straight)',
            0x00A0 => 'NO-BREAK SPACE',
            0x2018 => 'LEFT SINGLE QUOTATION MARK (curly)',
            0x2019 => 'RIGHT SINGLE QUOTATION MARK (curly)',
            0x201C => 'LEFT DOUBLE QUOTATION MARK (curly)',
            0x201D => 'RIGHT DOUBLE QUOTATION MARK (curly)',
            0x2013 => 'EN DASH',
            0x2014 => 'EM DASH',
            0x002D => 'HYPHEN-MINUS',
            0x200B => 'ZERO WIDTH SPACE',
            0x200C => 'ZERO WIDTH NON-JOINER',
            0x200D => 'ZERO WIDTH JOINER',
            0xFEFF => 'ZERO WIDTH NO-BREAK SPACE (BOM)',
        ];

        return $names[$codePoint] ?? '';
    }

    public function test_dimensions_field_with_straight_quotes(): void
    {
        // Create category with Dimensions field using STRAIGHT quotes
        $category = Category::create([
            'location_id' => $this->location->id,
            'name' => 'Hardware',
            'custom_fields' => [
                [
                    'name' => 'Dimensions',
                    'type' => 'select',
                    'required' => false,
                    'options' => ['2" x 1" x 47"', '1" x 1" x 47"'], // Straight quotes
                ],
            ],
        ]);

        $dbOption = $category->custom_fields[0]['options'][0];
        $csvValue = '2" x 1" x 47"'; // Straight quotes

        $this->analyzeString($dbOption, 'Database Option');
        $this->analyzeString($csvValue, 'CSV Value');

        // Test validation
        $rows = [
            ['Name' => 'Test Item', 'Qty' => '10', 'Dimensions' => $csvValue, 'Categories' => 'Hardware'],
        ];
        $mappings = [
            'Name' => 'name',
            'Qty' => 'quantity_on_hand',
            'Dimensions' => 'custom:Dimensions',
            'Categories' => 'categories',
        ];

        $result = $this->service->validateData($rows, $mappings, $this->location);
        dump('Validation result:', $result);

        $this->assertEquals(1, $result['summary']['valid'], 'Straight quotes should match');
    }

    public function test_dimensions_field_with_curly_quotes_in_db(): void
    {
        // Create category with Dimensions field using ACTUAL CURLY quotes
        // Using Unicode characters: " (U+201C) and " (U+201D)
        $dbValue = "2" . chr(0xE2) . chr(0x80) . chr(0x9D) . " x 1" . chr(0xE2) . chr(0x80) . chr(0x9D) . " x 47" . chr(0xE2) . chr(0x80) . chr(0x9D);

        $category = Category::create([
            'location_id' => $this->location->id,
            'name' => 'Hardware',
            'custom_fields' => [
                [
                    'name' => 'Dimensions',
                    'type' => 'select',
                    'required' => false,
                    'options' => [$dbValue, '1" x 1" x 47"'],
                ],
            ],
        ]);

        $dbOption = $category->custom_fields[0]['options'][0];
        $csvValue = '2" x 1" x 47"'; // Straight quotes from CSV

        $this->analyzeString($dbOption, 'Database Option (curly quotes)');
        $this->analyzeString($csvValue, 'CSV Value (straight quotes)');

        // Test validation
        $rows = [
            ['Name' => 'Test Item', 'Qty' => '10', 'Dimensions' => $csvValue, 'Categories' => 'Hardware'],
        ];
        $mappings = [
            'Name' => 'name',
            'Qty' => 'quantity_on_hand',
            'Dimensions' => 'custom:Dimensions',
            'Categories' => 'categories',
        ];

        $result = $this->service->validateData($rows, $mappings, $this->location);
        dump('Validation result:', $result);

        // With Unicode normalization, this should now PASS
        if ($result['summary']['invalid'] > 0) {
            dump('VALIDATION FAILED - Unicode normalization not working');
            dump('Error:', $result['invalid_rows'][0]['errors'][0]['message'] ?? 'Unknown error');
            $this->fail('Unicode normalization should handle curly quotes');
        } else {
            dump('VALIDATION PASSED - Unicode normalization working!');
            $this->assertEquals(1, $result['summary']['valid'], 'Curly quotes should be normalized to straight quotes');
        }
    }

    public function test_dimensions_field_with_non_breaking_spaces(): void
    {
        // Create category with non-breaking spaces (U+00A0) instead of regular spaces
        $dbValue = "2\"" . chr(0xC2) . chr(0xA0) . "x" . chr(0xC2) . chr(0xA0) . "1\"" . chr(0xC2) . chr(0xA0) . "x" . chr(0xC2) . chr(0xA0) . "47\"";

        $category = Category::create([
            'location_id' => $this->location->id,
            'name' => 'Hardware',
            'custom_fields' => [
                [
                    'name' => 'Dimensions',
                    'type' => 'select',
                    'required' => false,
                    'options' => [$dbValue],
                ],
            ],
        ]);

        $dbOption = $category->custom_fields[0]['options'][0];
        $csvValue = '2" x 1" x 47"'; // Regular spaces from CSV

        $this->analyzeString($dbOption, 'Database Option (non-breaking spaces)');
        $this->analyzeString($csvValue, 'CSV Value (regular spaces)');

        // Test validation
        $rows = [
            ['Name' => 'Test Item', 'Qty' => '10', 'Dimensions' => $csvValue, 'Categories' => 'Hardware'],
        ];
        $mappings = [
            'Name' => 'name',
            'Qty' => 'quantity_on_hand',
            'Dimensions' => 'custom:Dimensions',
            'Categories' => 'categories',
        ];

        $result = $this->service->validateData($rows, $mappings, $this->location);
        dump('Validation result:', $result);

        // With Unicode normalization, this should now PASS
        if ($result['summary']['invalid'] > 0) {
            dump('VALIDATION FAILED - Unicode normalization not working');
            dump('Error:', $result['invalid_rows'][0]['errors'][0]['message'] ?? 'Unknown error');
            $this->fail('Unicode normalization should handle non-breaking spaces');
        } else {
            dump('VALIDATION PASSED - Unicode normalization working!');
            $this->assertEquals(1, $result['summary']['valid'], 'Non-breaking spaces should be normalized to regular spaces');
        }
    }
}

