<?php

namespace App\Http\Controllers;

use App\Models\Location;
use App\Models\TrustRelationshipInvitationToken;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

class TrustInvitationTokenController extends Controller
{
    /**
     * Get active invitation tokens for a location.
     * This is used to populate the token list in the trust relationships page.
     */
    public function index(Location $location): array
    {
        Gate::authorize('manageTrustRelationshipLifecycle', $location);

        $tokens = $location->trustInvitationTokens()
            ->valid()
            ->with('createdBy:id,name')
            ->latest()
            ->get()
            ->map(fn ($token) => [
                'id' => $token->id,
                'token' => $token->token,
                'url' => $token->getInvitationUrl(),
                'expires_at' => $token->expires_at,
                'max_uses' => $token->max_uses,
                'uses_count' => $token->uses_count,
                'created_by' => $token->createdBy?->name,
                'created_at' => $token->created_at,
            ]);

        return ['tokens' => $tokens];
    }

    /**
     * Create a new trust invitation token.
     */
    public function store(Request $request, Location $location): RedirectResponse
    {
        Gate::authorize('manageTrustRelationshipLifecycle', $location);

        $validated = $request->validate([
            'expires_in_days' => 'required|integer|min:1|max:30',
            'max_uses' => 'nullable|integer|min:0|max:100',
        ]);

        $token = TrustRelationshipInvitationToken::create([
            'location_id' => $location->id,
            'token' => TrustRelationshipInvitationToken::generateToken(),
            'created_by_user_id' => $request->user()->id,
            'expires_at' => now()->addDays($validated['expires_in_days']),
            'max_uses' => $validated['max_uses'] ?? 1, // Default to single use; 0 will be converted to null by mutator
            'uses_count' => 0,
            'is_active' => true,
        ]);

        return redirect()->route('locations.trust-relationships.index', $location)
            ->with('success', 'Trust invitation link created successfully.')
            ->with('generated_token', [
                'id' => $token->id,
                'url' => $token->getInvitationUrl(),
                'expires_at' => $token->expires_at->toISOString(),
            ]);
    }

    /**
     * Revoke (deactivate) a trust invitation token.
     */
    public function destroy(Request $request, Location $location, TrustRelationshipInvitationToken $token): RedirectResponse
    {
        Gate::authorize('manageTrustRelationshipLifecycle', $location);

        // Ensure the token belongs to this location
        if ($token->location_id !== $location->id) {
            abort(404);
        }

        $token->deactivate();

        return redirect()->route('locations.trust-relationships.index', $location)
            ->with('success', 'Trust invitation link revoked successfully.');
    }
}

