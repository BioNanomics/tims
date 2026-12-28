<?php

namespace App\Http\Controllers;

use App\Models\Location;
use App\Models\LocationJoinToken;
use App\Models\LocationMemberAuditLog;
use App\Models\LocationPendingJoin;
use App\Services\LocationJoinService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

class LocationJoinController extends Controller
{
    public function __construct(private LocationJoinService $joins) {}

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
    public function show(Request $request, string $token): Response|RedirectResponse
    {
        $joinToken = LocationJoinToken::byToken($token)->with('location')->first();

        if (! $request->user()) {
            return $this->showToGuest($request, $joinToken);
        }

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
     * Someone signed out: they create an account through this link (#255), or log in and come
     * back to it.
     */
    private function showToGuest(Request $request, ?LocationJoinToken $joinToken): Response|RedirectResponse
    {
        if (! $joinToken?->isValid() || ! $joinToken->location) {
            return redirect()->route('login')
                ->with('error', 'This join link is invalid or has expired.');
        }

        $request->session()->put('url.intended', $joinToken->getJoinUrl());

        return Inertia::render('Auth/JoinLink', [
            'team' => $joinToken->location->only(['name', 'description']),
            'role' => $joinToken->default_role,
            'token' => $joinToken->token,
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

        // Check if there's already a pending request from this user (not expired)
        $existingRequest = LocationPendingJoin::where('location_id', $location->id)
            ->where('user_id', $user->id)
            ->where('type', 'join_link_request')
            ->pending()
            ->first();

        if ($existingRequest) {
            return redirect()->route('dashboard')
                ->with('info', 'Your request to join ' . $location->name . ' is pending approval.');
        }

        if (! $this->joins->requestToJoin($joinToken, $user)) {
            return redirect()->route('dashboard')
                ->with('error', 'This join link is invalid or has expired.');
        }

        return redirect()->route('dashboard')
            ->with('success', 'Your request to join ' . $location->name . ' has been submitted and is pending approval.');
    }
}

