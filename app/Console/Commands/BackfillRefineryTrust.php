<?php

namespace App\Console\Commands;

use App\Models\Location;
use App\Models\User;
use App\Services\RefineryTrustService;
use Illuminate\Console\Command;

/**
 * One-off cutover job (#258): give every existing location its required, active trust
 * relationship with The REFINERY, the way #257 does for new locations. Safe to run again.
 */
class BackfillRefineryTrust extends Command
{
    protected $signature = 'tims:backfill-refinery-trust
                            {--dry-run : Show what would change without writing anything}
                            {--user-id= : User (a global admin) to attribute the audit rows to; without it no audit rows are written}';

    protected $description = 'Give every location an active REFINERY trust relationship with the default settings (#258)';

    public function handle(RefineryTrustService $service): int
    {
        $refineryId = Location::refineryId();
        if ($refineryId === null) {
            $this->error('TIMS_REFINERY_LOCATION_ID is not set. Set it to The REFINERY\'s location id first.');

            return self::FAILURE;
        }

        $refinery = Location::find($refineryId);
        if (! $refinery) {
            $this->error("TIMS_REFINERY_LOCATION_ID is {$refineryId}, but no location has that id.");

            return self::FAILURE;
        }

        $user = null;
        if (($userId = $this->option('user-id')) !== null) {
            $user = User::find($userId);
            if (! $user) {
                $this->error("No user with id {$userId}.");

                return self::FAILURE;
            }
        }

        $dryRun = (bool) $this->option('dry-run');
        $this->info(($dryRun ? '[DRY RUN] ' : '')."Backfilling REFINERY trust relationships with {$refinery->name} (#{$refinery->id})");

        $counts = ['created' => 0, 'activated' => 0, 'reactivated' => 0, 'unchanged' => 0, 'duplicate' => 0];
        $changes = [];

        Location::whereKeyNot($refinery->id)->orderBy('id')->each(function (Location $location) use ($service, $refinery, $dryRun, $user, &$counts, &$changes) {
            $outcome = $service->backfill($location, $refinery, $dryRun, $user);
            $counts[$outcome]++;
            if ($outcome !== 'unchanged') {
                $changes[] = [$location->id, $location->name, $outcome];
            }
        });

        if ($changes !== []) {
            $this->table(['Location id', 'Location', $dryRun ? 'Would be' : 'Result'], $changes);
        }

        $this->line(sprintf(
            $dryRun
                ? 'Would create: %d · Would activate: %d · Would reactivate: %d · Unchanged: %d'
                : 'Created: %d · Activated: %d · Reactivated: %d · Unchanged: %d',
            $counts['created'], $counts['activated'], $counts['reactivated'], $counts['unchanged']
        ));

        if ($counts['duplicate'] > 0) {
            $this->warn("{$counts['duplicate']} location(s) have more than one relationship row with {$refinery->name} (one per direction) and were left alone. Fix those by hand.");

            return self::FAILURE;
        }

        return self::SUCCESS;
    }
}
