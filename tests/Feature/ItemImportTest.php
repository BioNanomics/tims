<?php

namespace Tests\Feature;

use App\Models\Item;
use App\Models\ItemImportSession;
use App\Models\Location;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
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
        $response->assertJsonFragment(['error' => 'Session must be parsed before mapping can be saved.']);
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
        $response->assertJsonFragment(['error' => 'Data must be validated before previewing import.']);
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
        $response->assertJsonFragment(['error' => 'Data must be validated before executing import.']);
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
}

