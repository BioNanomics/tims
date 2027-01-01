<?php

namespace App\Console\Commands;

use App\Models\Transfer;
use App\Models\TrustRelationship;
use App\Services\TransferService;
use App\Services\TrustFinanceRecorder;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class FixMissingTrustCharges extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'transfers:fix-missing-charges 
                            {--dry-run : Preview changes without applying them}
                            {--auto-always : Automatically apply charges for charge_setting=always without prompting}';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Fix approved transfers that are missing trust relationship charges';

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
        $autoAlways = $this->option('auto-always');

        $this->line('Starting command execution...');
        $this->info('=== Fix Missing Trust Charges ===');
        $this->info('Mode: ' . ($isDryRun ? 'DRY RUN (no changes will be made)' : 'LIVE (changes will be applied)'));
        $this->newLine();

        // Debug: Check total approved transfers
        $totalApproved = Transfer::where('status', 'approved')->count();
        $totalApprovedTrusted = Transfer::where('status', 'approved')
            ->where('is_trusted_transfer', true)
            ->count();
        $this->line("Debug: Total approved transfers: {$totalApproved}");
        $this->line("Debug: Total approved trusted transfers: {$totalApprovedTrusted}");

        // Find approved transfers that should have charges but don't
        $transfersWithMissingCharges = Transfer::where('status', 'approved')
            ->where('is_trusted_transfer', true)
            ->whereNull('trust_relationship_transaction_id')
            ->with(['sourceLocation', 'destinationLocation', 'transferItems.sourceItem'])
            ->get();

        $this->line("Debug: Approved trusted transfers without charges: {$transfersWithMissingCharges->count()}");
        $this->newLine();

        if ($transfersWithMissingCharges->isEmpty()) {
            $this->info('✓ No approved transfers with missing charges found.');
            return 0;
        }

        $this->warn("Found {$transfersWithMissingCharges->count()} approved transfers with missing charges:");
        $this->newLine();

        $totalFixed = 0;
        $totalSkipped = 0;
        $totalChargeAmount = 0;

        foreach ($transfersWithMissingCharges as $transfer) {
            // Get trust relationship
            $trustRelationship = TrustRelationship::where(function ($query) use ($transfer) {
                $query->where('requester_location_id', $transfer->source_location_id)
                    ->where('requested_location_id', $transfer->destination_location_id);
            })
                ->orWhere(function ($query) use ($transfer) {
                    $query->where('requester_location_id', $transfer->destination_location_id)
                        ->where('requested_location_id', $transfer->source_location_id);
                })
                ->where('status', 'approved')
                ->whereNull('revoked_at')
                ->first();

            if (!$trustRelationship) {
                $this->error("Transfer #{$transfer->id}: No active trust relationship found - skipping");
                $totalSkipped++;
                continue;
            }

            // Get charge setting for sender
            $chargeSetting = $trustRelationship->getChargeSettingForSender($transfer->source_location_id);

            // Get effective charge amount
            $effectiveChargeAmount = $transfer->getEffectiveChargeAmount();

            if ($effectiveChargeAmount <= 0) {
                $this->line("Transfer #{$transfer->id}: No charge amount - skipping");
                $totalSkipped++;
                continue;
            }

            // Display transfer info
            $this->warn("Transfer #{$transfer->id}:");
            $this->line("  From: {$transfer->sourceLocation->name}");
            $this->line("  To: {$transfer->destinationLocation->name}");
            $this->line("  Amount: \${$effectiveChargeAmount}");
            $this->line("  Charge Setting: {$chargeSetting}");
            $this->line("  Approved: {$transfer->sender_approved_at}");
            $this->line("  Status: {$transfer->status}");

            $shouldApplyCharge = false;

            if ($chargeSetting === 'always') {
                if ($autoAlways) {
                    $shouldApplyCharge = true;
                    $this->info("  → Auto-applying charge (charge_setting = 'always')");
                } else {
                    $shouldApplyCharge = $this->confirm("  Apply charge for this transfer? (charge_setting = 'always')", true);
                }
            } elseif ($chargeSetting === 'ask') {
                $this->warn("  ⚠ Charge setting is 'ask' - sender should have been prompted but wasn't due to bug");
                $shouldApplyCharge = $this->confirm("  Apply charge for this transfer?", false);
            } else {
                // 'never'
                $this->line("  → Skipping (charge_setting = 'never')");
                $totalSkipped++;
                continue;
            }

            if (!$shouldApplyCharge) {
                $this->line("  → Skipped by user");
                $totalSkipped++;
                $this->newLine();
                continue;
            }

            if (!$isDryRun) {
                DB::beginTransaction();
                try {
                    // Get the user who approved the transfer
                    // Try sender_approved_by_user_id first, then approved_by_user_id, then requested_by_user_id
                    $userId = $transfer->sender_approved_by_user_id
                        ?? $transfer->approved_by_user_id
                        ?? $transfer->requested_by_user_id;

                    if (!$userId) {
                        $this->error("  ✗ No user found for this transfer - skipping");
                        $totalSkipped++;
                        DB::rollBack();
                        $this->newLine();
                        continue;
                    }

                    $user = \App\Models\User::find($userId);
                    if (!$user) {
                        $this->error("  ✗ User #{$userId} not found - skipping");
                        $totalSkipped++;
                        DB::rollBack();
                        $this->newLine();
                        continue;
                    }

                    // Apply the charge using TransferService
                    $transferService = new TransferService();
                    // Don't save today's prices as the charge prices: the charge amount was
                    // worked out long ago, so these lines keep using current prices.
                    $success = $transferService->applyTrustCharge(
                        $transfer,
                        $user,
                        $effectiveChargeAmount,
                        recordUnitPrices: false
                    );

                    if ($success) {
                        app(TrustFinanceRecorder::class)->recordTransfer($transfer);
                        $this->info("  ✓ Charge applied successfully");
                        $totalFixed++;
                        $totalChargeAmount += $effectiveChargeAmount;

                        // Log the fix
                        Log::info("Applied missing trust charge for transfer #{$transfer->id}", [
                            'transfer_id' => $transfer->id,
                            'charge_amount' => $effectiveChargeAmount,
                            'charge_setting' => $chargeSetting,
                            'trust_relationship_id' => $trustRelationship->id,
                            'transaction_id' => $transfer->fresh()->trust_relationship_transaction_id,
                        ]);
                    } else {
                        $this->error("  ✗ Failed to apply charge");
                        $totalSkipped++;
                    }

                    DB::commit();
                } catch (\Exception $e) {
                    DB::rollBack();
                    $this->error("  ✗ Error: " . $e->getMessage());
                    Log::error("Failed to apply missing trust charge for transfer #{$transfer->id}", [
                        'transfer_id' => $transfer->id,
                        'error' => $e->getMessage(),
                        'trace' => $e->getTraceAsString(),
                    ]);
                    $totalSkipped++;
                }
            } else {
                // Dry run
                $this->line("  [DRY RUN] Would apply charge of \${$effectiveChargeAmount}");
                $totalFixed++;
                $totalChargeAmount += $effectiveChargeAmount;
            }

            $this->newLine();
        }

        // Summary
        $this->newLine();
        $this->info('=== Summary ===');
        $this->info("Transfers found: {$transfersWithMissingCharges->count()}");
        $this->info("Charges applied: {$totalFixed}");
        $this->info("Skipped: {$totalSkipped}");

        if (!$isDryRun && $totalFixed > 0) {
            $this->info("Total amount charged: \${$totalChargeAmount}");
            $this->newLine();
            $this->info('✓ All fixes applied successfully!');
        } elseif ($isDryRun && $totalFixed > 0) {
            $this->info("Total amount that would be charged: \${$totalChargeAmount}");
            $this->newLine();
            $this->warn('This was a DRY RUN - no changes were made.');
            $this->info('Run without --dry-run to apply the fixes.');
        }

        return 0;
    }
}

