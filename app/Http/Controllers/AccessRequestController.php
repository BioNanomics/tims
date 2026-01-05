<?php

namespace App\Http\Controllers;

use App\Models\AccessRequest;
use App\Models\Location;
use App\Notifications\AccessRequestNotification;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;

class AccessRequestController extends Controller
{
    /**
     * Display pending access requests for a location.
     */
    public function index(Location $location): Response
    {
        Gate::authorize('manageAccessRequests', $location);

        $requests = $location->accessRequests()
            ->pending()
            ->with('user')
            ->orderBy('created_at', 'desc')
            ->get()
            ->map(fn ($request) => [
                'id' => $request->id,
                'user' => [
                    'id' => $request->user->id,
                    'name' => $request->user->name,
                    'email' => $request->user->email,
                    'avatar_url' => $request->user->avatar_url,
                ],
                'message' => $request->message,
                'created_at' => $request->created_at,
            ]);

        return Inertia::render('Locations/AccessRequests/Index', [
            'location' => [
                'id' => $location->id,
                'name' => $location->name,
            ],
            'requests' => $requests,
        ]);
    }

    /**
     * Request access to a location.
     */
    public function store(Request $request, Location $location): RedirectResponse
    {
        $user = $request->user();

        // Check if user is already a member
        if ($location->hasUser($user)) {
            return back()->withErrors(['location' => 'You are already a member of this location.']);
        }

        // Check if there's already a pending request
        $existingRequest = AccessRequest::where('user_id', $user->id)
            ->where('location_id', $location->id)
            ->pending()
            ->first();

        if ($existingRequest) {
            return back()->withErrors(['location' => 'You already have a pending access request for this location.']);
        }

        $validated = $request->validate([
            'message' => 'nullable|string|max:500',
        ]);

        $accessRequest = AccessRequest::create([
            'user_id' => $user->id,
            'location_id' => $location->id,
            'message' => $validated['message'] ?? null,
        ]);

        // Notify location admins and managers about the access request
        $adminsAndManagers = $location->users()
            ->wherePivotIn('role', ['owner', 'co_owner', 'admin', 'inventory_manager'])
            ->get();

        foreach ($adminsAndManagers as $admin) {
            $admin->notify(new AccessRequestNotification($accessRequest));
        }

        return back()->with('success', 'Access request submitted successfully.');
    }

    /**
     * Approve an access request.
     */
    public function approve(Request $request, AccessRequest $accessRequest): RedirectResponse
    {
        Gate::authorize('manageAccessRequests', $accessRequest->location);

        if ($accessRequest->status !== 'pending') {
            return back()->withErrors(['request' => 'This request has already been processed.']);
        }

        $accessRequest->approve($request->user());

        return redirect()->route('locations.access-requests.index', $accessRequest->location)
            ->with('success', 'Access request approved. User has been added as a member.');
    }

    /**
     * Reject an access request.
     */
    public function reject(Request $request, AccessRequest $accessRequest): RedirectResponse
    {
        Gate::authorize('manageAccessRequests', $accessRequest->location);

        if ($accessRequest->status !== 'pending') {
            return back()->withErrors(['request' => 'This request has already been processed.']);
        }

        $accessRequest->reject($request->user());

        return redirect()->route('locations.access-requests.index', $accessRequest->location)
            ->with('success', 'Access request rejected.');
    }

    /**
     * Show all locations available for requesting access.
     */
    public function browse(Request $request): Response
    {
        $user = $request->user();

        // Get locations the user is not a member of
        $userLocationIds = $user->locations()->pluck('locations.id');

        $locations = Location::whereNotIn('id', $userLocationIds)
            ->orderBy('name')
            ->get()
            ->map(fn ($location) => [
                'id' => $location->id,
                'name' => $location->name,
                'description' => $location->description,
                'has_pending_request' => AccessRequest::where('user_id', $user->id)
                    ->where('location_id', $location->id)
                    ->pending()
                    ->exists(),
            ]);

        return Inertia::render('Locations/Browse', [
            'locations' => $locations,
        ]);
    }
}
