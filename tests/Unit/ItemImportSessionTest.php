<?php

namespace Tests\Unit;

use App\Models\ItemImportSession;
use App\Models\Location;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class ItemImportSessionTest extends TestCase
{
    use RefreshDatabase;

    private function createSession(array $attributes = []): ItemImportSession
    {
        $location = Location::factory()->create();
        $user = User::factory()->create();

        return ItemImportSession::create(array_merge([
            'location_id' => $location->id,
            'user_id' => $user->id,
            'file_path' => 'imports/test.csv',
            'file_name' => 'test.csv',
            'file_size' => 1024,
            'status' => ItemImportSession::STATUS_UPLOADED,
        ], $attributes));
    }

    public function test_mark_as_parsed_updates_status_and_data(): void
    {
        $session = $this->createSession();
        $parsedData = [['name' => 'Item 1'], ['name' => 'Item 2']];

        $result = $session->markAsParsed($parsedData, 2);

        $session->refresh();
        $this->assertEquals(ItemImportSession::STATUS_PARSED, $session->status);
        $this->assertEquals($parsedData, $session->parsed_data);
        $this->assertEquals(2, $session->total_rows);
        $this->assertSame($result, $session);
    }

    public function test_mark_as_mapped_updates_status_and_mappings(): void
    {
        $session = $this->createSession(['status' => ItemImportSession::STATUS_PARSED]);
        $mappings = ['col1' => 'name', 'col2' => 'quantity_on_hand'];

        $session->markAsMapped($mappings);

        $session->refresh();
        $this->assertEquals(ItemImportSession::STATUS_MAPPED, $session->status);
        $this->assertEquals($mappings, $session->column_mappings);
    }

    public function test_mark_as_validated_updates_status_and_results(): void
    {
        $session = $this->createSession(['status' => ItemImportSession::STATUS_MAPPED]);
        $validationResults = ['rows' => [['valid' => true], ['valid' => false]]];

        $session->markAsValidated($validationResults, 8, 2);

        $session->refresh();
        $this->assertEquals(ItemImportSession::STATUS_VALIDATED, $session->status);
        $this->assertEquals($validationResults, $session->validation_results);
        $this->assertEquals(8, $session->valid_rows);
        $this->assertEquals(2, $session->invalid_rows);
    }

    public function test_mark_as_completed_updates_status_and_counts(): void
    {
        $session = $this->createSession(['status' => ItemImportSession::STATUS_VALIDATED]);

        $session->markAsCompleted(5, 3, 1, ['error' => 'row 9 failed']);

        $session->refresh();
        $this->assertEquals(ItemImportSession::STATUS_COMPLETED, $session->status);
        $this->assertEquals(5, $session->created_count);
        $this->assertEquals(3, $session->updated_count);
        $this->assertEquals(1, $session->failed_count);
        $this->assertNotNull($session->completed_at);
        $this->assertEquals(['error' => 'row 9 failed'], $session->error_log);
    }

    public function test_mark_as_failed_updates_status_and_error_log(): void
    {
        $session = $this->createSession(['status' => ItemImportSession::STATUS_VALIDATED]);
        $errorLog = ['message' => 'Parse error on line 5'];

        $session->markAsFailed($errorLog);

        $session->refresh();
        $this->assertEquals(ItemImportSession::STATUS_FAILED, $session->status);
        $this->assertEquals($errorLog, $session->error_log);
        $this->assertNotNull($session->completed_at);
    }

    public function test_can_proceed_returns_true_for_in_progress_statuses(): void
    {
        foreach ([
            ItemImportSession::STATUS_UPLOADED,
            ItemImportSession::STATUS_PARSED,
            ItemImportSession::STATUS_MAPPED,
            ItemImportSession::STATUS_VALIDATED,
        ] as $status) {
            $session = $this->createSession(['status' => $status]);
            $this->assertTrue($session->canProceed(), "canProceed should be true for status: $status");
        }
    }

    public function test_can_proceed_returns_false_for_terminal_statuses(): void
    {
        foreach ([
            ItemImportSession::STATUS_COMPLETED,
            ItemImportSession::STATUS_FAILED,
        ] as $status) {
            $session = $this->createSession(['status' => $status]);
            $this->assertFalse($session->canProceed(), "canProceed should be false for status: $status");
        }
    }

    public function test_is_incomplete_returns_true_for_in_progress_statuses(): void
    {
        foreach ([
            ItemImportSession::STATUS_UPLOADED,
            ItemImportSession::STATUS_PARSED,
            ItemImportSession::STATUS_MAPPED,
            ItemImportSession::STATUS_VALIDATED,
        ] as $status) {
            $session = $this->createSession(['status' => $status]);
            $this->assertTrue($session->isIncomplete(), "isIncomplete should be true for status: $status");
        }
    }

    public function test_is_incomplete_returns_false_for_terminal_statuses(): void
    {
        foreach ([
            ItemImportSession::STATUS_COMPLETED,
            ItemImportSession::STATUS_FAILED,
        ] as $status) {
            $session = $this->createSession(['status' => $status]);
            $this->assertFalse($session->isIncomplete(), "isIncomplete should be false for status: $status");
        }
    }

    public function test_store_merge_decisions_saves_data(): void
    {
        $session = $this->createSession();
        $decisions = ['row_1' => 'merge', 'row_2' => 'skip'];

        $session->storeMergeDecisions($decisions);

        $session->refresh();
        $this->assertEquals($decisions, $session->merge_decisions);
    }

    public function test_delete_with_file_removes_file_and_record(): void
    {
        Storage::fake('local');
        Storage::disk('local')->put('imports/test.csv', 'content');

        $session = $this->createSession(['file_path' => 'imports/test.csv']);

        Storage::disk('local')->assertExists('imports/test.csv');

        $session->deleteWithFile();

        Storage::disk('local')->assertMissing('imports/test.csv');
        $this->assertDatabaseMissing('item_import_sessions', ['id' => $session->id]);
    }

    public function test_delete_with_file_works_when_file_does_not_exist(): void
    {
        Storage::fake('local');

        $session = $this->createSession(['file_path' => 'imports/nonexistent.csv']);

        $result = $session->deleteWithFile();

        $this->assertTrue($result);
        $this->assertDatabaseMissing('item_import_sessions', ['id' => $session->id]);
    }

    public function test_cleanup_old_incomplete_sessions_removes_incomplete(): void
    {
        Storage::fake('local');

        $location = Location::factory()->create();
        $user = User::factory()->create();

        $incomplete1 = ItemImportSession::create([
            'location_id' => $location->id,
            'user_id' => $user->id,
            'file_path' => 'imports/old1.csv',
            'file_name' => 'old1.csv',
            'file_size' => 100,
            'status' => ItemImportSession::STATUS_UPLOADED,
        ]);

        $incomplete2 = ItemImportSession::create([
            'location_id' => $location->id,
            'user_id' => $user->id,
            'file_path' => 'imports/old2.csv',
            'file_name' => 'old2.csv',
            'file_size' => 200,
            'status' => ItemImportSession::STATUS_PARSED,
        ]);

        // Completed session should NOT be deleted
        $completed = ItemImportSession::create([
            'location_id' => $location->id,
            'user_id' => $user->id,
            'file_path' => 'imports/done.csv',
            'file_name' => 'done.csv',
            'file_size' => 300,
            'status' => ItemImportSession::STATUS_COMPLETED,
        ]);

        $deletedCount = ItemImportSession::cleanupOldIncompleteSessions($location->id, $user->id);

        $this->assertEquals(2, $deletedCount);
        $this->assertDatabaseMissing('item_import_sessions', ['id' => $incomplete1->id]);
        $this->assertDatabaseMissing('item_import_sessions', ['id' => $incomplete2->id]);
        $this->assertDatabaseHas('item_import_sessions', ['id' => $completed->id]);
    }

    public function test_cleanup_old_incomplete_sessions_returns_zero_when_none(): void
    {
        $location = Location::factory()->create();
        $user = User::factory()->create();

        $deletedCount = ItemImportSession::cleanupOldIncompleteSessions($location->id, $user->id);

        $this->assertEquals(0, $deletedCount);
    }

    public function test_scope_incomplete_filters_correctly(): void
    {
        $uploaded = $this->createSession(['status' => ItemImportSession::STATUS_UPLOADED]);
        $parsed = $this->createSession(['status' => ItemImportSession::STATUS_PARSED]);
        $completed = $this->createSession(['status' => ItemImportSession::STATUS_COMPLETED]);
        $failed = $this->createSession(['status' => ItemImportSession::STATUS_FAILED]);

        $results = ItemImportSession::incomplete()->get();

        $this->assertTrue($results->contains($uploaded));
        $this->assertTrue($results->contains($parsed));
        $this->assertFalse($results->contains($completed));
        $this->assertFalse($results->contains($failed));
    }

    public function test_state_transitions_full_workflow(): void
    {
        $session = $this->createSession();

        $this->assertEquals(ItemImportSession::STATUS_UPLOADED, $session->status);
        $this->assertTrue($session->canProceed());

        $session->markAsParsed([['name' => 'Item']], 1);
        $session->refresh();
        $this->assertEquals(ItemImportSession::STATUS_PARSED, $session->status);

        $session->markAsMapped(['col1' => 'name']);
        $session->refresh();
        $this->assertEquals(ItemImportSession::STATUS_MAPPED, $session->status);

        $session->markAsValidated(['valid' => true], 1, 0);
        $session->refresh();
        $this->assertEquals(ItemImportSession::STATUS_VALIDATED, $session->status);

        $session->markAsCompleted(1, 0, 0);
        $session->refresh();
        $this->assertEquals(ItemImportSession::STATUS_COMPLETED, $session->status);
        $this->assertFalse($session->canProceed());
        $this->assertFalse($session->isIncomplete());
    }
}
