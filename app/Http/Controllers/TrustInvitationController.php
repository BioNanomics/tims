<?php

namespace App\Http\Controllers;

use App\Models\TrustRelationship;
use App\Models\TrustRelationshipInvitationToken;
use App\Notifications\TrustRequestNotification;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;

class TrustInvitationController extends Controller
{
    /**
     * Show the trust invitation page.
     */
    public function show(string $token): Response|RedirectResponse
    {
        $invitationToken = TrustRelationshipInvitationToken::byToken($token)
            ->with('location:id,name,description,contact_email,contact_phone')
            ->first();

        if (!$invitationToken) {
            return redirect()->route('dashboard')
                ->with('error', 'Invalid invitation link.');
        }

        // Check if token is valid
        $invalidReason = $invitationToken->getInvalidReason();
        
        $user = auth()->user();

        // Get locations where the user can create trust relationships
        $eligibleLocations = $user->locations()
            ->get()
            ->filter(function ($location) use ($user, $invitationToken) {
                // User must have permission to manage trust relationships
                if (!Gate::forUser($user)->allows('manageTrustRelationshipLifecycle', $location)) {
                    return false;
                }
                // Cannot create trust with self
                if ($location->id === $invitationToken->location_id) {
                    return false;
                }
                return true;
            })
            ->map(fn ($location) => [
                'id' => $location->id,
                'name' => $location->name,
            ])
            ->values();

        return Inertia::render('Trust/Invitation', [
            'token' => $token,
            'invitingLocation' => [
                'id' => $invitationToken->location->id,
                'name' => $invitationToken->location->name,
                'description' => $invitationToken->location->description,
                'contact_email' => $invitationToken->location->contact_email,
                'contact_phone' => $invitationToken->location->contact_phone,
            ],
            'expiresAt' => $invitationToken->expires_at->toISOString(),
            'isValid' => $invitationToken->isValid(),
            'error' => $invalidReason,
            'eligibleLocations' => $eligibleLocations,
        ]);
    }

    /**
     * Request a trust relationship via invitation.
     */
    public function request(Request $request, string $token): RedirectResponse
    {
        $invitationToken = TrustRelationshipInvitationToken::byToken($token)
            ->with('location')
            ->first();

        if (!$invitationToken) {
            return redirect()->route('dashboard')
                ->with('error', 'Invalid invitation link.');
        }

        if (!$invitationToken->isValid()) {
            return redirect()->route('dashboard')
                ->with('error', $invitationToken->getInvalidReason() ?? 'This invitation is no longer valid.');
        }

        $validated = $request->validate([
            'requesting_location_id' => 'required|exists:locations,id',
            'charge_setting' => 'required|in:always,ask,never',
            'allow_inventory_browsing' => 'required|boolean',
        ]);

        $requestingLocationId = $validated['requesting_location_id'];
        $invitingLocationId = $invitationToken->location_id;

        // Verify user has permission on the requesting location
        $requestingLocation = $request->user()->locations()->find($requestingLocationId);
        if (!$requestingLocation) {
            return back()->with('error', 'You do not have access to the selected location.');
        }

        Gate::authorize('manageTrustRelationshipLifecycle', $requestingLocation);

        // Cannot create trust with self
        if ($requestingLocationId === $invitingLocationId) {
            return back()->with('error', 'You cannot create a trust relationship with your own location.');
        }

        // Check for existing trust relationship
        $existing = TrustRelationship::where(function ($query) use ($requestingLocationId, $invitingLocationId) {
            $query->where('requester_location_id', $requestingLocationId)
                ->where('requested_location_id', $invitingLocationId);
        })->orWhere(function ($query) use ($requestingLocationId, $invitingLocationId) {
            $query->where('requester_location_id', $invitingLocationId)
                ->where('requested_location_id', $requestingLocationId);
        })->first();

        if ($existing) {
            $statusMessage = match ($existing->status) {
                'pending' => 'A trust request is already pending between these locations.',
                'approved' => 'A trust relationship already exists between these locations.',
                'rejected' => 'A previous trust request was rejected. Please contact the location directly.',
                'revoked' => 'A previous trust relationship was revoked. Please contact the location directly.',
                default => 'A trust relationship already exists between these locations.',
            };
            return back()->with('error', $statusMessage);
        }

        // Create the trust relationship request within a transaction
        $trustRelationship = DB::transaction(function () use ($invitationToken, $requestingLocationId, $invitingLocationId, $validated, $request) {
            // Create the trust relationship with the requesting location as the requester
            // The requester's settings are stored in requester_* fields
            $trustRelationship = TrustRelationship::create([
                'requester_location_id' => $requestingLocationId,
                'requested_location_id' => $invitingLocationId,
                'invitation_token_id' => $invitationToken->id,
                'status' => 'pending',
                'requester_charge_setting' => $validated['charge_setting'],
                'requester_allow_inventory_browsing' => $validated['allow_inventory_browsing'],
            ]);

            // Increment the token's uses count
            $invitationToken->incrementUses();

            // Log audit entry for trust relationship creation via invitation
            $requestingLocation = \App\Models\Location::find($requestingLocationId);
            $invitingLocation = \App\Models\Location::find($invitingLocationId);
            $trustRelationship->logAudit(
                $request->user(),
                $requestingLocation,
                "Trust relationship requested via invitation token {$invitationToken->token}. Requester: {$requestingLocation->name}, Requested: {$invitingLocation->name}. Initial settings - Charge: {$validated['charge_setting']}, Allow Inventory Browsing: " . ($validated['allow_inventory_browsing'] ? 'Yes' : 'No')
            );

            return $trustRelationship;
        });

        // Notify admins of the invited location about the trust request
        $invitingLocation = $invitationToken->location;
        $admins = $invitingLocation->users()
            ->wherePivotIn('role', ['admin'])
            ->get();

        foreach ($admins as $user) {
            try {
                $user->notify(new TrustRequestNotification($trustRelationship));
            } catch (\Throwable $e) {
                // Log the error but continue sending to other admins
                \Log::channel('notifications')->error('Failed to send trust request notification', [
                    'trust_relationship_id' => $trustRelationship->id,
                    'user_id' => $user->id,
                    'error' => $e->getMessage(),
                    'trace' => $e->getTraceAsString(),
                ]);
            }
        }

        return redirect()->route('dashboard')
            ->with('success', 'Trust relationship request sent to ' . $invitationToken->location->name . '. They will need to approve your request.');
    }
}

