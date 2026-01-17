<?php

namespace App\Http\Controllers;

use App\Models\Location;
use App\Models\TrustBalanceAdjustmentRequest;
use App\Models\TrustRelationship;
use App\Notifications\TrustBalanceAdjustmentApprovedNotification;
use App\Notifications\TrustBalanceAdjustmentRejectedNotification;
use App\Notifications\TrustBalanceAdjustmentRequestNotification;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

class TrustBalanceAdjustmentRequestController extends Controller
{
    /**
     * Request a credit adjustment.
     */
    public function requestCredit(Request $request, Location $location, Location $trustedLocation): RedirectResponse
    {
        Gate::authorize('manageTrustRelationshipSettings', $location);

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
        if (!$counterpartyLocation) {
            return back()->withErrors(['error' => 'Unable to send adjustment request - counterparty location not found.']);
        }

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

    /**
     * Request a debit adjustment.
     */
    public function requestDebit(Request $request, Location $location, Location $trustedLocation): RedirectResponse
    {
        Gate::authorize('manageTrustRelationshipSettings', $location);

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
        if (!$counterpartyLocation) {
            return back()->withErrors(['error' => 'Unable to send adjustment request - counterparty location not found.']);
        }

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

    /**
     * Approve a balance adjustment request.
     */
    public function approve(Request $request, Location $location, TrustBalanceAdjustmentRequest $adjustmentRequest): RedirectResponse
    {
        Gate::authorize('manageInventory', $location);

        // Verify this location is the counterparty
        $counterpartyLocation = $adjustmentRequest->getCounterpartyLocation();
        if (!$counterpartyLocation || $counterpartyLocation->id !== $location->id) {
            return back()->withErrors(['error' => 'You are not authorized to approve this request.']);
        }

        // Verify request is still pending
        if ($adjustmentRequest->status !== 'pending') {
            return back()->withErrors(['error' => 'This request has already been processed.']);
        }

        try {
            $adjustmentRequest->approve($request->user());

            // Notify the requesting location
            $requestingUser = $adjustmentRequest->requestedByUser;
            if ($requestingUser) {
                $requestingUser->notify(new TrustBalanceAdjustmentApprovedNotification($adjustmentRequest));
            }

            // Also notify other managers at the requesting location
            $requestingLocation = $adjustmentRequest->requestedByLocation;
            $managers = $requestingLocation->users()
                ->wherePivotIn('role', ['admin', 'inventory_manager'])
                ->where('users.id', '!=', $requestingUser?->id ?? 0)
                ->get();

            foreach ($managers as $manager) {
                $manager->notify(new TrustBalanceAdjustmentApprovedNotification($adjustmentRequest));
            }

            return back()->with('success', 'Balance adjustment request approved successfully.');
        } catch (\Exception $e) {
            return back()->withErrors(['error' => $e->getMessage()]);
        }
    }

    /**
     * Reject a balance adjustment request.
     */
    public function reject(Request $request, Location $location, TrustBalanceAdjustmentRequest $adjustmentRequest): RedirectResponse
    {
        Gate::authorize('manageInventory', $location);

        // Verify this location is the counterparty
        $counterpartyLocation = $adjustmentRequest->getCounterpartyLocation();
        if (!$counterpartyLocation || $counterpartyLocation->id !== $location->id) {
            return back()->withErrors(['error' => 'You are not authorized to reject this request.']);
        }

        // Verify request is still pending
        if ($adjustmentRequest->status !== 'pending') {
            return back()->withErrors(['error' => 'This request has already been processed.']);
        }

        try {
            $adjustmentRequest->reject($request->user());

            // Notify the requesting location
            $requestingUser = $adjustmentRequest->requestedByUser;
            if ($requestingUser) {
                $requestingUser->notify(new TrustBalanceAdjustmentRejectedNotification($adjustmentRequest));
            }

            // Also notify other managers at the requesting location
            $requestingLocation = $adjustmentRequest->requestedByLocation;
            $managers = $requestingLocation->users()
                ->wherePivotIn('role', ['admin', 'inventory_manager'])
                ->where('users.id', '!=', $requestingUser?->id ?? 0)
                ->get();

            foreach ($managers as $manager) {
                $manager->notify(new TrustBalanceAdjustmentRejectedNotification($adjustmentRequest));
            }

            return back()->with('success', 'Balance adjustment request rejected.');
        } catch (\Exception $e) {
            return back()->withErrors(['error' => $e->getMessage()]);
        }
    }
}
