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

            // The team is the requester and The REFINERY the requested side. Each
            // *_allow_inventory_browsing flag lets the other side browse that side's stock.
            $relationship = TrustRelationship::create([
                'requester_location_id' => $location->id,
                'requested_location_id' => $refinery->id,
                'status' => 'approved',
                'requested_at' => now(),
                'responded_at' => now(),
                'requester_charge_setting' => 'always',
                'requested_charge_setting' => 'always',
                'requester_auto_approve_incoming' => false,
                'requested_auto_approve_incoming' => false,
                'requester_allow_inventory_browsing' => false,
                'requested_allow_inventory_browsing' => true,
            ]);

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
}
