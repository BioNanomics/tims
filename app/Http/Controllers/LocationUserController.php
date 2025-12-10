<?php

namespace App\Http\Controllers;

use App\Models\Location;
use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

class LocationUserController extends Controller
{
    /**
     * Display a listing of users in the location.
     */
    public function index(Location $location): Response
    {
        Gate::authorize('view', $location);

        $location->load(['users' => function ($query) {
            $query->orderByRaw("FIELD(location_user.role, 'owner', 'co_owner', 'admin', 'inventory_manager', 'member')");
        }]);

        return Inertia::render('Locations/Users/Index', [
            'location' => [
                'id' => $location->id,
                'name' => $location->name,
            ],
            'users' => $location->users->map(fn ($user) => [
                'id' => $user->id,
                'name' => $user->name,
                'email' => $user->email,
                'avatar_url' => $user->avatar_url,
                'role' => $user->pivot->role,
            ]),
            'can' => [
                'manageUsers' => Gate::allows('manageUsers', $location),
                'transferOwnership' => Gate::allows('transferOwnership', $location),
            ],
        ]);
    }

    /**
     * Show the form for adding a user.
     */
    public function create(Location $location): Response
    {
        Gate::authorize('manageUsers', $location);

        return Inertia::render('Locations/Users/Create', [
            'location' => [
                'id' => $location->id,
                'name' => $location->name,
            ],
            'roles' => $this->getAvailableRoles($location),
        ]);
    }

    /**
     * Add a user to the location.
     */
    public function store(Request $request, Location $location): RedirectResponse
    {
        Gate::authorize('manageUsers', $location);

        $validated = $request->validate([
            'email' => 'required|email|exists:users,email',
            'role' => ['required', Rule::in($this->getAvailableRoles($location))],
        ]);

        $user = User::where('email', $validated['email'])->first();

        if ($location->hasUser($user)) {
            return back()->withErrors(['email' => 'This user is already a member of this location.']);
        }

        $location->addUser($user, $validated['role']);

        return redirect()->route('locations.users.index', $location)
            ->with('success', 'User added successfully.');
    }

    /**
     * Update a user's role in the location.
     */
    public function update(Request $request, Location $location, User $user): RedirectResponse
    {
        Gate::authorize('manageUsers', $location);

        if (!$location->hasUser($user)) {
            abort(404);
        }

        $currentRole = $location->getUserRole($user);
        $currentUserRole = $location->getUserRole($request->user());

        // Prevent changing owner's role (must use transfer ownership)
        if ($currentRole === 'owner') {
            return back()->withErrors(['role' => 'Cannot change owner role. Use transfer ownership instead.']);
        }

        // Prevent non-owners from changing co-owner roles
        if ($currentRole === 'co_owner' && $currentUserRole !== 'owner') {
            return back()->withErrors(['role' => 'Only the owner can change co-owner roles.']);
        }

        $validated = $request->validate([
            'role' => ['required', Rule::in($this->getAvailableRoles($location))],
        ]);

        // Prevent non-owners from assigning co-owner role
        if ($validated['role'] === 'co_owner' && $currentUserRole !== 'owner') {
            return back()->withErrors(['role' => 'Only the owner can assign co-owner role.']);
        }

        $location->updateUserRole($user, $validated['role']);

        return redirect()->route('locations.users.index', $location)
            ->with('success', 'User role updated successfully.');
    }

    /**
     * Remove a user from the location.
     */
    public function destroy(Request $request, Location $location, User $user): RedirectResponse
    {
        Gate::authorize('manageUsers', $location);

        if (!$location->hasUser($user)) {
            abort(404);
        }

        $currentRole = $location->getUserRole($user);
        $currentUserRole = $location->getUserRole($request->user());

        // Prevent removing the owner
        if ($currentRole === 'owner') {
            return back()->withErrors(['user' => 'Cannot remove the owner. Transfer ownership first.']);
        }

        // Prevent non-owners from removing co-owners
        if ($currentRole === 'co_owner' && $currentUserRole !== 'owner') {
            return back()->withErrors(['user' => 'Only the owner can remove co-owners.']);
        }

        $location->removeUser($user);

        return redirect()->route('locations.users.index', $location)
            ->with('success', 'User removed successfully.');
    }

    /**
     * Transfer ownership to another user.
     */
    public function transferOwnership(Request $request, Location $location): RedirectResponse
    {
        Gate::authorize('transferOwnership', $location);

        $validated = $request->validate([
            'user_id' => 'required|exists:users,id',
        ]);

        $newOwner = User::findOrFail($validated['user_id']);

        if (!$location->hasUser($newOwner)) {
            return back()->withErrors(['user_id' => 'User must be a member of this location.']);
        }

        $currentOwner = $request->user();

        // Update the new owner's role
        $location->updateUserRole($newOwner, 'owner');

        // Demote the current owner to co-owner
        $location->updateUserRole($currentOwner, 'co_owner');

        return redirect()->route('locations.show', $location)
            ->with('success', 'Ownership transferred successfully.');
    }

    /**
     * Get available roles based on the current user's role.
     */
    private function getAvailableRoles(Location $location): array
    {
        $currentUserRole = $location->getUserRole(auth()->user());

        // Owner can assign any role except owner
        if ($currentUserRole === 'owner') {
            return ['co_owner', 'admin', 'inventory_manager', 'member'];
        }

        // Co-owner and admin can only assign admin, inventory_manager, member
        return ['admin', 'inventory_manager', 'member'];
    }
}
