<?php

namespace App\Http\Controllers;

use App\Models\Location;
use App\Models\TrustAccount;
use App\Models\TrustRelationship;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

class TrustAccountController extends Controller
{
    /**
     * Credit a trust relationship balance.
     */
    public function credit(Request $request, Location $location, Location $trustedLocation): RedirectResponse
    {
        Gate::authorize('manageAccessRequests', $location);

        $validated = $request->validate([
            'amount' => 'required|numeric|min:0.01',
            'description' => 'required|string|max:500|min:3',
        ]);

        // Find the trust relationship
        $trustRelationship = TrustRelationship::where(function ($query) use ($location, $trustedLocation) {
            $query->where('requester_location_id', $location->id)
                ->where('requested_location_id', $trustedLocation->id);
        })
            ->orWhere(function ($query) use ($location, $trustedLocation) {
                $query->where('requester_location_id', $trustedLocation->id)
                    ->where('requested_location_id', $location->id);
            })
            ->where('status', 'approved')
            ->whereNull('revoked_at')
            ->firstOrFail();

        try {
            $trustRelationship->credit(
                $validated['amount'],
                $request->user(),
                $location,
                $validated['description']
            );

            return back()->with('success', 'Trust balance credited successfully.');
        } catch (\Exception $e) {
            return back()->withErrors(['error' => $e->getMessage()]);
        }
    }

    /**
     * Debit a trust relationship balance.
     */
    public function debit(Request $request, Location $location, Location $trustedLocation): RedirectResponse
    {
        Gate::authorize('manageAccessRequests', $location);

        $validated = $request->validate([
            'amount' => 'required|numeric|min:0.01',
            'description' => 'required|string|max:500|min:3',
        ]);

        // Find the trust relationship
        $trustRelationship = TrustRelationship::where(function ($query) use ($location, $trustedLocation) {
            $query->where('requester_location_id', $location->id)
                ->where('requested_location_id', $trustedLocation->id);
        })
            ->orWhere(function ($query) use ($location, $trustedLocation) {
                $query->where('requester_location_id', $trustedLocation->id)
                    ->where('requested_location_id', $location->id);
            })
            ->where('status', 'approved')
            ->whereNull('revoked_at')
            ->firstOrFail();

        try {
            $trustRelationship->debit(
                $validated['amount'],
                $request->user(),
                $location,
                $validated['description']
            );

            return back()->with('success', 'Trust balance debited successfully.');
        } catch (\Exception $e) {
            return back()->withErrors(['error' => $e->getMessage()]);
        }
    }

    /**
     * Update trust relationship settings.
     */
    public function update(Request $request, Location $location, Location $trustedLocation): RedirectResponse
    {
        Gate::authorize('manageAccessRequests', $location);

        $validated = $request->validate([
            'emergency_override' => 'sometimes|boolean',
            'notes' => 'sometimes|nullable|string|max:1000',
            'charge_setting' => 'sometimes|in:always,ask,never',
        ]);

        // Find the trust relationship
        $trustRelationship = TrustRelationship::where(function ($query) use ($location, $trustedLocation) {
            $query->where('requester_location_id', $location->id)
                ->where('requested_location_id', $trustedLocation->id);
        })
            ->orWhere(function ($query) use ($location, $trustedLocation) {
                $query->where('requester_location_id', $trustedLocation->id)
                    ->where('requested_location_id', $location->id);
            })
            ->where('status', 'approved')
            ->firstOrFail();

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
            if ($trustRelationship->requester_location_id === $location->id) {
                $updateData['requester_charge_setting'] = $validated['charge_setting'];
            } else {
                $updateData['requested_charge_setting'] = $validated['charge_setting'];
            }
        }

        $trustRelationship->update($updateData);

        return back()->with('success', 'Trust relationship settings updated successfully.');
    }
}
