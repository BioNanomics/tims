<?php

namespace App\Http\Controllers;

use App\Models\Location;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

class LocationFavoriteController extends Controller
{
    /**
     * Mark a location as favorite for the authenticated user.
     */
    public function store(Request $request, Location $location): RedirectResponse
    {
        $user = $request->user();

        // Check if user belongs to this location (not just has view access)
        if (!$location->hasUser($user)) {
            abort(403, 'You must be a member of this location to favorite it.');
        }

        // Update the pivot to mark as favorite
        $location->users()->updateExistingPivot($user->id, [
            'is_favorite' => true,
        ]);

        return back()->with('success', 'Location added to favorites.');
    }

    /**
     * Remove a location from favorites for the authenticated user.
     */
    public function destroy(Request $request, Location $location): RedirectResponse
    {
        $user = $request->user();

        // Check if user belongs to this location (not just has view access)
        if (!$location->hasUser($user)) {
            abort(403, 'You must be a member of this location to unfavorite it.');
        }

        // Update the pivot to unmark as favorite
        $location->users()->updateExistingPivot($user->id, [
            'is_favorite' => false,
        ]);

        return back()->with('success', 'Location removed from favorites.');
    }
}

