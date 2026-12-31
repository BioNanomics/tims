<?php

namespace App\Console\Commands;

use App\Models\Transfer;
use App\Models\TransferItem;
use App\Models\Item;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class DiagnoseCancelledTransferInventory extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'transfers:diagnose-cancelled-inventory 
                            {--days=30 : Number of days to look back for cancelled transfers}
                            {--item-id= : Specific item ID to check}';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Diagnose inventory discrepancies from cancelled transfers';

    /**
     * Execute the console command.
     */
    public function handle(): int
    {
        $this->info('=== Cancelled Transfer Inventory Diagnostic ===');
        $this->newLine();

        $days = $this->option('days');
        $itemId = $this->option('item-id');

        // Step 1: Find all cancelled transfers
        $this->info("Step 1: Finding cancelled transfers from the last {$days} days...");
        
        $query = Transfer::where('status', 'cancelled')
            ->where('updated_at', '>=', now()->subDays($days))
            ->with(['transferItems.sourceItem', 'sourceLocation', 'destinationLocation']);

        if ($itemId) {
            $query->whereHas('transferItems', function ($q) use ($itemId) {
                $q->where('source_item_id', $itemId);
            });
        }

        $cancelledTransfers = $query->orderBy('updated_at', 'desc')->get();

        if ($cancelledTransfers->isEmpty()) {
            $this->warn('No cancelled transfers found in the specified time period.');
            return 0;
        }

        $this->info("Found {$cancelledTransfers->count()} cancelled transfer(s)");
        $this->newLine();

        // Step 2: Analyze each cancelled transfer
        $this->info('Step 2: Analyzing inventory impact...');
        $this->newLine();

        $issuesFound = false;
        $transfersWithIssues = [];

        foreach ($cancelledTransfers as $transfer) {
            $this->line("Transfer #{$transfer->id}:");
            $this->line("  Status: {$transfer->status}");
            $this->line("  Quantity Approved: " . ($transfer->quantity_approved ?? 'N/A'));
            $this->line("  Created: {$transfer->created_at}");
            $this->line("  Cancelled: {$transfer->updated_at}");
            $this->line("  Source: " . ($transfer->sourceLocation->name ?? 'N/A'));
            $this->line("  Destination: " . ($transfer->destinationLocation->name ?? 'N/A'));

            foreach ($transfer->transferItems as $transferItem) {
                $sourceItem = $transferItem->sourceItem;
                
                if (!$sourceItem || $sourceItem->trashed()) {
                    $this->warn("  ⚠️  Source item not found (ID: {$transferItem->source_item_id})");
                    continue;
                }

                $this->line("  Item: {$sourceItem->name} (ID: {$sourceItem->id})");
                $this->line("    Quantity on Hand: {$sourceItem->quantity_on_hand}");
                $this->line("    Checked Out: {$sourceItem->checked_out_quantity}");
                $this->line("    Pending Transfers: {$sourceItem->pending_transfer_quantity}");
                $this->line("    Available: {$sourceItem->available_quantity}");

                // Check if this cancelled transfer is still being counted
                $stillCounted = TransferItem::where('source_item_id', $sourceItem->id)
                    ->whereHas('transfer', function ($q) use ($transfer) {
                        $q->where('id', $transfer->id)
                          ->where('status', 'cancelled');
                    })
                    ->exists();

                if ($stillCounted) {
                    // This shouldn't happen - cancelled transfers shouldn't be counted
                    $this->error("  ❌ ERROR: This cancelled transfer is still in the database!");
                    $this->error("     This is expected - the issue is likely elsewhere.");
                }

                // Check for other pending/approved transfers for this item
                $activePendingQty = TransferItem::where('source_item_id', $sourceItem->id)
                    ->whereHas('transfer', function ($q) {
                        $q->whereIn('status', ['pending', 'approved']);
                    })
                    ->sum(DB::raw('COALESCE(quantity_approved, quantity)'));

                $this->line("    Active Pending/Approved Transfers: {$activePendingQty}");

                // Calculate what available SHOULD be
                $expectedAvailable = $sourceItem->quantity_on_hand 
                    - $sourceItem->checked_out_quantity 
                    - $activePendingQty;

                $this->line("    Expected Available: {$expectedAvailable}");

                if ($sourceItem->available_quantity != $expectedAvailable) {
                    $this->error("  ❌ DISCREPANCY FOUND!");
                    $this->error("     Actual Available: {$sourceItem->available_quantity}");
                    $this->error("     Expected Available: {$expectedAvailable}");
                    $this->error("     Difference: " . ($sourceItem->available_quantity - $expectedAvailable));
                    
                    $issuesFound = true;
                    $transfersWithIssues[] = [
                        'transfer_id' => $transfer->id,
                        'item_id' => $sourceItem->id,
                        'item_name' => $sourceItem->name,
                        'quantity_approved' => $transferItem->quantity_approved ?? $transferItem->quantity,
                        'actual_available' => $sourceItem->available_quantity,
                        'expected_available' => $expectedAvailable,
                        'difference' => $sourceItem->available_quantity - $expectedAvailable,
                    ];
                }
            }

            $this->newLine();
        }

        // Step 3: Summary
        $this->info('=== SUMMARY ===');
        
        if ($issuesFound) {
            $this->error("Found " . count($transfersWithIssues) . " item(s) with inventory discrepancies!");
            $this->newLine();
            $this->info("To fix these issues, run:");
            $this->line("  php artisan transfers:fix-cancelled-inventory --dry-run");
            $this->newLine();

            // Display detailed issue list
            $this->table(
                ['Transfer ID', 'Item ID', 'Item Name', 'Qty Approved', 'Actual Avail', 'Expected Avail', 'Difference'],
                array_map(function ($issue) {
                    return [
                        $issue['transfer_id'],
                        $issue['item_id'],
                        $issue['item_name'],
                        $issue['quantity_approved'],
                        $issue['actual_available'],
                        $issue['expected_available'],
                        $issue['difference'],
                    ];
                }, $transfersWithIssues)
            );
        } else {
            $this->info("✅ No inventory discrepancies found!");
            $this->info("All cancelled transfers have properly released their inventory.");
        }

        return $issuesFound ? 1 : 0;
    }
}

