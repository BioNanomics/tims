<?php

namespace App\Console\Commands;

use App\Models\Transfer;
use App\Models\TrustRelationship;
use App\Models\TrustRelationshipTransaction;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class FixDuplicateTrustCharges extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'transfers:fix-duplicate-charges
                            {--dry-run : Preview changes without applying them}';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Fix transfers with duplicate trust relationship charges';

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
        $this->info('=== Fix Duplicate Trust Charges ===');
        $this->info('Mode: ' . ($isDryRun ? 'DRY RUN (no changes will be made)' : 'LIVE (changes will be applied)'));
        $this->newLine();

        // Debug: Check total transactions
        $totalTransactions = DB::table('trust_relationship_transactions')
            ->whereNotNull('transfer_id')
            ->count();
        $this->line("Debug: Total transactions with transfer_id: {$totalTransactions}");

        // Find transfers with multiple transactions
        $transfersWithDuplicates = DB::table('trust_relationship_transactions')
            ->select('transfer_id', DB::raw('COUNT(*) as transaction_count'))
            ->whereNotNull('transfer_id')
            ->groupBy('transfer_id')
            ->having('transaction_count', '>', 1)
            ->get();

        $this->line("Debug: Transfers with duplicates found: {$transfersWithDuplicates->count()}");
        $this->newLine();

        if ($transfersWithDuplicates->isEmpty()) {
            $this->info('✓ No transfers with duplicate charges found.');
            return 0;
        }

        $this->warn("Found {$transfersWithDuplicates->count()} transfers with duplicate charges:");
        $this->newLine();

        $totalFixed = 0;
        $totalTransactionsDeleted = 0;
        $totalBalanceAdjusted = 0;

        foreach ($transfersWithDuplicates as $duplicate) {
            $transferId = $duplicate->transfer_id;
            $transactionCount = $duplicate->transaction_count;

            $transfer = Transfer::find($transferId);
            if (!$transfer) {
                $this->error("  Transfer #{$transferId} not found - skipping");
                continue;
            }

            // Get all transactions for this transfer, ordered by creation time
            $transactions = TrustRelationshipTransaction::where('transfer_id', $transferId)
                ->orderBy('created_at', 'asc')
                ->orderBy('id', 'asc')
                ->get();

            $this->warn("Transfer #{$transferId} ({$transfer->status}):");
            $this->line("  Found {$transactionCount} transactions:");

            foreach ($transactions as $index => $txn) {
                $marker = $index === 0 ? '✓ KEEP' : '✗ DELETE';
                $this->line("    [{$marker}] Transaction #{$txn->id} | Amount: \${$txn->amount} | Created: {$txn->created_at}");
            }

            // Keep the first transaction, delete the rest
            $firstTransaction = $transactions->first();
            $duplicateTransactions = $transactions->slice(1);

            $this->line("  Transfer's trust_relationship_transaction_id: " . ($transfer->trust_relationship_transaction_id ?? 'NULL'));
            $this->line("  Will update to: {$firstTransaction->id}");

            if (!$isDryRun) {
                DB::beginTransaction();
                try {
                    // Calculate total amount to reverse from balance
                    $amountToReverse = $duplicateTransactions->sum('amount');

                    // Delete duplicate transactions
                    foreach ($duplicateTransactions as $dupTxn) {
                        $this->line("  Deleting transaction #{$dupTxn->id}...");
                        $dupTxn->delete();
                        $totalTransactionsDeleted++;
                    }

                    // Update transfer to point to the first transaction
                    $transfer->update([
                        'trust_relationship_transaction_id' => $firstTransaction->id,
                    ]);

                    // Adjust trust relationship balance to reverse the duplicate charges
                    $trustRelationship = TrustRelationship::find($firstTransaction->trust_relationship_id);
                    if ($trustRelationship) {
                        $oldBalance = $trustRelationship->balance;
                        $newBalance = $oldBalance - $amountToReverse;

                        $trustRelationship->update(['balance' => $newBalance]);

                        $this->line("  Adjusted trust relationship #{$trustRelationship->id} balance:");
                        $this->line("    Old: \${$oldBalance} → New: \${$newBalance} (reversed \${$amountToReverse})");

                        $totalBalanceAdjusted += $amountToReverse;

                        // Log the fix for audit trail
                        Log::info("Fixed duplicate trust charge for transfer #{$transferId}", [
                            'transfer_id' => $transferId,
                            'kept_transaction_id' => $firstTransaction->id,
                            'deleted_transaction_ids' => $duplicateTransactions->pluck('id')->toArray(),
                            'amount_reversed' => $amountToReverse,
                            'trust_relationship_id' => $trustRelationship->id,
                            'old_balance' => $oldBalance,
                            'new_balance' => $newBalance,
                        ]);
                    } else {
                        $this->error("  Could not find trust relationship #{$firstTransaction->trust_relationship_id}");
                    }

                    DB::commit();
                    $this->info("  ✓ Fixed transfer #{$transferId}");
                    $totalFixed++;
                } catch (\Exception $e) {
                    DB::rollBack();
                    $this->error("  ✗ Error fixing transfer #{$transferId}: " . $e->getMessage());
                    Log::error("Failed to fix duplicate trust charge for transfer #{$transferId}", [
                        'transfer_id' => $transferId,
                        'error' => $e->getMessage(),
                        'trace' => $e->getTraceAsString(),
                    ]);
                }
            } else {
                // Dry run - just show what would be done
                $amountToReverse = $duplicateTransactions->sum('amount');
                $this->line("  [DRY RUN] Would delete {$duplicateTransactions->count()} transactions");
                $this->line("  [DRY RUN] Would reverse \${$amountToReverse} from trust relationship balance");
                $totalFixed++;
            }

            $this->newLine();
        }

        // Summary
        $this->newLine();
        $this->info('=== Summary ===');
        $this->info("Transfers processed: {$totalFixed}");

        if (!$isDryRun) {
            $this->info("Transactions deleted: {$totalTransactionsDeleted}");
            $this->info("Total balance reversed: \${$totalBalanceAdjusted}");
            $this->newLine();
            $this->info('✓ All fixes applied successfully!');
        } else {
            $this->newLine();
            $this->warn('This was a DRY RUN - no changes were made.');
            $this->info('Run without --dry-run to apply the fixes.');
        }

        return 0;
    }
}

