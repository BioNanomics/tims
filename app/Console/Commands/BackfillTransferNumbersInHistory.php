<?php

namespace App\Console\Commands;

use App\Models\ItemHistory;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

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
        $isDryRun = $this->option('dry-run');
        
        if ($isDryRun) {
            $this->info('🔍 DRY RUN MODE - No changes will be made');
            $this->newLine();
        }

        $this->info('Starting backfill of transfer numbers in ItemHistory notes...');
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
            $this->info("Processing event type: {$eventType}");

            // Find records that:
            // 1. Have this event type
            // 2. Have a transfer_id in metadata
            // 3. Don't already have "(Transfer #" in notes
            $query = ItemHistory::where('event_type', $eventType)
                ->whereNotNull('metadata->transfer_id')
                ->where(function ($q) {
                    $q->whereNull('notes')
                      ->orWhere('notes', 'not like', '%(Transfer #%');
                });

            $count = $query->count();
            
            if ($count === 0) {
                $this->line("  ✓ No records to update");
                continue;
            }

            $this->line("  Found {$count} records to update");

            if (!$isDryRun) {
                // Process in chunks for better performance
                $query->chunkById(100, function ($records) use (&$totalUpdated) {
                    foreach ($records as $record) {
                        $transferId = $record->metadata['transfer_id'] ?? null;
                        
                        if ($transferId) {
                            $currentNotes = $record->notes ?? '';
                            $newNotes = trim($currentNotes) . " (Transfer #{$transferId})";
                            
                            $record->update(['notes' => trim($newNotes)]);
                            $totalUpdated++;
                        }
                    }
                });
                
                $this->line("  ✓ Updated {$count} records");
            } else {
                $totalSkipped += $count;
                $this->line("  ⊘ Would update {$count} records (dry run)");
            }
        }

        $this->newLine();
        $this->info('━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━');
        $this->info('Summary:');
        
        if ($isDryRun) {
            $this->info("  Total records that would be updated: {$totalSkipped}");
            $this->newLine();
            $this->comment('Run without --dry-run to apply changes');
        } else {
            $this->info("  Total records updated: {$totalUpdated}");
            $this->newLine();
            $this->comment('✓ Backfill complete!');
        }

        return Command::SUCCESS;
    }
}

