<?php

namespace Tests\Feature;

use App\Models\Item;
use App\Models\ItemImportSession;
use App\Models\Location;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx as XlsxWriter;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class ItemImportTest extends TestCase
{
    use RefreshDatabase;

    protected User $owner;
    protected User $member;
    protected Location $location;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('local');

        $this->owner = User::factory()->create();
        $this->member = User::factory()->create();
        $this->location = Location::factory()->create();

        // Owner has inventory management permissions
        $this->location->users()->attach($this->owner->id, ['role' => 'admin']);
        // Member does not have inventory management permissions
        $this->location->users()->attach($this->member->id, ['role' => 'member']);
    }

    public function test_member_cannot_upload_file(): void
    {
        $file = UploadedFile::fake()->createWithContent(
            'items.csv',
            "name,sku,quantity_on_hand\nTest Item,SKU-001,10"
        );

        $response = $this->actingAs($this->member)
            ->postJson(route('locations.items.import.upload', $this->location), [
                'file' => $file,
            ]);

        $response->assertForbidden();
    }

    public function test_member_cannot_download_template(): void
    {
        $response = $this->actingAs($this->member)
            ->get(route('locations.items.import.template', $this->location));

        $response->assertForbidden();
    }

    public function test_can_upload_csv_file(): void
    {
        $file = UploadedFile::fake()->createWithContent(
            'items.csv',
            "name,sku,quantity_on_hand\nTest Item,SKU-001,10"
        );

        $response = $this->actingAs($this->owner)
            ->postJson(route('locations.items.import.upload', $this->location), [
                'file' => $file,
            ]);

        $response->assertOk();
        $response->assertJsonStructure([
            'session' => ['id', 'file_name', 'file_size', 'status'],
            'message',
        ]);

        $this->assertDatabaseHas('item_import_sessions', [
            'location_id' => $this->location->id,
            'user_id' => $this->owner->id,
            'file_name' => 'items.csv',
            'status' => 'uploaded',
        ]);
    }

    public function test_cannot_upload_invalid_file_type(): void
    {
        $file = UploadedFile::fake()->create('document.pdf', 100);

        $response = $this->actingAs($this->owner)
            ->postJson(route('locations.items.import.upload', $this->location), [
                'file' => $file,
            ]);

        $response->assertUnprocessable();
        $response->assertJsonValidationErrors(['file']);
    }

    public function test_can_download_template(): void
    {
        $response = $this->actingAs($this->owner)
            ->get(route('locations.items.import.template', $this->location));

        $response->assertOk();
        $response->assertHeader('Content-Type', 'text/csv; charset=UTF-8');
        $response->assertHeader('Content-Disposition', 'attachment; filename=item-import-template.csv');
    }

    public function test_can_parse_uploaded_file(): void
    {
        // Create a session with a CSV file
        $csvContent = "name,sku,quantity_on_hand\nItem 1,SKU-001,10\nItem 2,SKU-002,20";
        Storage::disk('local')->put('imports/test.csv', $csvContent);

        $session = ItemImportSession::create([
            'location_id' => $this->location->id,
            'user_id' => $this->owner->id,
            'file_path' => 'imports/test.csv',
            'file_name' => 'test.csv',
            'file_size' => strlen($csvContent),
            'status' => ItemImportSession::STATUS_UPLOADED,
        ]);

        $response = $this->actingAs($this->owner)
            ->getJson(route('locations.items.import.parse', [$this->location, $session]));

        $response->assertOk();
        $response->assertJsonStructure([
            'headers',
            'sample_rows',
            'total_rows',
            'importable_fields',
        ]);

        $this->assertEquals(['name', 'sku', 'quantity_on_hand'], $response->json('headers'));
        $this->assertEquals(2, $response->json('total_rows'));
    }

    public function test_can_parse_xlsx_file(): void
    {
        $spreadsheet = new Spreadsheet;
        $spreadsheet->getActiveSheet()->fromArray([
            ['name', 'sku', 'quantity_on_hand'],
            ['Item 1', 'SKU-001', 10],
            ['Item 2', 'SKU-002', 20],
        ]);
        Storage::disk('local')->makeDirectory('imports');
        (new XlsxWriter($spreadsheet))->save(Storage::disk('local')->path('imports/test.xlsx'));

        $session = $this->createUploadedSession('imports/test.xlsx', 'test.xlsx');

        $response = $this->actingAs($this->owner)
            ->getJson(route('locations.items.import.parse', [$this->location, $session]));

        $response->assertOk();
        $this->assertEquals(['name', 'sku', 'quantity_on_hand'], $response->json('headers'));
        $this->assertEquals(2, $response->json('total_rows'));
    }

    /**
     * Files named .xlsx must be read as XLSX only, never by a reader PhpSpreadsheet
     * picks from the content (HTML, SpreadsheetML XML, SYLK, ...).
     */
    #[DataProvider('disguisedXlsxProvider')]
    public function test_rejects_xlsx_named_file_that_is_another_spreadsheet_format(string $content): void
    {
        Storage::disk('local')->put('imports/disguised.xlsx', $content);
        $session = $this->createUploadedSession('imports/disguised.xlsx', 'disguised.xlsx');

        $response = $this->actingAs($this->owner)
            ->getJson(route('locations.items.import.parse', [$this->location, $session]));

        $response->assertStatus(422);
        $response->assertJson(['message' => 'The file is not a valid .xlsx spreadsheet.']);
        $this->assertEquals(ItemImportSession::STATUS_FAILED, $session->fresh()->status);
    }

    /**
     * The upload's mimes check stops plain HTML/XML, but text followed by SpreadsheetML is
     * detected as text/plain, passes as "txt", and used to reach the XML reader (whose error
     * also showed the server's storage path).
     */
    public function test_uploaded_text_file_named_xlsx_does_not_reach_other_readers(): void
    {
        $content = str_repeat("Inventory notes for the season\n", 200)
            .'<?xml version="1.0"?><Workbook xmlns="urn:schemas-microsoft-com:office:spreadsheet" xmlns:ss="urn:schemas-microsoft-com:office:spreadsheet"><Worksheet ss:Name="Sheet1"><Table><Row><Cell><Data ss:Type="String">name</Data></Cell></Row></Table></Worksheet></Workbook>';
        $file = UploadedFile::fake()->createWithContent('inventory-notes.xlsx', $content);

        $upload = $this->actingAs($this->owner)
            ->postJson(route('locations.items.import.upload', $this->location), ['file' => $file]);
        $upload->assertOk();

        $session = ItemImportSession::where('location_id', $this->location->id)->latest('id')->firstOrFail();
        $response = $this->actingAs($this->owner)
            ->getJson(route('locations.items.import.parse', [$this->location, $session]));

        $response->assertStatus(422);
        $response->assertExactJson(['message' => 'The file is not a valid .xlsx spreadsheet.']);
    }

    public static function disguisedXlsxProvider(): array
    {
        return [
            'html table' => ['<html><body><table><tr><td>name</td><td>sku</td></tr><tr><td>Item 1</td><td>SKU-001</td></tr></table></body></html>'],
            'spreadsheetml 2003 xml' => ['<?xml version="1.0"?><Workbook xmlns="urn:schemas-microsoft-com:office:spreadsheet" xmlns:ss="urn:schemas-microsoft-com:office:spreadsheet"><Worksheet ss:Name="Sheet1"><Table><Row><Cell><Data ss:Type="String">name</Data></Cell><Cell><Data ss:Type="String">sku</Data></Cell></Row><Row><Cell><Data ss:Type="String">Item 1</Data></Cell><Cell><Data ss:Type="String">SKU-001</Data></Cell></Row></Table></Worksheet></Workbook>'],
        ];
    }

    protected function createUploadedSession(string $path, string $name): ItemImportSession
    {
        return ItemImportSession::create([
            'location_id' => $this->location->id,
            'user_id' => $this->owner->id,
            'file_path' => $path,
            'file_name' => $name,
            'file_size' => Storage::disk('local')->size($path),
            'status' => ItemImportSession::STATUS_UPLOADED,
        ]);
    }

    public function test_can_parse_file_with_special_characters(): void
    {
        // Create a CSV with special characters (accented characters, quotes, etc.)
        $csvContent = "name,sku,quantity_on_hand\n";
        $csvContent .= "Café Spécial,SKU-001,10\n";
        $csvContent .= "\"Item with \"\"quotes\"\"\",SKU-002,20\n";
        $csvContent .= "Naïve résumé,SKU-003,30";

        Storage::disk('local')->put('imports/test-special.csv', $csvContent);

        $session = ItemImportSession::create([
            'location_id' => $this->location->id,
            'user_id' => $this->owner->id,
            'file_path' => 'imports/test-special.csv',
            'file_name' => 'test-special.csv',
            'file_size' => strlen($csvContent),
            'status' => ItemImportSession::STATUS_UPLOADED,
        ]);

        $response = $this->actingAs($this->owner)
            ->getJson(route('locations.items.import.parse', [$this->location, $session]));

        $response->assertOk();
        $this->assertEquals(3, $response->json('total_rows'));

        // Verify the session was updated with parsed data
        $session->refresh();
        $this->assertEquals(ItemImportSession::STATUS_PARSED, $session->status);
        $this->assertNotNull($session->parsed_data);
        $this->assertIsArray($session->parsed_data);

        // Verify special characters are preserved
        $this->assertEquals('Café Spécial', $session->parsed_data[0]['name']);
        $this->assertEquals('Naïve résumé', $session->parsed_data[2]['name']);
    }

    public function test_can_parse_file_with_windows_1252_encoding(): void
    {
        // Create a CSV with Windows-1252 encoding (common in Excel exports)
        // This includes characters like smart quotes and em dashes
        $csvContent = "name,sku,quantity_on_hand\n";
        // Convert UTF-8 string to Windows-1252
        $line1 = mb_convert_encoding("Item – with em dash,SKU-001,10\n", 'Windows-1252', 'UTF-8');
        $line2 = mb_convert_encoding("Item's with smart quote,SKU-002,20", 'Windows-1252', 'UTF-8');

        $csvContentEncoded = $csvContent . $line1 . $line2;

        Storage::disk('local')->put('imports/test-win1252.csv', $csvContentEncoded);

        $session = ItemImportSession::create([
            'location_id' => $this->location->id,
            'user_id' => $this->owner->id,
            'file_path' => 'imports/test-win1252.csv',
            'file_name' => 'test-win1252.csv',
            'file_size' => strlen($csvContentEncoded),
            'status' => ItemImportSession::STATUS_UPLOADED,
        ]);

        $response = $this->actingAs($this->owner)
            ->getJson(route('locations.items.import.parse', [$this->location, $session]));

        $response->assertOk();
        $this->assertEquals(2, $response->json('total_rows'));

        // Verify the session was updated and data is JSON-encodable
        $session->refresh();
        $this->assertEquals(ItemImportSession::STATUS_PARSED, $session->status);
        $this->assertNotNull($session->parsed_data);

        // Verify the data can be JSON encoded (this would fail with malformed UTF-8)
        $jsonEncoded = json_encode($session->parsed_data);
        $this->assertNotFalse($jsonEncoded);
        $this->assertEquals(JSON_ERROR_NONE, json_last_error());
    }

    public function test_cannot_access_other_users_session(): void
    {
        $otherUser = User::factory()->create();
        $this->location->users()->attach($otherUser->id, ['role' => 'inventory_manager']);

        $session = ItemImportSession::create([
            'location_id' => $this->location->id,
            'user_id' => $otherUser->id,
            'file_path' => 'imports/test.csv',
            'file_name' => 'test.csv',
            'file_size' => 100,
            'status' => ItemImportSession::STATUS_UPLOADED,
        ]);

        $response = $this->actingAs($this->owner)
            ->getJson(route('locations.items.import.parse', [$this->location, $session]));

        $response->assertForbidden();
    }

    // ========== Column Mapping Tests ==========

    public function test_can_get_suggested_mappings(): void
    {
        $csvContent = "name,sku,quantity_on_hand\nItem 1,SKU-001,10";
        Storage::disk('local')->put('imports/test.csv', $csvContent);

        $session = ItemImportSession::create([
            'location_id' => $this->location->id,
            'user_id' => $this->owner->id,
            'file_path' => 'imports/test.csv',
            'file_name' => 'test.csv',
            'file_size' => strlen($csvContent),
            'status' => ItemImportSession::STATUS_PARSED,
            'parsed_data' => [
                ['name' => 'Item 1', 'sku' => 'SKU-001', 'quantity_on_hand' => '10'],
            ],
            'total_rows' => 1,
        ]);

        $response = $this->actingAs($this->owner)
            ->getJson(route('locations.items.import.suggested-mappings', [$this->location, $session]));

        $response->assertOk();
        $response->assertJsonStructure([
            'headers',
            'suggestions',
            'importable_fields',
        ]);
    }

    public function test_can_save_valid_mappings(): void
    {
        $session = ItemImportSession::create([
            'location_id' => $this->location->id,
            'user_id' => $this->owner->id,
            'file_path' => 'imports/test.csv',
            'file_name' => 'test.csv',
            'file_size' => 100,
            'status' => ItemImportSession::STATUS_PARSED,
            'parsed_data' => [
                ['Name' => 'Item 1', 'Qty' => '10'],
            ],
            'total_rows' => 1,
        ]);

        $response = $this->actingAs($this->owner)
            ->postJson(route('locations.items.import.mapping', [$this->location, $session]), [
                'mappings' => [
                    'Name' => 'name',
                    'Qty' => 'quantity_on_hand',
                ],
            ]);

        $response->assertOk();
        $response->assertJson(['valid' => true]);

        $session->refresh();
        $this->assertEquals(ItemImportSession::STATUS_MAPPED, $session->status);
        $this->assertEquals(['Name' => 'name', 'Qty' => 'quantity_on_hand'], $session->column_mappings);
    }

    public function test_can_save_mappings_with_unmapped_columns(): void
    {
        $session = ItemImportSession::create([
            'location_id' => $this->location->id,
            'user_id' => $this->owner->id,
            'file_path' => 'imports/test.csv',
            'file_name' => 'test.csv',
            'file_size' => 100,
            'status' => ItemImportSession::STATUS_PARSED,
            'parsed_data' => [
                ['Name' => 'Item 1', 'Qty' => '10', 'custom:Unknown Field' => 'value', 'Extra Column' => 'data'],
            ],
            'total_rows' => 1,
        ]);

        // Map only some columns, leave others unmapped (empty string or null)
        $response = $this->actingAs($this->owner)
            ->postJson(route('locations.items.import.mapping', [$this->location, $session]), [
                'mappings' => [
                    'Name' => 'name',
                    'Qty' => 'quantity_on_hand',
                    'custom:Unknown Field' => '', // Explicitly unmapped
                    'Extra Column' => null, // Explicitly unmapped
                ],
            ]);

        $response->assertOk();
        $response->assertJson(['valid' => true]);

        $session->refresh();
        $this->assertEquals(ItemImportSession::STATUS_MAPPED, $session->status);

        // Verify that unmapped columns are still saved in the mappings
        $this->assertEquals([
            'Name' => 'name',
            'Qty' => 'quantity_on_hand',
            'custom:Unknown Field' => '',
            'Extra Column' => null,
        ], $session->column_mappings);
    }

    public function test_cannot_save_mappings_missing_required_fields(): void
    {
        $session = ItemImportSession::create([
            'location_id' => $this->location->id,
            'user_id' => $this->owner->id,
            'file_path' => 'imports/test.csv',
            'file_name' => 'test.csv',
            'file_size' => 100,
            'status' => ItemImportSession::STATUS_PARSED,
            'parsed_data' => [['SKU' => 'SKU-001']],
            'total_rows' => 1,
        ]);

        $response = $this->actingAs($this->owner)
            ->postJson(route('locations.items.import.mapping', [$this->location, $session]), [
                'mappings' => [
                    'SKU' => 'sku', // Missing name and quantity_on_hand
                ],
            ]);

        $response->assertUnprocessable();
        $response->assertJson(['valid' => false]);
        $this->assertNotEmpty($response->json('errors'));
    }

    public function test_cannot_save_mappings_for_uploaded_session(): void
    {
        $session = ItemImportSession::create([
            'location_id' => $this->location->id,
            'user_id' => $this->owner->id,
            'file_path' => 'imports/test.csv',
            'file_name' => 'test.csv',
            'file_size' => 100,
            'status' => ItemImportSession::STATUS_UPLOADED, // Not parsed yet
        ]);

        $response = $this->actingAs($this->owner)
            ->postJson(route('locations.items.import.mapping', [$this->location, $session]), [
                'mappings' => [
                    'Name' => 'name',
                    'Qty' => 'quantity_on_hand',
                ],
            ]);

        $response->assertUnprocessable();
        $response->assertJsonFragment(['message' => 'Session must be parsed before mapping can be saved.']);
    }

    // ========== Data Validation Tests ==========

    public function test_can_validate_data(): void
    {
        $session = ItemImportSession::create([
            'location_id' => $this->location->id,
            'user_id' => $this->owner->id,
            'file_path' => 'imports/test.csv',
            'file_name' => 'test.csv',
            'file_size' => 100,
            'status' => ItemImportSession::STATUS_MAPPED,
            'parsed_data' => [
                ['Name' => 'Item 1', 'Qty' => '10'],
                ['Name' => 'Item 2', 'Qty' => '5'],
            ],
            'column_mappings' => [
                'Name' => 'name',
                'Qty' => 'quantity_on_hand',
            ],
            'total_rows' => 2,
        ]);

        $response = $this->actingAs($this->owner)
            ->getJson(route('locations.items.import.validate', [$this->location, $session]));

        $response->assertOk();
        $response->assertJsonStructure([
            'summary' => ['total', 'valid', 'invalid'],
            'valid_rows',
            'invalid_rows',
            'session',
        ]);
        $response->assertJson([
            'summary' => ['total' => 2, 'valid' => 2, 'invalid' => 0],
        ]);

        $session->refresh();
        $this->assertEquals(ItemImportSession::STATUS_VALIDATED, $session->status);
    }

    public function test_validation_returns_invalid_rows_with_errors(): void
    {
        $session = ItemImportSession::create([
            'location_id' => $this->location->id,
            'user_id' => $this->owner->id,
            'file_path' => 'imports/test.csv',
            'file_name' => 'test.csv',
            'file_size' => 100,
            'status' => ItemImportSession::STATUS_MAPPED,
            'parsed_data' => [
                ['Name' => '', 'Qty' => '10'], // Invalid - missing name
                ['Name' => 'Item 2', 'Qty' => 'abc'], // Invalid - non-numeric qty
            ],
            'column_mappings' => [
                'Name' => 'name',
                'Qty' => 'quantity_on_hand',
            ],
            'total_rows' => 2,
        ]);

        $response = $this->actingAs($this->owner)
            ->getJson(route('locations.items.import.validate', [$this->location, $session]));

        $response->assertOk();
        $response->assertJson([
            'summary' => ['total' => 2, 'valid' => 0, 'invalid' => 2],
        ]);
        $this->assertNotEmpty($response->json('invalid_rows'));
    }

    public function test_cannot_validate_without_mappings(): void
    {
        $session = ItemImportSession::create([
            'location_id' => $this->location->id,
            'user_id' => $this->owner->id,
            'file_path' => 'imports/test.csv',
            'file_name' => 'test.csv',
            'file_size' => 100,
            'status' => ItemImportSession::STATUS_PARSED, // Not mapped yet
            'parsed_data' => [['Name' => 'Item 1']],
            'total_rows' => 1,
        ]);

        $response = $this->actingAs($this->owner)
            ->getJson(route('locations.items.import.validate', [$this->location, $session]));

        $response->assertUnprocessable();
    }

    public function test_can_download_error_report(): void
    {
        $session = ItemImportSession::create([
            'location_id' => $this->location->id,
            'user_id' => $this->owner->id,
            'file_path' => 'imports/test.csv',
            'file_name' => 'test.csv',
            'file_size' => 100,
            'status' => ItemImportSession::STATUS_VALIDATED,
            'validation_results' => [
                'invalid_rows' => [
                    [
                        'row_index' => 0,
                        'original' => ['Name' => '', 'Qty' => '10'],
                        'errors' => ['Name is required.'],
                    ],
                ],
            ],
            'total_rows' => 1,
            'valid_rows' => 0,
            'invalid_rows' => 1,
        ]);

        $response = $this->actingAs($this->owner)
            ->get(route('locations.items.import.errors', [$this->location, $session]));

        $response->assertOk();
        $response->assertHeader('content-type', 'text/csv; charset=UTF-8');
        $this->assertStringContainsString('Name is required', $response->streamedContent());
    }

    public function test_can_cancel_import_session(): void
    {
        Storage::disk('local')->put('imports/test-cancel.csv', 'name,qty');

        $session = ItemImportSession::create([
            'location_id' => $this->location->id,
            'user_id' => $this->owner->id,
            'file_path' => 'imports/test-cancel.csv',
            'file_name' => 'test-cancel.csv',
            'file_size' => 100,
            'status' => ItemImportSession::STATUS_UPLOADED,
        ]);

        $response = $this->actingAs($this->owner)
            ->deleteJson(route('locations.items.import.destroy', [$this->location, $session]));

        $response->assertOk();
        $response->assertJson(['message' => 'Import session cancelled.']);

        $this->assertDatabaseMissing('item_import_sessions', ['id' => $session->id]);
        Storage::disk('local')->assertMissing('imports/test-cancel.csv');
    }

    // ========== Merge Detection / Preview Tests ==========

    public function test_can_preview_import_with_creates_only(): void
    {
        $session = ItemImportSession::create([
            'location_id' => $this->location->id,
            'user_id' => $this->owner->id,
            'file_path' => 'imports/test.csv',
            'file_name' => 'test.csv',
            'file_size' => 100,
            'status' => ItemImportSession::STATUS_VALIDATED,
            'validation_results' => [
                'valid_rows' => [
                    [
                        'row_index' => 0,
                        'original' => ['Name' => 'New Item', 'Qty' => '10'],
                        'mapped' => ['name' => 'New Item', 'quantity_on_hand' => '10'],
                    ],
                ],
            ],
            'total_rows' => 1,
            'valid_rows' => 1,
            'invalid_rows' => 0,
        ]);

        $response = $this->actingAs($this->owner)
            ->getJson(route('locations.items.import.preview', [$this->location, $session]));

        $response->assertOk();
        $response->assertJsonStructure([
            'summary' => ['total', 'creates', 'updates'],
            'creates',
            'updates',
            'session',
        ]);
        $response->assertJson([
            'summary' => ['total' => 1, 'creates' => 1, 'updates' => 0],
        ]);
    }

    public function test_can_preview_import_with_updates(): void
    {
        // Create existing item
        $existingItem = Item::create([
            'location_id' => $this->location->id,
            'name' => 'Existing Widget',
            'sku' => 'WIDGET-001',
            'quantity_on_hand' => 10,
        ]);

        $session = ItemImportSession::create([
            'location_id' => $this->location->id,
            'user_id' => $this->owner->id,
            'file_path' => 'imports/test.csv',
            'file_name' => 'test.csv',
            'file_size' => 100,
            'status' => ItemImportSession::STATUS_VALIDATED,
            'validation_results' => [
                'valid_rows' => [
                    [
                        'row_index' => 0,
                        'original' => ['Name' => 'Existing Widget', 'SKU' => 'WIDGET-001', 'Qty' => '25'],
                        'mapped' => ['name' => 'Existing Widget', 'sku' => 'WIDGET-001', 'quantity_on_hand' => '25'],
                    ],
                ],
            ],
            'total_rows' => 1,
            'valid_rows' => 1,
            'invalid_rows' => 0,
        ]);

        $response = $this->actingAs($this->owner)
            ->getJson(route('locations.items.import.preview', [$this->location, $session]));

        $response->assertOk();
        $response->assertJson([
            'summary' => ['total' => 1, 'creates' => 0, 'updates' => 1],
        ]);

        // Verify update includes the existing item info
        $updates = $response->json('updates');
        $this->assertCount(1, $updates);
        $this->assertEquals($existingItem->id, $updates[0]['existing_item']['id']);
        $this->assertEquals('sku', $updates[0]['match_type']);
    }

    public function test_cannot_preview_unvalidated_session(): void
    {
        $session = ItemImportSession::create([
            'location_id' => $this->location->id,
            'user_id' => $this->owner->id,
            'file_path' => 'imports/test.csv',
            'file_name' => 'test.csv',
            'file_size' => 100,
            'status' => ItemImportSession::STATUS_MAPPED, // Not validated
        ]);

        $response = $this->actingAs($this->owner)
            ->getJson(route('locations.items.import.preview', [$this->location, $session]));

        $response->assertUnprocessable();
        $response->assertJsonFragment(['message' => 'Data must be validated before previewing import.']);
    }

    // ========== Execute Import Tests ==========

    public function test_can_execute_import_with_creates(): void
    {
        $session = ItemImportSession::create([
            'location_id' => $this->location->id,
            'user_id' => $this->owner->id,
            'file_path' => 'imports/test.csv',
            'file_name' => 'test.csv',
            'file_size' => 100,
            'status' => ItemImportSession::STATUS_VALIDATED,
            'column_mappings' => ['Name' => 'name', 'Qty' => 'quantity_on_hand'],
            'validation_results' => [
                'valid_count' => 2,
                'invalid_count' => 0,
                'valid_rows' => [
                    [
                        'row_index' => 0,
                        'original' => ['Name' => 'Import Item 1', 'Qty' => '10'],
                        'mapped' => ['name' => 'Import Item 1', 'quantity_on_hand' => '10'],
                    ],
                    [
                        'row_index' => 1,
                        'original' => ['Name' => 'Import Item 2', 'Qty' => '20'],
                        'mapped' => ['name' => 'Import Item 2', 'quantity_on_hand' => '20'],
                    ],
                ],
                'invalid_rows' => [],
            ],
            'total_rows' => 2,
        ]);

        $response = $this->actingAs($this->owner)
            ->postJson(route('locations.items.import.execute', [$this->location, $session]), []);

        $response->assertOk();
        $response->assertJson([
            'success' => true,
            'results' => [
                'created' => 2,
                'updated' => 0,
                'skipped' => 0,
                'failed' => 0,
            ],
        ]);

        // Verify items were created
        $this->assertDatabaseHas('items', [
            'location_id' => $this->location->id,
            'name' => 'Import Item 1',
            'quantity_on_hand' => 10,
        ]);
        $this->assertDatabaseHas('items', [
            'location_id' => $this->location->id,
            'name' => 'Import Item 2',
            'quantity_on_hand' => 20,
        ]);

        // Verify session was marked as completed
        $session->refresh();
        $this->assertEquals(ItemImportSession::STATUS_COMPLETED, $session->status);
    }

    public function test_can_execute_import_with_updates(): void
    {
        // Create existing item
        $existingItem = Item::create([
            'location_id' => $this->location->id,
            'name' => 'Existing Item',
            'sku' => 'SKU-123',
            'quantity_on_hand' => 5,
        ]);

        $session = ItemImportSession::create([
            'location_id' => $this->location->id,
            'user_id' => $this->owner->id,
            'file_path' => 'imports/test.csv',
            'file_name' => 'test.csv',
            'file_size' => 100,
            'status' => ItemImportSession::STATUS_VALIDATED,
            'column_mappings' => ['Name' => 'name', 'SKU' => 'sku', 'Qty' => 'quantity_on_hand'],
            'validation_results' => [
                'valid_count' => 1,
                'invalid_count' => 0,
                'valid_rows' => [
                    [
                        'row_index' => 0,
                        'original' => ['Name' => 'Existing Item', 'SKU' => 'SKU-123', 'Qty' => '50'],
                        'mapped' => ['name' => 'Existing Item', 'sku' => 'SKU-123', 'quantity_on_hand' => '50'],
                    ],
                ],
                'invalid_rows' => [],
            ],
            'total_rows' => 1,
        ]);

        $response = $this->actingAs($this->owner)
            ->postJson(route('locations.items.import.execute', [$this->location, $session]), [
                'merge_decisions' => [0 => 'update'],
            ]);

        $response->assertOk();
        $response->assertJson([
            'results' => [
                'created' => 0,
                'updated' => 1,
            ],
        ]);

        // Verify item was updated
        $existingItem->refresh();
        $this->assertEquals(50, $existingItem->quantity_on_hand);
    }

    public function test_can_skip_item_on_import(): void
    {
        $existingItem = Item::create([
            'location_id' => $this->location->id,
            'name' => 'Existing Item',
            'sku' => 'SKU-123',
            'quantity_on_hand' => 5,
        ]);

        $session = ItemImportSession::create([
            'location_id' => $this->location->id,
            'user_id' => $this->owner->id,
            'file_path' => 'imports/test.csv',
            'file_name' => 'test.csv',
            'file_size' => 100,
            'status' => ItemImportSession::STATUS_VALIDATED,
            'column_mappings' => ['Name' => 'name', 'SKU' => 'sku', 'Qty' => 'quantity_on_hand'],
            'validation_results' => [
                'valid_count' => 1,
                'invalid_count' => 0,
                'valid_rows' => [
                    [
                        'row_index' => 0,
                        'original' => ['Name' => 'Existing Item', 'SKU' => 'SKU-123', 'Qty' => '50'],
                        'mapped' => ['name' => 'Existing Item', 'sku' => 'SKU-123', 'quantity_on_hand' => '50'],
                    ],
                ],
                'invalid_rows' => [],
            ],
            'total_rows' => 1,
        ]);

        $response = $this->actingAs($this->owner)
            ->postJson(route('locations.items.import.execute', [$this->location, $session]), [
                'merge_decisions' => [0 => 'skip'],
            ]);

        $response->assertOk();
        $response->assertJson([
            'results' => [
                'created' => 0,
                'updated' => 0,
                'skipped' => 1,
            ],
        ]);

        // Verify item was NOT updated
        $existingItem->refresh();
        $this->assertEquals(5, $existingItem->quantity_on_hand);
    }

    public function test_cannot_execute_unvalidated_session(): void
    {
        $session = ItemImportSession::create([
            'location_id' => $this->location->id,
            'user_id' => $this->owner->id,
            'file_path' => 'imports/test.csv',
            'file_name' => 'test.csv',
            'file_size' => 100,
            'status' => ItemImportSession::STATUS_MAPPED, // Not validated
        ]);

        $response = $this->actingAs($this->owner)
            ->postJson(route('locations.items.import.execute', [$this->location, $session]), []);

        $response->assertUnprocessable();
        $response->assertJsonFragment(['message' => 'Data must be validated before executing import.']);
    }

    public function test_member_cannot_execute_import(): void
    {
        $session = ItemImportSession::create([
            'location_id' => $this->location->id,
            'user_id' => $this->owner->id,
            'file_path' => 'imports/test.csv',
            'file_name' => 'test.csv',
            'file_size' => 100,
            'status' => ItemImportSession::STATUS_VALIDATED,
        ]);

        $response = $this->actingAs($this->member)
            ->postJson(route('locations.items.import.execute', [$this->location, $session]), []);

        $response->assertForbidden();
    }

    public function test_cleans_up_old_incomplete_sessions_on_new_upload(): void
    {
        // Create multiple incomplete sessions for the same user and location
        $oldSession1 = ItemImportSession::create([
            'location_id' => $this->location->id,
            'user_id' => $this->owner->id,
            'file_path' => 'imports/old1.csv',
            'file_name' => 'old1.csv',
            'file_size' => 100,
            'status' => ItemImportSession::STATUS_UPLOADED,
            'created_at' => now()->subHours(3),
        ]);

        $oldSession2 = ItemImportSession::create([
            'location_id' => $this->location->id,
            'user_id' => $this->owner->id,
            'file_path' => 'imports/old2.csv',
            'file_name' => 'old2.csv',
            'file_size' => 100,
            'status' => ItemImportSession::STATUS_PARSED,
            'created_at' => now()->subHours(2),
        ]);

        $oldSession3 = ItemImportSession::create([
            'location_id' => $this->location->id,
            'user_id' => $this->owner->id,
            'file_path' => 'imports/old3.csv',
            'file_name' => 'old3.csv',
            'file_size' => 100,
            'status' => ItemImportSession::STATUS_MAPPED,
            'created_at' => now()->subHours(1),
        ]);

        // Create fake files for the old sessions
        Storage::disk('local')->put('imports/old1.csv', 'test content 1');
        Storage::disk('local')->put('imports/old2.csv', 'test content 2');
        Storage::disk('local')->put('imports/old3.csv', 'test content 3');

        // Verify files exist
        $this->assertTrue(Storage::disk('local')->exists('imports/old1.csv'));
        $this->assertTrue(Storage::disk('local')->exists('imports/old2.csv'));
        $this->assertTrue(Storage::disk('local')->exists('imports/old3.csv'));

        // Upload a new file
        $file = UploadedFile::fake()->createWithContent(
            'new.csv',
            "name,sku,quantity_on_hand\nNew Item,SKU-NEW,10"
        );

        $response = $this->actingAs($this->owner)
            ->postJson(route('locations.items.import.upload', $this->location), [
                'file' => $file,
            ]);

        $response->assertOk();

        // All old incomplete sessions should be deleted
        $this->assertDatabaseMissing('item_import_sessions', ['id' => $oldSession1->id]);
        $this->assertDatabaseMissing('item_import_sessions', ['id' => $oldSession2->id]);
        $this->assertDatabaseMissing('item_import_sessions', ['id' => $oldSession3->id]);

        // The new session should exist
        $this->assertDatabaseHas('item_import_sessions', [
            'location_id' => $this->location->id,
            'user_id' => $this->owner->id,
            'file_name' => 'new.csv',
        ]);

        // All old files should be deleted
        $this->assertFalse(Storage::disk('local')->exists('imports/old1.csv'));
        $this->assertFalse(Storage::disk('local')->exists('imports/old2.csv'));
        $this->assertFalse(Storage::disk('local')->exists('imports/old3.csv'));

        // Only the new session should remain for this user and location
        $remainingSessions = ItemImportSession::where('location_id', $this->location->id)
            ->where('user_id', $this->owner->id)
            ->incomplete()
            ->count();
        $this->assertEquals(1, $remainingSessions);
    }

    public function test_does_not_delete_completed_or_failed_sessions(): void
    {
        // Create completed and failed sessions
        $completedSession = ItemImportSession::create([
            'location_id' => $this->location->id,
            'user_id' => $this->owner->id,
            'file_path' => 'imports/completed.csv',
            'file_name' => 'completed.csv',
            'file_size' => 100,
            'status' => ItemImportSession::STATUS_COMPLETED,
            'created_at' => now()->subHours(2),
        ]);

        $failedSession = ItemImportSession::create([
            'location_id' => $this->location->id,
            'user_id' => $this->owner->id,
            'file_path' => 'imports/failed.csv',
            'file_name' => 'failed.csv',
            'file_size' => 100,
            'status' => ItemImportSession::STATUS_FAILED,
            'created_at' => now()->subHours(1),
        ]);

        Storage::disk('local')->put('imports/completed.csv', 'completed content');
        Storage::disk('local')->put('imports/failed.csv', 'failed content');

        // Upload a new file
        $file = UploadedFile::fake()->createWithContent(
            'new.csv',
            "name,sku,quantity_on_hand\nNew Item,SKU-NEW,10"
        );

        $response = $this->actingAs($this->owner)
            ->postJson(route('locations.items.import.upload', $this->location), [
                'file' => $file,
            ]);

        $response->assertOk();

        // Completed and failed sessions should NOT be deleted
        $this->assertDatabaseHas('item_import_sessions', ['id' => $completedSession->id]);
        $this->assertDatabaseHas('item_import_sessions', ['id' => $failedSession->id]);

        // Their files should still exist
        $this->assertTrue(Storage::disk('local')->exists('imports/completed.csv'));
        $this->assertTrue(Storage::disk('local')->exists('imports/failed.csv'));
    }

    public function test_cleanup_only_affects_same_user_and_location(): void
    {
        $otherUser = User::factory()->create();
        $otherLocation = Location::factory()->create();
        $this->location->users()->attach($otherUser->id, ['role' => 'admin']);
        $otherLocation->users()->attach($this->owner->id, ['role' => 'admin']);

        // Create sessions for different user in same location
        $otherUserSession = ItemImportSession::create([
            'location_id' => $this->location->id,
            'user_id' => $otherUser->id,
            'file_path' => 'imports/other_user.csv',
            'file_name' => 'other_user.csv',
            'file_size' => 100,
            'status' => ItemImportSession::STATUS_UPLOADED,
            'created_at' => now()->subHours(1),
        ]);

        // Create session for same user in different location
        $otherLocationSession = ItemImportSession::create([
            'location_id' => $otherLocation->id,
            'user_id' => $this->owner->id,
            'file_path' => 'imports/other_location.csv',
            'file_name' => 'other_location.csv',
            'file_size' => 100,
            'status' => ItemImportSession::STATUS_UPLOADED,
            'created_at' => now()->subHours(1),
        ]);

        Storage::disk('local')->put('imports/other_user.csv', 'other user content');
        Storage::disk('local')->put('imports/other_location.csv', 'other location content');

        // Upload a new file for this user and location
        $file = UploadedFile::fake()->createWithContent(
            'new.csv',
            "name,sku,quantity_on_hand\nNew Item,SKU-NEW,10"
        );

        $response = $this->actingAs($this->owner)
            ->postJson(route('locations.items.import.upload', $this->location), [
                'file' => $file,
            ]);

        $response->assertOk();

        // Other user's session should NOT be deleted
        $this->assertDatabaseHas('item_import_sessions', ['id' => $otherUserSession->id]);
        $this->assertTrue(Storage::disk('local')->exists('imports/other_user.csv'));

        // Other location's session should NOT be deleted
        $this->assertDatabaseHas('item_import_sessions', ['id' => $otherLocationSession->id]);
        $this->assertTrue(Storage::disk('local')->exists('imports/other_location.csv'));
    }
}

