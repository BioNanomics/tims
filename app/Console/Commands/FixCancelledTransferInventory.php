<?php

namespace App\Console\Commands;

use App\Models\Transfer;
use App\Models\TransferItem;
use App\Models\Item;
use App\Models\ItemHistory;
use App\Models\User;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class FixCancelledTransferInventory extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'transfers:fix-cancelled-inventory 
                            {--dry-run : Preview changes without applying them}
                            {--days=30 : Number of days to look back for cancelled transfers}
                            {--item-id= : Specific item ID to fix}
                            {--user-id=1 : User ID to attribute the correction to (default: 1)}';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Fix inventory discrepancies from cancelled transfers';

    /**
     * Execute the console command.
     */
    public function handle(): int
    {
        $isDryRun = $this->option('dry-run');
        $days = $this->option('days');
        $itemId = $this->option('item-id');
        $userId = $this->option('user-id');

        $mode = $isDryRun ? 'DRY RUN' : 'LIVE';
        $this->info("=== Fix Cancelled Transfer Inventory ({$mode}) ===");

        if ($isDryRun) {
            $this->warn('DRY RUN MODE');
            $this->info('No changes will be made');
        }

        $this->newLine();

        // Verify user exists
        $user = User::find($userId);
        if (!$user) {
            $this->error("User ID {$userId} not found. Please specify a valid --user-id");
            return 1;
        }

        // Step 1: Find cancelled transfers with potential issues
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
            $this->warn('No cancelled transfers found.');
            return 0;
        }

        $this->info("Found {$cancelledTransfers->count()} cancelled transfer(s)");
        $this->newLine();

        // Step 2: Identify items with discrepancies
        $this->info('Step 2: Identifying inventory discrepancies...');
        $itemsToFix = [];

        foreach ($cancelledTransfers as $transfer) {
            foreach ($transfer->transferItems as $transferItem) {
                $sourceItem = $transferItem->sourceItem;
                
                if (!$sourceItem || $sourceItem->trashed()) {
                    continue;
                }

                // Calculate expected available quantity
                $activePendingQty = TransferItem::where('source_item_id', $sourceItem->id)
                    ->whereHas('transfer', function ($q) {
                        $q->whereIn('status', ['pending', 'approved']);
                    })
                    ->sum(DB::raw('COALESCE(quantity_approved, quantity)'));

                $expectedAvailable = $sourceItem->quantity_on_hand 
                    - $sourceItem->checked_out_quantity 
                    - $activePendingQty;

                // Check for discrepancy
                if ($sourceItem->available_quantity != $expectedAvailable) {
                    $difference = $expectedAvailable - $sourceItem->available_quantity;
                    
                    $itemsToFix[] = [
                        'transfer' => $transfer,
                        'transfer_item' => $transferItem,
                        'item' => $sourceItem,
                        'quantity_to_restore' => $difference,
                        'current_available' => $sourceItem->available_quantity,
                        'expected_available' => $expectedAvailable,
                    ];
                }
            }
        }

        if (empty($itemsToFix)) {
            $this->info("✅ No inventory discrepancies found!");
            return 0;
        }

        $this->warn("Found " . count($itemsToFix) . " item(s) with inventory discrepancies");
        $this->newLine();

        // Step 3: Display what will be fixed
        $this->info('Step 3: Items to be corrected:');
        $this->table(
            ['Transfer ID', 'Item ID', 'Item Name', 'Current Avail', 'Expected Avail', 'Adjustment'],
            array_map(function ($fix) {
                return [
                    $fix['transfer']->id,
                    $fix['item']->id,
                    $fix['item']->name,
                    $fix['current_available'],
                    $fix['expected_available'],
                    ($fix['quantity_to_restore'] > 0 ? '+' : '') . $fix['quantity_to_restore'],
                ];
            }, $itemsToFix)
        );
        $this->newLine();

        if ($isDryRun) {
            $this->info('To apply these changes, run without --dry-run flag');
            return 0;
        }

        // Step 4: Confirm before proceeding
        if (!$this->confirm('Do you want to proceed with these corrections?', false)) {
            $this->info('Operation cancelled by user');
            return 0;
        }

        // Step 5: Apply corrections
        $this->info('Step 4: Applying corrections...');
        $corrected = 0;
        $failed = 0;

        foreach ($itemsToFix as $fix) {
            $item = $fix['item'];
            $transfer = $fix['transfer'];
            $quantityToRestore = $fix['quantity_to_restore'];

            DB::beginTransaction();
            try {
                // Adjust the item quantity
                $item->adjustQuantity(
                    $quantityToRestore,
                    "Correction: Inventory adjustment from cancelled transfer #{$transfer->id}"
                );

                // Log the correction in item history
                ItemHistory::log(
                    $item,
                    'quantity_adjustment',
                    $user,
                    $quantityToRestore,
                    "System correction: Released inventory from cancelled transfer #{$transfer->id}",
                    [
                        'transfer_id' => $transfer->id,
                        'correction' => true,
                        'reason' => 'cancelled_transfer_inventory_release',
                        'previous_available' => $fix['current_available'],
                        'new_available' => $fix['expected_available'],
                    ]
                );

                DB::commit();

                $this->info("  ✅ Corrected item #{$item->id} ({$item->name}): " .
                           ($quantityToRestore > 0 ? '+' : '') . $quantityToRestore);
                $corrected++;

            } catch (\Exception $e) {
                DB::rollBack();
                $this->error("  ❌ Failed to correct item #{$item->id}: " . $e->getMessage());
                $failed++;
            }
        }

        $this->newLine();
        $this->info('=== SUMMARY ===');
        $this->info("Successfully corrected: {$corrected}");

        if ($failed > 0) {
            $this->error("Failed: {$failed}");
        }

        $this->newLine();
        $this->info('✅ Correction complete!');
        $this->info('Run the diagnostic command again to verify:');
        $this->line('  php artisan transfers:diagnose-cancelled-inventory');

        return $failed > 0 ? 1 : 0;
    }
}

