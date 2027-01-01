<?php

namespace App\Console\Commands;

use App\Models\Transfer;
use App\Models\ItemHistory;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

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
        // Force output buffering off to ensure immediate output
        if (ob_get_level()) {
            ob_end_flush();
        }

        $isDryRun = $this->option('dry-run');

        $this->line('Starting command execution...');
        $this->info('=== Fix Approved Transfer Inventory ===');
        $this->info('Mode: ' . ($isDryRun ? 'DRY RUN (no changes will be made)' : 'LIVE (changes will be applied)'));
        $this->newLine();

        // Debug: Check total approved transfers
        $totalApproved = Transfer::where('status', 'approved')->count();
        $totalApprovedNotCompleted = Transfer::where('status', 'approved')
            ->whereNull('completed_at')
            ->count();
        $this->line("Debug: Total approved transfers: {$totalApproved}");
        $this->line("Debug: Total approved not completed: {$totalApprovedNotCompleted}");

        // Find all approved transfers that haven't been completed
        $transfers = Transfer::where('status', 'approved')
            ->whereNotNull('sender_approved_at')
            ->whereNotNull('receiver_approved_at')
            ->whereNull('completed_at')
            ->with(['transferItems.sourceItem', 'destinationLocation', 'sourceLocation'])
            ->get();

        $this->line("Debug: Approved transfers with both approvals: {$transfers->count()}");
        $this->newLine();

        if ($transfers->isEmpty()) {
            $this->info('✓ No approved transfers found that need fixing.');
            return 0;
        }

        $this->warn("Found {$transfers->count()} approved transfer(s) to check:");
        $this->newLine();

        $transfersFixed = 0;
        $itemsFixed = 0;
        $itemsSkipped = 0;

        foreach ($transfers as $transfer) {
            $this->warn("Transfer #{$transfer->id}:");
            $this->line("  From: {$transfer->sourceLocation->name}");
            $this->line("  To: {$transfer->destinationLocation->name}");
            $this->line("  Approved: {$transfer->sender_approved_at}");
            $this->line("  Status: {$transfer->status}");

            $transferNeedsFixing = false;

            foreach ($transfer->transferItems as $transferItem) {
                $sourceItem = $transferItem->sourceItem;

                if (!$sourceItem || $sourceItem->trashed()) {
                    $this->warn("  ⚠ Transfer item #{$transferItem->id}: Source item not found (may have been deleted)");
                    $itemsSkipped++;
                    continue;
                }

                $quantityApproved = $transferItem->quantity_approved ?? $transferItem->quantity;
                $isLoan = $transferItem->isLoan();

                // Skip loans - they don't reduce quantity_on_hand
                if ($isLoan) {
                    $this->line("  → Item '{$sourceItem->name}': Skipped (loan transfer)");
                    $itemsSkipped++;
                    continue;
                }

                // Check if inventory was already adjusted
                $existingAdjustment = ItemHistory::where('item_id', $sourceItem->id)
                    ->where('event_type', 'quantity_adjusted')
                    ->whereJsonContains('metadata->transfer_id', $transfer->id)
                    ->exists();

                if ($existingAdjustment) {
                    $this->line("  ✓ Item '{$sourceItem->name}': Already adjusted");
                    $itemsSkipped++;
                    continue;
                }

                // This item needs fixing!
                $transferNeedsFixing = true;
                $this->warn("  → Item '{$sourceItem->name}': Needs inventory adjustment (-{$quantityApproved})");

                if (!$isDryRun) {
                    DB::beginTransaction();
                    try {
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

                        $this->info("  ✓ Fixed!");

                        // Log the fix
                        Log::info("Applied missing inventory adjustment for transfer #{$transfer->id}", [
                            'transfer_id' => $transfer->id,
                            'item_id' => $sourceItem->id,
                            'quantity_adjusted' => -$quantityApproved,
                        ]);

                        DB::commit();
                    } catch (\Exception $e) {
                        DB::rollBack();
                        $this->error("  ✗ Error: " . $e->getMessage());
                        Log::error("Failed to apply inventory adjustment for transfer #{$transfer->id}", [
                            'transfer_id' => $transfer->id,
                            'item_id' => $sourceItem->id,
                            'error' => $e->getMessage(),
                            'trace' => $e->getTraceAsString(),
                        ]);
                        $itemsSkipped++;
                        continue;
                    }
                } else {
                    // Dry run
                    $this->line("  [DRY RUN] Would adjust inventory by -{$quantityApproved}");
                }

                $itemsFixed++;
            }

            if ($transferNeedsFixing) {
                $transfersFixed++;
            }

            $this->newLine();
        }

        // Summary
        $this->newLine();
        $this->info('=== Summary ===');
        $this->info("Transfers found: {$transfers->count()}");
        $this->info("Transfers needing fixes: {$transfersFixed}");
        $this->info("Items fixed: {$itemsFixed}");
        $this->info("Items skipped: {$itemsSkipped}");

        if (!$isDryRun && $itemsFixed > 0) {
            $this->newLine();
            $this->info('✓ All fixes applied successfully!');
        } elseif ($isDryRun && $itemsFixed > 0) {
            $this->newLine();
            $this->warn('This was a DRY RUN - no changes were made.');
            $this->info('Run without --dry-run to apply the fixes.');
        }

        return 0;
    }
}

