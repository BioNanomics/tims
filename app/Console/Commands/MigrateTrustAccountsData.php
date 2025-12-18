<?php

namespace App\Console\Commands;

use App\Models\TrustRelationship;
use App\Models\TrustAccount;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class MigrateTrustAccountsData extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'trust:migrate-accounts-data 
                            {--dry-run : Run without making changes}
                            {--force : Skip confirmation prompt}';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Migrate existing trust_accounts data to trust_relationships.balance';

    /**
     * Execute the console command.
     */
    public function handle()
    {
        $isDryRun = $this->option('dry-run');
        $isForced = $this->option('force');

        $this->info('Trust Accounts Data Migration');
        $this->info('============================');
        $this->newLine();

        if ($isDryRun) {
            $this->warn('🔍 DRY RUN MODE - No changes will be made');
            $this->newLine();
        }

        // Check if trust_accounts table exists
        if (!DB::getSchemaBuilder()->hasTable('trust_accounts')) {
            $this->error('❌ trust_accounts table does not exist. Nothing to migrate.');
            return 1;
        }

        // Get all approved trust relationships
        $relationships = TrustRelationship::where('status', 'approved')->get();
        
        $this->info("Found {$relationships->count()} approved trust relationships");
        $this->newLine();

        if ($relationships->isEmpty()) {
            $this->info('✅ No approved trust relationships found. Nothing to migrate.');
            return 0;
        }

        // Show what will be migrated
        $migrationsNeeded = 0;
        $migrationData = [];

        foreach ($relationships as $rel) {
            // Find the two trust accounts for this relationship
            $accountA = TrustAccount::where('location_id', $rel->requester_location_id)
                ->where('trusted_location_id', $rel->requested_location_id)
                ->first();
            
            $accountB = TrustAccount::where('location_id', $rel->requested_location_id)
                ->where('trusted_location_id', $rel->requester_location_id)
                ->first();

            if (!$accountA && !$accountB) {
                continue; // No accounts to migrate
            }

            $balanceA = $accountA?->balance ?? 0;
            $balanceB = $accountB?->balance ?? 0;

            // In the old system, both accounts track the same money from different perspectives
            // Account A (requester's view): positive = requester deposited, negative = requester withdrew
            // Account B (requested's view): positive = requested deposited, negative = requested withdrew
            //
            // In the new system:
            // Positive balance = requester has credit (requested owes requester)
            // Negative balance = requester owes requested
            //
            // So we use Account A's balance directly (from requester's perspective)
            // If Account A is positive, requester has credit
            // If Account A is negative, requester owes
            $consolidatedBalance = $balanceA;

            $notesA = $accountA?->notes ?? '';
            $notesB = $accountB?->notes ?? '';
            $consolidatedNotes = collect([$notesA, $notesB])->filter()->implode("\n---\n");

            $emergencyOverride = ($accountA?->emergency_override ?? false) || ($accountB?->emergency_override ?? false);

            $migrationData[] = [
                'relationship' => $rel,
                'accountA' => $accountA,
                'accountB' => $accountB,
                'balanceA' => $balanceA,
                'balanceB' => $balanceB,
                'consolidatedBalance' => $consolidatedBalance,
                'consolidatedNotes' => $consolidatedNotes,
                'emergencyOverride' => $emergencyOverride,
            ];

            $migrationsNeeded++;
        }

        if ($migrationsNeeded === 0) {
            $this->info('✅ No trust accounts data to migrate.');
            return 0;
        }

        $this->info("📊 Migration Preview:");
        $this->newLine();

        foreach ($migrationData as $data) {
            $rel = $data['relationship'];
            $this->line("Relationship #{$rel->id}: {$rel->requesterLocation->name} ↔ {$rel->requestedLocation->name}");
            $this->line("  Account A (Requester): \${$data['balanceA']}");
            $this->line("  Account B (Requested): \${$data['balanceB']}");
            $this->line("  → Consolidated Balance: \${$data['consolidatedBalance']}");
            if ($data['consolidatedNotes']) {
                $this->line("  → Notes: " . substr($data['consolidatedNotes'], 0, 50) . (strlen($data['consolidatedNotes']) > 50 ? '...' : ''));
            }
            if ($data['emergencyOverride']) {
                $this->line("  → Emergency Override: YES");
            }
            $this->newLine();
        }

        if (!$isDryRun && !$isForced) {
            if (!$this->confirm("Proceed with migrating {$migrationsNeeded} trust relationships?")) {
                $this->warn('Migration cancelled.');
                return 0;
            }
        }

        if ($isDryRun) {
            $this->info('✅ Dry run complete. No changes made.');
            return 0;
        }

        // Perform the migration
        $this->info('🚀 Starting migration...');
        $this->newLine();

        $migrated = 0;
        $errors = 0;

        foreach ($migrationData as $data) {
            $rel = $data['relationship'];
            
            try {
                DB::transaction(function () use ($rel, $data) {
                    $rel->update([
                        'balance' => $data['consolidatedBalance'],
                        'notes' => $data['consolidatedNotes'] ?: null,
                        'emergency_override' => $data['emergencyOverride'],
                    ]);
                });

                $this->line("✓ Migrated relationship #{$rel->id}");
                $migrated++;
            } catch (\Exception $e) {
                $this->error("✗ Failed to migrate relationship #{$rel->id}: " . $e->getMessage());
                $errors++;
            }
        }

        $this->newLine();
        $this->info("============================");
        $this->info("✅ Migration Complete!");
        $this->info("  Migrated: {$migrated}");
        if ($errors > 0) {
            $this->error("  Errors: {$errors}");
        }
        $this->info("============================");

        return $errors > 0 ? 1 : 0;
    }
}

