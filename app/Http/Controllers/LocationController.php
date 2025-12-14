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
            'locations' => $locations,
            'isGlobalAdmin' => $user->isAdmin(),
        ]);
    }

    /**
     * Show the form for creating a new location.
     */
    public function create(): Response
    {
        return Inertia::render('Locations/Create');
    }

    /**
     * Store a newly created location.
     */
    public function store(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'name' => 'required|string|max:255',
            'description' => 'nullable|string|max:1000',
            'contact_email' => 'nullable|email|max:255',
            'contact_phone' => 'nullable|string|max:50',
            'charge_for_transfers' => 'boolean',
        ]);

        $location = Location::create($validated);

        // Make the creator the owner
        $location->addUser($request->user(), 'owner');

        return redirect()->route('locations.show', $location)
            ->with('success', 'Location created successfully.');
    }

    /**
     * Display the specified location.
     */
    public function show(Location $location): Response
    {
        Gate::authorize('view', $location);

        $location->load(['users' => function ($query) {
            $query->orderByRaw("FIELD(location_user.role, 'owner', 'co_owner', 'admin', 'inventory_manager', 'member')");
        }]);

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
                'balance' => $location->balance,
                'charge_for_transfers' => $location->charge_for_transfers,
                'is_supplier' => $location->is_supplier,
                'created_at' => $location->created_at,
                'users' => $location->users->map(fn ($user) => [
                    'id' => $user->id,
                    'name' => $user->name,
                    'email' => $user->email,
                    'avatar_url' => $user->avatar_url,
                    'role' => $user->pivot->role,
                ]),
            ],
            'userRole' => $userRole ?? ($isGlobalAdmin ? 'system_admin' : null),
            'isGlobalAdmin' => $isGlobalAdmin,
            'can' => [
                'update' => $isGlobalAdmin || Gate::allows('update', $location),
                'delete' => Gate::allows('delete', $location),
                'manageUsers' => $isGlobalAdmin || Gate::allows('manageUsers', $location),
                'manageAccessRequests' => $isGlobalAdmin || Gate::allows('manageAccessRequests', $location),
                'transferOwnership' => Gate::allows('transferOwnership', $location),
                'manageInventory' => $isGlobalAdmin || Gate::allows('manageInventory', $location),
                'adjustStock' => $isGlobalAdmin || Gate::allows('adjustStock', $location),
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
                'charge_for_transfers' => $location->charge_for_transfers,
                'is_supplier' => $location->is_supplier,
            ],
            'isGlobalAdmin' => $request->user()->isAdmin(),
        ]);
    }

    /**
     * Update the specified location.
     */
    public function update(Request $request, Location $location): RedirectResponse
    {
        Gate::authorize('update', $location);

        $validated = $request->validate([
            'name' => 'required|string|max:255',
            'description' => 'nullable|string|max:1000',
            'contact_email' => 'nullable|email|max:255',
            'contact_phone' => 'nullable|string|max:50',
            'charge_for_transfers' => 'boolean',
            'is_supplier' => 'boolean',
            'require_transfer_approval' => 'boolean',
        ]);

        // Only global admins can set is_supplier
        if (!$request->user()->isAdmin()) {
            unset($validated['is_supplier']);
        }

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

    /**
     * Adjust the balance of a location.
     * Only global system admins can adjust location balances.
     */
    public function adjustBalance(Request $request, Location $location): RedirectResponse
    {
        // Only global admins can adjust location balances
        if (!$request->user()->isAdmin()) {
            abort(403, 'Only system administrators can adjust location balances.');
        }

        $validated = $request->validate([
            'amount' => 'required|numeric',
            'reason' => 'nullable|string|max:500',
        ]);

        $location->balance += $validated['amount'];
        $location->save();

        $action = $validated['amount'] >= 0 ? 'credited' : 'debited';
        $absAmount = abs($validated['amount']);

        return back()->with('success', "Location balance {$action} by \${$absAmount}.");
    }
}
