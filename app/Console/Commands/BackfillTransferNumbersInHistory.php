<?php

namespace App\Console\Commands;

use App\Models\ItemHistory;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class BackfillTransferNumbersInHistory extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'history:backfill-transfer-numbers {--dry-run : Show what would be updated without making changes}';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Backfill transfer numbers in ItemHistory notes for existing records';

    /**
     * Execute the console command.
     */
    public function handle()
    {
        // Force output buffering off to ensure immediate output
        if (ob_get_level()) {
            ob_end_flush();
        }

        $isDryRun = $this->option('dry-run');

        $this->line('Starting command execution...');
        $this->info('=== Backfill Transfer Numbers in History ===');
        $this->info('Mode: ' . ($isDryRun ? 'DRY RUN (no changes will be made)' : 'LIVE (changes will be applied)'));
        $this->newLine();

        // Debug: Check total ItemHistory records with transfer metadata
        $totalWithTransfers = ItemHistory::whereNotNull('metadata->transfer_id')->count();
        $totalAlreadyBackfilled = ItemHistory::whereNotNull('metadata->transfer_id')
            ->where('notes', 'like', '%(Transfer #%')
            ->count();
        $this->line("Debug: Total ItemHistory records with transfer_id: {$totalWithTransfers}");
        $this->line("Debug: Already have transfer number in notes: {$totalAlreadyBackfilled}");
        $this->newLine();

        // Transfer-related event types
        $transferEventTypes = [
            'transfer_requested',
            'transfer_sender_approved',
            'transfer_receiver_approved',
            'transfer_approved',
            'transfer_rejected',
            'transfer_cancelled',
            'transfer_joined',
            'transfer_price_confirmed',
            'transfer_price_overridden',
            'transfer_price_override_approved',
            'transfer_price_override_rejected',
            'quantity_adjusted',
            'transferred',
            'created',
            'merged',
            'checkout',
            'checkin',
        ];

        $totalUpdated = 0;
        $totalSkipped = 0;

        foreach ($transferEventTypes as $eventType) {
            $this->warn("Event type: {$eventType}");

            // Find records that:
            // 1. Have this event type
            // 2. Have a transfer_id in metadata
            // 3. Don't already have "(Transfer #" in notes
            $records = ItemHistory::where('event_type', $eventType)
                ->whereNotNull('metadata->transfer_id')
                ->where(function ($q) {
                    $q->whereNull('notes')
                      ->orWhere('notes', 'not like', '%(Transfer #%');
                })
                ->get();

            if ($records->isEmpty()) {
                $this->line("  ✓ No records to update");
                continue;
            }

            $this->line("  Found {$records->count()} records to update");

            $updated = 0;
            foreach ($records as $record) {
                $transferId = $record->metadata['transfer_id'] ?? null;

                if (!$transferId) {
                    $this->line("  → Skipping record #{$record->id} (no transfer_id in metadata)");
                    $totalSkipped++;
                    continue;
                }

                if (!$isDryRun) {
                    DB::beginTransaction();
                    try {
                        $currentNotes = $record->notes ?? '';
                        $newNotes = trim($currentNotes) . " (Transfer #{$transferId})";

                        $record->update(['notes' => trim($newNotes)]);
                        $updated++;

                        // Log every 50 updates
                        if ($updated % 50 === 0) {
                            $this->line("  → Updated {$updated} records so far...");
                            Log::info("Backfilled transfer numbers: {$updated} records updated");
                        }

                        DB::commit();
                    } catch (\Exception $e) {
                        DB::rollBack();
                        $this->error("  ✗ Error updating record #{$record->id}: " . $e->getMessage());
                        Log::error("Failed to backfill transfer number for ItemHistory #{$record->id}", [
                            'item_history_id' => $record->id,
                            'transfer_id' => $transferId,
                            'error' => $e->getMessage(),
                            'trace' => $e->getTraceAsString(),
                        ]);
                        $totalSkipped++;
                    }
                } else {
                    // Dry run
                    $updated++;
                }
            }

            if (!$isDryRun) {
                $totalUpdated += $updated;
                $this->info("  ✓ Updated {$updated} records");
            } else {
                $totalSkipped += $updated;
                $this->line("  [DRY RUN] Would update {$updated} records");
            }

            $this->newLine();
        }

        // Summary
        $this->newLine();
        $this->info('=== Summary ===');
        $this->info("Event types processed: " . count($transferEventTypes));

        if ($isDryRun) {
            $this->info("Records that would be updated: {$totalSkipped}");
            $this->newLine();
            $this->warn('This was a DRY RUN - no changes were made.');
            $this->info('Run without --dry-run to apply the fixes.');
        } else {
            $this->info("Records updated: {$totalUpdated}");
            $this->newLine();
            $this->info('✓ Backfill complete!');

            // Log completion
            Log::info("Backfill transfer numbers completed", [
                'total_updated' => $totalUpdated,
            ]);
        }

        return 0;
    }
}

