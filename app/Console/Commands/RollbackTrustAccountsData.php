<?php

namespace App\Console\Commands;

use App\Models\TrustRelationship;
use App\Models\TrustAccount;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class RollbackTrustAccountsData extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'trust:rollback-accounts-data 
                            {--dry-run : Run without making changes}
                            {--force : Skip confirmation prompt}';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Rollback trust_relationships.balance data back to trust_accounts (for emergency use)';

    /**
     * Execute the console command.
     */
    public function handle()
    {
        $isDryRun = $this->option('dry-run');
        $isForced = $this->option('force');

        $this->warn('⚠️  ROLLBACK OPERATION - This will restore trust_accounts from trust_relationships');
        $this->newLine();

        if ($isDryRun) {
            $this->warn('🔍 DRY RUN MODE - No changes will be made');
            $this->newLine();
        }

        // Check if trust_accounts table exists
        if (!DB::getSchemaBuilder()->hasTable('trust_accounts')) {
            $this->error('❌ trust_accounts table does not exist. Cannot rollback.');
            return 1;
        }

        // Get all approved trust relationships with balances
        $relationships = TrustRelationship::where('status', 'approved')
            ->where(function ($query) {
                $query->where('balance', '!=', 0)
                    ->orWhereNotNull('notes')
                    ->orWhere('emergency_override', true);
            })
            ->get();
        
        $this->info("Found {$relationships->count()} trust relationships to rollback");
        $this->newLine();

        if ($relationships->isEmpty()) {
            $this->info('✅ No trust relationships with data to rollback.');
            return 0;
        }

        // Show what will be rolled back
        $rollbackData = [];

        foreach ($relationships as $rel) {
            $balance = $rel->balance;
            
            // In the new system: positive = requester has credit, negative = requester owes
            // In the old system: each account tracks from their own perspective
            // Account A (requester): positive if they deposited, negative if they withdrew
            // Account B (requested): opposite of Account A
            
            $accountABalance = $balance; // Requester's perspective
            $accountBBalance = -$balance; // Requested's perspective (opposite)

            $rollbackData[] = [
                'relationship' => $rel,
                'accountABalance' => $accountABalance,
                'accountBBalance' => $accountBBalance,
            ];
        }

        $this->info("📊 Rollback Preview:");
        $this->newLine();

        foreach ($rollbackData as $data) {
            $rel = $data['relationship'];
            $this->line("Relationship #{$rel->id}: {$rel->requesterLocation->name} ↔ {$rel->requestedLocation->name}");
            $this->line("  Current Balance: \${$rel->balance}");
            $this->line("  → Account A ({$rel->requesterLocation->name}): \${$data['accountABalance']}");
            $this->line("  → Account B ({$rel->requestedLocation->name}): \${$data['accountBBalance']}");
            if ($rel->notes) {
                $this->line("  → Notes will be restored");
            }
            if ($rel->emergency_override) {
                $this->line("  → Emergency Override: YES");
            }
            $this->newLine();
        }

        if (!$isDryRun && !$isForced) {
            if (!$this->confirm("⚠️  Proceed with rolling back {$relationships->count()} trust relationships?")) {
                $this->warn('Rollback cancelled.');
                return 0;
            }
        }

        if ($isDryRun) {
            $this->info('✅ Dry run complete. No changes made.');
            return 0;
        }

        // Perform the rollback
        $this->info('🚀 Starting rollback...');
        $this->newLine();

        $rolledBack = 0;
        $errors = 0;

        foreach ($rollbackData as $data) {
            $rel = $data['relationship'];
            
            try {
                DB::transaction(function () use ($rel, $data) {
                    // Update or create Account A (requester's account)
                    TrustAccount::updateOrCreate(
                        [
                            'location_id' => $rel->requester_location_id,
                            'trusted_location_id' => $rel->requested_location_id,
                        ],
                        [
                            'balance' => $data['accountABalance'],
                            'notes' => $rel->notes,
                            'emergency_override' => $rel->emergency_override,
                        ]
                    );

                    // Update or create Account B (requested's account)
                    TrustAccount::updateOrCreate(
                        [
                            'location_id' => $rel->requested_location_id,
                            'trusted_location_id' => $rel->requester_location_id,
                        ],
                        [
                            'balance' => $data['accountBBalance'],
                            'notes' => $rel->notes,
                            'emergency_override' => $rel->emergency_override,
                        ]
                    );
                });

                $this->line("✓ Rolled back relationship #{$rel->id}");
                $rolledBack++;
            } catch (\Exception $e) {
                $this->error("✗ Failed to rollback relationship #{$rel->id}: " . $e->getMessage());
                $errors++;
            }
        }

        $this->newLine();
        $this->info("============================");
        $this->info("✅ Rollback Complete!");
        $this->info("  Rolled back: {$rolledBack}");
        if ($errors > 0) {
            $this->error("  Errors: {$errors}");
        }
        $this->info("============================");
        $this->newLine();
        $this->warn("⚠️  Note: trust_relationships.balance data has NOT been cleared.");
        $this->warn("   The old trust_accounts system has been restored for emergency use.");

        return $errors > 0 ? 1 : 0;
    }
}

