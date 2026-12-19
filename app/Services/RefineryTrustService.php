<?php

namespace App\Services;

use App\Models\Location;
use App\Models\TrustRelationship;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Gives every new location its required, locked trust relationship with The REFINERY hub.
 */
class RefineryTrustService
{
    /**
     * Create the active relationship between $location and The REFINERY with the default
     * settings, unless one already exists. Returns null (and logs why) when there is no
     * REFINERY to connect to, so creating a location never fails because of it.
     */
    public function connect(Location $location, ?User $performedBy = null): ?TrustRelationship
    {
        $refineryId = Location::refineryId();

        if ($refineryId === null) {
            Log::warning('TIMS_REFINERY_LOCATION_ID is not set, so no REFINERY trust relationship was created.', [
                'location_id' => $location->id,
            ]);

            return null;
        }

        if ($location->id === $refineryId) {
            return null;
        }

        $refinery = Location::find($refineryId);

        if (! $refinery) {
            Log::error('TIMS_REFINERY_LOCATION_ID points at a location that does not exist, so no REFINERY trust relationship was created.', [
                'refinery_location_id' => $refineryId,
                'location_id' => $location->id,
            ]);

            return null;
        }

        return DB::transaction(function () use ($location, $refinery, $performedBy) {
            $existing = TrustRelationship::betweenLocations($location, $refinery)->lockForUpdate()->first();

            if ($existing) {
                return $existing;
            }

            // The team is the requester and The REFINERY the requested side.
            $relationship = TrustRelationship::create([
                'requester_location_id' => $location->id,
                'requested_location_id' => $refinery->id,
                'status' => 'approved',
                'requested_at' => now(),
                'responded_at' => now(),
            ] + $this->defaultSettings(teamIsRequester: true));

            if ($performedBy) {
                $relationship->logAudit(
                    $performedBy,
                    $location,
                    "Required REFINERY trust relationship created automatically. Status: 'approved'. Partner: {$refinery->name}"
                );
            }

            return $relationship;
        });
    }

    /**
     * The settings every REFINERY relationship starts with, mapped onto the requester_* /
     * requested_* columns by which side the team is on: both sides always charge, neither
     * auto-approves incoming transfers, and the team can browse The REFINERY's stock but not
     * the other way round. Each *_allow_inventory_browsing flag lets the other side browse
     * that side's stock.
     *
     * @return array<string, mixed>
     */
    public function defaultSettings(bool $teamIsRequester): array
    {
        [$team, $refinery] = $teamIsRequester ? ['requester', 'requested'] : ['requested', 'requester'];

        return [
            "{$team}_charge_setting" => 'always',
            "{$refinery}_charge_setting" => 'always',
            "{$team}_auto_approve_incoming" => false,
            "{$refinery}_auto_approve_incoming" => false,
            "{$team}_allow_inventory_browsing" => false,
            "{$refinery}_allow_inventory_browsing" => true,
        ];
    }

    /**
     * Bring an existing location's REFINERY relationship in line (#258, run once at the
     * cutover by tims:backfill-refinery-trust). Returns what was, or with $dryRun would be,
     * done:
     *
     * - 'created': there was none; an active one with the defaults is created.
     * - 'activated': it was pending or rejected (either direction); it becomes active with
     *   the defaults.
     * - 'reactivated': it was revoked; it becomes active with the defaults, keeping its
     *   balance and transaction history.
     * - 'unchanged': it's already active; its settings are kept.
     * - 'duplicate': more than one row exists for the pair (one per direction). Nothing is
     *   changed, so a person can decide which to keep.
     *
     * The row's direction is never changed. An audit row is logged on every change when
     * $performedBy is given.
     */
    public function backfill(Location $location, Location $refinery, bool $dryRun = false, ?User $performedBy = null): string
    {
        return DB::transaction(function () use ($location, $refinery, $dryRun, $performedBy) {
            $rows = TrustRelationship::betweenLocations($location, $refinery)->lockForUpdate()->get();

            if ($rows->count() > 1) {
                return 'duplicate';
            }

            $relationship = $rows->first();

            if (! $relationship) {
                if (! $dryRun) {
                    $this->connect($location, $performedBy);
                }

                return 'created';
            }

            if ($relationship->status === 'approved' && $relationship->revoked_at === null) {
                return 'unchanged';
            }

            $wasRevoked = $relationship->status === 'revoked' || $relationship->revoked_at !== null;
            $outcome = $wasRevoked ? 'reactivated' : 'activated';

            if ($dryRun) {
                return $outcome;
            }

            $previousStatus = $relationship->status;
            $relationship->update([
                'status' => 'approved',
                'responded_at' => now(),
                'revoked_at' => null,
                'revoked_by_location_id' => null,
            ] + $this->defaultSettings(teamIsRequester: $relationship->requester_location_id === $location->id));

            if ($performedBy) {
                $relationship->logAudit(
                    $performedBy,
                    $location,
                    "Required REFINERY trust relationship {$outcome} by the cutover backfill (was '{$previousStatus}'). Default settings applied. Partner: {$refinery->name}"
                );
            }

            return $outcome;
        });
    }
}
