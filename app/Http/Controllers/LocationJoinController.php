<?php

namespace App\Http\Controllers;

use App\Models\Location;
use App\Models\LocationJoinToken;
use App\Models\LocationMemberAuditLog;
use App\Models\LocationPendingJoin;
use App\Notifications\LocationJoinRequestNotification;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

class LocationJoinController extends Controller
{
    /**
     * Create a new join token for a location.
     */
    public function store(Request $request, Location $location): RedirectResponse
    {
        Gate::authorize('manageJoinLinks', $location);

        $validated = $request->validate([
            'expires_in_days' => 'required|integer|min:1|max:365',
            'max_uses' => 'nullable|integer|min:1|max:1000',
            'default_role' => ['required', Rule::in(['admin', 'inventory_manager', 'member'])],
        ]);

        $token = LocationJoinToken::create([
            'location_id' => $location->id,
            'token' => LocationJoinToken::generateToken(),
            'created_by_user_id' => $request->user()->id,
            'expires_at' => now()->addDays($validated['expires_in_days']),
            'max_uses' => $validated['max_uses'],
            'default_role' => $validated['default_role'],
            'is_active' => true,
        ]);

        // Log the action
        LocationMemberAuditLog::log(
            $location,
            $request->user(),
            'join_link_created',
            null,
            null,
            null,
            [
                'token_id' => $token->id,
                'expires_at' => $token->expires_at->toISOString(),
                'max_uses' => $token->max_uses,
                'default_role' => $token->default_role,
            ]
        );

        return redirect()->route('locations.users.index', $location)
            ->with('success', 'Join link created successfully.');
    }

    /**
     * Revoke (deactivate) a join token.
     */
    public function destroy(Request $request, Location $location, LocationJoinToken $token): RedirectResponse
    {
        Gate::authorize('manageJoinLinks', $location);

        // Ensure the token belongs to this location
        if ($token->location_id !== $location->id) {
            abort(404);
        }

        $token->deactivate();

        // Log the action
        LocationMemberAuditLog::log(
            $location,
            $request->user(),
            'join_link_revoked',
            null,
            null,
            null,
            ['token_id' => $token->id]
        );

        return redirect()->route('locations.users.index', $location)
            ->with('success', 'Join link revoked successfully.');
    }

    /**
     * Show the join page for a token.
     */
    public function show(string $token): Response|RedirectResponse
    {
        $joinToken = LocationJoinToken::byToken($token)->with('location')->first();

        if (!$joinToken) {
            return redirect()->route('dashboard')
                ->with('error', 'Invalid join link.');
        }

        if (!$joinToken->isValid()) {
            return redirect()->route('dashboard')
                ->with('error', 'This join link has expired or is no longer valid.');
        }

        $user = auth()->user();

        // Check if user is already a member
        if ($joinToken->location->hasUser($user)) {
            return redirect()->route('locations.show', $joinToken->location)
                ->with('info', 'You are already a member of this location.');
        }

        return Inertia::render('Locations/Join', [
            'location' => [
                'id' => $joinToken->location->id,
                'name' => $joinToken->location->name,
                'description' => $joinToken->location->description,
            ],
            'token' => $token,
            'role' => $joinToken->default_role,
        ]);
    }

    /**
     * Process the join request.
     */
    public function join(Request $request, string $token): RedirectResponse
    {
        $joinToken = LocationJoinToken::byToken($token)->with('location')->first();

        if (!$joinToken || !$joinToken->isValid()) {
            return redirect()->route('dashboard')
                ->with('error', 'This join link is invalid or has expired.');
        }

        $user = $request->user();
        $location = $joinToken->location;

        // Check if user is already a member
        if ($location->hasUser($user)) {
            return redirect()->route('locations.show', $location)
                ->with('info', 'You are already a member of this location.');
        }

        // Check if there's already a pending request from this user
        $existingRequest = LocationPendingJoin::where('location_id', $location->id)
            ->where('user_id', $user->id)
            ->where('type', 'join_link_request')
            ->where('status', 'pending')
            ->first();

        if ($existingRequest) {
            return redirect()->route('dashboard')
                ->with('info', 'Your request to join ' . $location->name . ' is pending approval.');
        }

        // Create a pending join request instead of immediately adding the user
        $pendingJoin = LocationPendingJoin::create([
            'location_id' => $location->id,
            'join_token_id' => $joinToken->id,
            'type' => 'join_link_request',
            'user_id' => $user->id,
            'email' => $user->email,
            'role' => $joinToken->default_role,
            'status' => 'pending',
            'expires_at' => $joinToken->expires_at, // Use the same expiration as the join token
        ]);

        // Increment uses count (as per requirement)
        $joinToken->incrementUses();

        // Log the action
        LocationMemberAuditLog::log(
            $location,
            $user,
            'join_request_created',
            $user,
            null,
            ['role' => $joinToken->default_role],
            [
                'via' => 'join_link',
                'token_id' => $joinToken->id,
                'pending_join_id' => $pendingJoin->id,
            ]
        );

        // Notify location admins and managers about the join request
        $adminsAndManagers = $location->users()
            ->wherePivotIn('role', ['owner', 'co_owner', 'admin', 'inventory_manager'])
            ->get();

        foreach ($adminsAndManagers as $admin) {
            $admin->notify(new LocationJoinRequestNotification($pendingJoin));
        }

        return redirect()->route('dashboard')
            ->with('success', 'Your request to join ' . $location->name . ' has been submitted and is pending approval.');
    }
}

