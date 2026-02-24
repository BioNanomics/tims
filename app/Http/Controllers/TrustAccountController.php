<?php

namespace App\Http\Controllers;

use App\Models\Location;
use App\Models\TrustAccount;
use App\Models\TrustBalanceAdjustmentRequest;
use App\Models\TrustRelationship;
use App\Notifications\TrustBalanceAdjustmentRequestNotification;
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
        return TrustRelationship::where(function ($query) use ($location, $trustedLocation) {
            $query->where(function ($q) use ($location, $trustedLocation) {
                $q->where('requester_location_id', $location->id)
                    ->where('requested_location_id', $trustedLocation->id);
            })->orWhere(function ($q) use ($location, $trustedLocation) {
                $q->where('requester_location_id', $trustedLocation->id)
                    ->where('requested_location_id', $location->id);
            });
        })
            ->where('status', 'approved')
            ->whereNull('revoked_at')
            ->firstOrFail();
    }

    /**
     * Credit a trust relationship balance (creates an adjustment request).
     */
    public function credit(Request $request, Location $location, Location $trustedLocation): RedirectResponse
    {
        Gate::authorize('manageTrustRelationshipSettings', $location);

        $validated = $request->validate([
            'amount' => 'required|numeric|min:0.01',
            'description' => 'required|string|max:500|min:3',
        ]);

        $trustRelationship = $this->findActiveTrustRelationship($location, $trustedLocation);

        // Create the adjustment request
        $adjustmentRequest = TrustBalanceAdjustmentRequest::create([
            'trust_relationship_id' => $trustRelationship->id,
            'amount' => $validated['amount'],
            'type' => 'credit',
            'description' => $validated['description'],
            'requested_by_user_id' => $request->user()->id,
            'requested_by_location_id' => $location->id,
            'status' => 'pending',
        ]);

        // Notify counterparty location managers
        $counterpartyLocation = $adjustmentRequest->getCounterpartyLocation();
        if ($counterpartyLocation) {
            $managers = $counterpartyLocation->users()
                ->wherePivotIn('role', ['admin', 'inventory_manager'])
                ->get();

            foreach ($managers as $manager) {
                try {
                    $manager->notify(new TrustBalanceAdjustmentRequestNotification($adjustmentRequest));
                } catch (\Throwable $e) {
                    // Log the error but continue sending to other managers
                    \Log::channel('notifications')->error('Failed to send trust balance adjustment request notification', [
                        'adjustment_request_id' => $adjustmentRequest->id,
                        'manager_id' => $manager->id,
                        'error' => $e->getMessage(),
                        'trace' => $e->getTraceAsString(),
                    ]);
                }
            }

            return back()->with('success', 'Credit adjustment request sent. Waiting for approval from ' . $counterpartyLocation->name . '.');
        }

        return back()->withErrors(['error' => 'Unable to send adjustment request - counterparty location not found.']);
    }

    /**
     * Debit a trust relationship balance (creates an adjustment request).
     */
    public function debit(Request $request, Location $location, Location $trustedLocation): RedirectResponse
    {
        Gate::authorize('manageTrustRelationshipSettings', $location);

        $validated = $request->validate([
            'amount' => 'required|numeric|min:0.01',
            'description' => 'required|string|max:500|min:3',
        ]);

        $trustRelationship = $this->findActiveTrustRelationship($location, $trustedLocation);

        // Create the adjustment request
        $adjustmentRequest = TrustBalanceAdjustmentRequest::create([
            'trust_relationship_id' => $trustRelationship->id,
            'amount' => $validated['amount'],
            'type' => 'debit',
            'description' => $validated['description'],
            'requested_by_user_id' => $request->user()->id,
            'requested_by_location_id' => $location->id,
            'status' => 'pending',
        ]);

        // Notify counterparty location managers
        $counterpartyLocation = $adjustmentRequest->getCounterpartyLocation();
        if ($counterpartyLocation) {
            $managers = $counterpartyLocation->users()
                ->wherePivotIn('role', ['admin', 'inventory_manager'])
                ->get();

            foreach ($managers as $manager) {
                try {
                    $manager->notify(new TrustBalanceAdjustmentRequestNotification($adjustmentRequest));
                } catch (\Throwable $e) {
                    // Log the error but continue sending to other managers
                    \Log::channel('notifications')->error('Failed to send trust balance adjustment request notification', [
                        'adjustment_request_id' => $adjustmentRequest->id,
                        'manager_id' => $manager->id,
                        'error' => $e->getMessage(),
                        'trace' => $e->getTraceAsString(),
                    ]);
                }
            }

            return back()->with('success', 'Debit adjustment request sent. Waiting for approval from ' . $counterpartyLocation->name . '.');
        }

        return back()->withErrors(['error' => 'Unable to send adjustment request - counterparty location not found.']);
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
