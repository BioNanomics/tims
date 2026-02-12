<?php

namespace App\Console\Commands;

use App\Models\Transfer;
use App\Models\ItemHistory;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class FixApprovedTransferInventory extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'transfers:fix-approved-inventory {--dry-run : Show what would be fixed without making changes}';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Fix inventory for approved transfers that are missing quantity adjustments due to code changes';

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

        // Find all approved transfers that haven't been completed
        $transfers = Transfer::where('status', 'approved')
            ->whereNotNull('sender_approved_at')
            ->whereNotNull('receiver_approved_at')
            ->whereNull('completed_at')
            ->with(['transferItems.sourceItem', 'destinationLocation'])
            ->get();

        if ($transfers->isEmpty()) {
            $this->info('✅ No approved transfers found that need fixing.');
            return 0;
        }

        $this->info("Found {$transfers->count()} approved transfer(s) to check...");
        $this->newLine();

        $transfersFixed = 0;
        $itemsFixed = 0;
        $itemsSkipped = 0;

        foreach ($transfers as $transfer) {
            $this->line("Checking Transfer #{$transfer->id} ({$transfer->sourceLocation->name} → {$transfer->destinationLocation->name})");

            $transferNeedsFixing = false;

            foreach ($transfer->transferItems as $transferItem) {
                $sourceItem = $transferItem->sourceItem;

                if (!$sourceItem) {
                    $this->warn("  ⚠️  Transfer item #{$transferItem->id}: Source item not found (may have been deleted)");
                    $itemsSkipped++;
                    continue;
                }

                $quantityApproved = $transferItem->quantity_approved ?? $transferItem->quantity;
                $isLoan = $transferItem->isLoan();

                // Skip loans - they don't reduce quantity_on_hand
                if ($isLoan) {
                    $this->line("  ⏭️  Item '{$sourceItem->name}': Skipped (loan transfer)");
                    $itemsSkipped++;
                    continue;
                }

                // Check if inventory was already adjusted
                $existingAdjustment = ItemHistory::where('item_id', $sourceItem->id)
                    ->where('event_type', 'quantity_adjusted')
                    ->whereJsonContains('metadata->transfer_id', $transfer->id)
                    ->exists();

                if ($existingAdjustment) {
                    $this->line("  ✓  Item '{$sourceItem->name}': Already adjusted");
                    $itemsSkipped++;
                    continue;
                }

                // This item needs fixing!
                $transferNeedsFixing = true;
                $this->warn("  🔧 Item '{$sourceItem->name}': Needs inventory adjustment (-{$quantityApproved})");

                if (!$isDryRun) {
                    DB::transaction(function () use ($sourceItem, $quantityApproved, $transfer, $transferItem) {
                        // Reduce inventory
                        $sourceItem->adjustQuantity(
                            -$quantityApproved,
                            'Backfill: Approved transfer to ' . $transfer->destinationLocation->name
                        );

                        // Check for low stock
                        $sourceItem->checkAndNotifyLowStock();

                        // Log the adjustment
                        ItemHistory::log(
                            $sourceItem,
                            'quantity_adjusted',
                            null, // No user context for backfill
                            -$quantityApproved,
                            "Inventory reduced upon transfer approval to {$transfer->destinationLocation->name} (Transfer #{$transfer->id})",
                            [
                                'transfer_id' => $transfer->id,
                                'transfer_item_id' => $transferItem->id,
                                'backfill' => true,
                            ]
                        );
                    });

                    $this->info("     ✅ Fixed!");
                }

                $itemsFixed++;
            }

            if ($transferNeedsFixing) {
                $transfersFixed++;
            }

            $this->newLine();
        }

        // Summary
        $this->info('━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━');
        $this->info('Summary:');
        $this->info("  Transfers checked: {$transfers->count()}");
        $this->info("  Transfers needing fixes: {$transfersFixed}");
        $this->info("  Items fixed: {$itemsFixed}");
        $this->info("  Items skipped: {$itemsSkipped}");

        if ($isDryRun && $itemsFixed > 0) {
            $this->newLine();
            $this->warn('⚠️  This was a DRY RUN. Run without --dry-run to apply changes.');
        } elseif (!$isDryRun && $itemsFixed > 0) {
            $this->newLine();
            $this->info('✅ All fixes applied successfully!');
        }

        return 0;
    }
}

