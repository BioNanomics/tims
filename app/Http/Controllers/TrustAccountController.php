<?php

namespace App\Http\Controllers;

use App\Models\Location;
use App\Models\TrustRelationship;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

class TrustAccountController extends Controller
{
    /**
     * Find an active trust relationship between two locations.
     *
     * @throws \Illuminate\Database\Eloquent\ModelNotFoundException
     */
    protected function findActiveTrustRelationship(Location $location, Location $trustedLocation): TrustRelationship
    {
        return TrustRelationship::betweenLocations($location, $trustedLocation)
            ->active()
            ->firstOrFail();
    }

    /**
     * Update trust relationship settings.
     */
    public function update(Request $request, Location $location, Location $trustedLocation): RedirectResponse
    {
        Gate::authorize('manageTrustRelationshipSettings', $location);

        $validated = $request->validate([
            'emergency_override' => 'sometimes|boolean',
            'notes' => 'sometimes|nullable|string|max:1000',
            'charge_setting' => 'sometimes|in:always,ask,never',
            'allow_inventory_browsing' => 'sometimes|boolean',
        ]);

        $trustRelationship = $this->findActiveTrustRelationship($location, $trustedLocation);

        // Capture old values for change tracking
        $oldValues = [
            'requester_location_id' => $trustRelationship->requester_location_id,
            'requested_location_id' => $trustRelationship->requested_location_id,
            'emergency_override' => $trustRelationship->emergency_override,
            'notes' => $trustRelationship->notes,
        ];

        // Determine if this location is the requester or requested
        $isRequester = $trustRelationship->requester_location_id === $location->id;

        if ($isRequester) {
            $oldValues['requester_charge_setting'] = $trustRelationship->requester_charge_setting;
            $oldValues['requester_allow_inventory_browsing'] = $trustRelationship->requester_allow_inventory_browsing;
        } else {
            $oldValues['requested_charge_setting'] = $trustRelationship->requested_charge_setting;
            $oldValues['requested_allow_inventory_browsing'] = $trustRelationship->requested_allow_inventory_browsing;
        }

        // Prepare update data
        $updateData = [];

        if (isset($validated['emergency_override'])) {
            $updateData['emergency_override'] = $validated['emergency_override'];
        }

        if (isset($validated['notes'])) {
            $updateData['notes'] = $validated['notes'];
        }

        // Update charge setting based on which location this is
        if (isset($validated['charge_setting'])) {
            if ($isRequester) {
                $updateData['requester_charge_setting'] = $validated['charge_setting'];
            } else {
                $updateData['requested_charge_setting'] = $validated['charge_setting'];
            }
        }

        // Update allow_inventory_browsing setting based on which location this is
        if (isset($validated['allow_inventory_browsing'])) {
            if ($isRequester) {
                $updateData['requester_allow_inventory_browsing'] = $validated['allow_inventory_browsing'];
            } else {
                $updateData['requested_allow_inventory_browsing'] = $validated['allow_inventory_browsing'];
            }
        }

        $trustRelationship->update($updateData);

        // Generate change notes and log audit entry
        $newValues = array_merge($oldValues, $updateData);
        $changeNotes = \App\Models\TrustRelationship::generateSettingsChangeNotes($oldValues, $newValues, $location->id);

        $trustRelationship->logAudit(
            $request->user(),
            $location,
            $changeNotes
        );

        return back()->with('success', 'Trust relationship settings updated successfully.');
    }
}
