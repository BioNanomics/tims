<?php

namespace App\Http\Controllers;

use App\Models\Location;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;

class LocationController extends Controller
{
    /**
     * Display a listing of locations.
     * Global admins see all locations, regular users see only their own.
     */
    public function index(Request $request): Response
    {
        $user = $request->user();

        if ($user->isAdmin()) {
            // Global admins see ALL locations
            $locations = Location::withCount('users')
                ->orderBy('name')
                ->get()
                ->map(fn ($location) => [
                    'id' => $location->id,
                    'name' => $location->name,
                    'description' => $location->description,
                    'role' => $location->getUserRole($user) ?? 'system_admin',
                    'users_count' => $location->users_count,
                    'created_at' => $location->created_at,
                ]);
        } else {
            // Regular users see only their locations
            $locations = $user
                ->locations()
                ->withCount('users')
                ->orderBy('name')
                ->get()
                ->map(fn ($location) => [
                    'id' => $location->id,
                    'name' => $location->name,
                    'description' => $location->description,
                    'role' => $location->pivot->role,
                    'users_count' => $location->users_count,
                    'created_at' => $location->created_at,
                ]);
        }

        return Inertia::render('Locations/Index', [
            'userLocations' => $locations,
            'isGlobalAdmin' => $user->isAdmin(),
        ]);
    }

    /**
     * Show the form for creating a new location.
     */
    public function create(): Response
    {
        Gate::authorize('create', Location::class);

        return Inertia::render('Locations/Create');
    }

    /**
     * Store a newly created location.
     */
    public function store(Request $request): RedirectResponse
    {
        Gate::authorize('create', Location::class);

        // Use validation rules from Location model
        $validated = $request->validate(Location::validationRules());

        $location = Location::create($validated);

        // Make the creator an admin
        $location->addUser($request->user(), 'admin');

        return redirect()->route('locations.show', $location)
            ->with('success', 'Location created successfully.');
    }

    /**
     * Display the specified location.
     */
    public function show(Location $location): Response
    {
        Gate::authorize('view', $location);

        $user = auth()->user();
        $userRole = $location->getUserRole($user);
        $isGlobalAdmin = $user->isAdmin();

        return Inertia::render('Locations/Show', [
            'location' => [
                'id' => $location->id,
                'name' => $location->name,
                'description' => $location->description,
                'contact_email' => $location->contact_email,
                'contact_phone' => $location->contact_phone,
                'created_at' => $location->created_at,
            ],
            'contacts' => $location->contacts,
            'userRole' => $userRole ?? ($isGlobalAdmin ? 'system_admin' : null),
            'isGlobalAdmin' => $isGlobalAdmin,
            'can' => [
                'update' => $isGlobalAdmin || Gate::allows('update', $location),
                'delete' => Gate::allows('delete', $location),
                'manageUsers' => $isGlobalAdmin || Gate::allows('manageUsers', $location),
                'manageAccessRequests' => $isGlobalAdmin || Gate::allows('manageAccessRequests', $location),
                'manageInventory' => $isGlobalAdmin || Gate::allows('manageInventory', $location),
                'adjustStock' => $isGlobalAdmin || Gate::allows('adjustStock', $location),
                'manageCategories' => $isGlobalAdmin || Gate::allows('manageCategories', $location),
                'viewTransfers' => $isGlobalAdmin || Gate::allows('viewTransfers', $location),
                'viewTrustRelationships' => $isGlobalAdmin || Gate::allows('viewTrustRelationships', $location),
                'manageStorageLocations' => $isGlobalAdmin || Gate::allows('manageStorageLocations', $location),
            ],
        ]);
    }

    /**
     * Show the form for editing the specified location.
     */
    public function edit(Request $request, Location $location): Response
    {
        Gate::authorize('update', $location);

        return Inertia::render('Locations/Edit', [
            'location' => [
                'id' => $location->id,
                'name' => $location->name,
                'description' => $location->description,
                'contact_email' => $location->contact_email,
                'contact_phone' => $location->contact_phone,
                'require_transfer_approval' => $location->require_transfer_approval,
            ],
            'contacts' => $location->contacts()->orderBy('name')->get()->map(fn ($contact) => [
                'id' => $contact->id,
                'location_id' => $contact->location_id,
                'name' => $contact->name,
                'role' => $contact->role,
                'email' => $contact->email,
                'phone' => $contact->phone,
                'notes' => $contact->notes,
                'display_to_trusted' => $contact->display_to_trusted,
            ]),
            'isGlobalAdmin' => $request->user()->isAdmin(),
        ]);
    }

    /**
     * Update the specified location.
     */
    public function update(Request $request, Location $location): RedirectResponse
    {
        Gate::authorize('update', $location);

        // Use validation rules from Location model
        $validated = $request->validate(Location::validationRules());

        $location->update($validated);

        return redirect()->route('locations.show', $location)
            ->with('success', 'Location updated successfully.');
    }

    /**
     * Remove the specified location (soft delete).
     */
    public function destroy(Location $location): RedirectResponse
    {
        Gate::authorize('delete', $location);

        $location->delete();

        return redirect()->route('locations.index')
            ->with('success', 'Location deleted successfully.');
    }
}
