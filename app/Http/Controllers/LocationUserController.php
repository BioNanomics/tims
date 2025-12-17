<?php

namespace App\Http\Controllers;

use App\Models\Location;
use App\Models\LocationMemberAuditLog;
use App\Models\LocationPendingJoin;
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

        // Get pending email invitations
        $pendingInvitations = $location->pendingJoins()
            ->emailInvitations()
            ->pending()
            ->with('invitedBy')
            ->get();

        // Get pending join link requests
        $pendingJoinRequests = $location->pendingJoins()
            ->joinLinkRequests()
            ->where('status', 'pending')
            ->with(['user', 'joinToken'])
            ->orderBy('created_at', 'desc')
            ->get();

        // Get active join links
        $joinLinks = $location->joinTokens()
            ->valid()
            ->with('createdBy')
            ->get();

        // Get recent audit logs
        $auditLogs = $location->memberAuditLogs()
            ->with(['targetUser', 'actorUser'])
            ->orderBy('created_at', 'desc')
            ->limit(50)
            ->get();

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
                'suspended_at' => $user->pivot->suspended_at,
                'suspended_by' => $user->pivot->suspended_by,
            ]),
            'pendingInvitations' => $pendingInvitations->map(fn ($inv) => [
                'id' => $inv->id,
                'type' => 'email_invitation',
                'email' => $inv->email,
                'role' => $inv->role,
                'invited_by' => $inv->invitedBy?->name,
                'expires_at' => $inv->expires_at->toISOString(),
                'created_at' => $inv->created_at->toISOString(),
            ]),
            'pendingJoinRequests' => $pendingJoinRequests->map(fn ($req) => [
                'id' => $req->id,
                'type' => 'join_link_request',
                'user' => [
                    'id' => $req->user->id,
                    'name' => $req->user->name,
                    'email' => $req->user->email,
                    'avatar_url' => $req->user->avatar_url,
                ],
                'role' => $req->role,
                'join_token_id' => $req->join_token_id,
                'expires_at' => $req->expires_at->toISOString(),
                'created_at' => $req->created_at->toISOString(),
            ]),
            'joinLinks' => $joinLinks->map(fn ($link) => [
                'id' => $link->id,
                'token' => $link->token,
                'url' => $link->getJoinUrl(),
                'default_role' => $link->default_role,
                'expires_at' => $link->expires_at->toISOString(),
                'max_uses' => $link->max_uses,
                'uses_count' => $link->uses_count,
                'created_by' => $link->createdBy?->name,
                'created_at' => $link->created_at->toISOString(),
            ]),
            'auditLogs' => $auditLogs->map(fn ($log) => [
                'id' => $log->id,
                'action' => $log->action,
                'action_description' => $log->getActionDescription(),
                'target_user' => $log->targetUser?->name,
                'actor_user' => $log->actorUser?->name,
                'old_value' => $log->old_value,
                'new_value' => $log->new_value,
                'metadata' => $log->metadata,
                'created_at' => $log->created_at->toISOString(),
            ]),
            'availableRoles' => $this->getAvailableRolesWithLabels($location),
            'can' => [
                'manageUsers' => Gate::allows('manageUsers', $location),
                'transferOwnership' => Gate::allows('transferOwnership', $location),
                'suspendMembers' => Gate::allows('suspendMembers', $location),
                'inviteMembers' => Gate::allows('inviteMembers', $location),
                'manageJoinLinks' => Gate::allows('manageJoinLinks', $location),
                'viewMemberAuditLog' => Gate::allows('viewMemberAuditLog', $location),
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

        // Log the action
        LocationMemberAuditLog::log(
            $location,
            $request->user(),
            'member_added',
            $user,
            null,
            ['role' => $validated['role']]
        );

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

        $oldRole = $currentRole;
        $location->updateUserRole($user, $validated['role']);

        // Log the role change
        LocationMemberAuditLog::log(
            $location,
            $request->user(),
            'role_changed',
            $user,
            ['role' => $oldRole],
            ['role' => $validated['role']]
        );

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

        $removedRole = $currentRole;
        $location->removeUser($user);

        // Log the action
        LocationMemberAuditLog::log(
            $location,
            $request->user(),
            'member_removed',
            $user,
            ['role' => $removedRole]
        );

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
        $previousRole = $location->getUserRole($newOwner);

        // Update the new owner's role
        $location->updateUserRole($newOwner, 'owner');

        // Demote the current owner to co-owner
        $location->updateUserRole($currentOwner, 'co_owner');

        // Log the ownership transfer
        LocationMemberAuditLog::log(
            $location,
            $currentOwner,
            'ownership_transferred',
            $newOwner,
            ['role' => $previousRole],
            ['role' => 'owner']
        );

        // Log the current owner's demotion
        LocationMemberAuditLog::log(
            $location,
            $currentOwner,
            'role_changed',
            $currentOwner,
            ['role' => 'owner'],
            ['role' => 'co_owner']
        );

        return redirect()->route('locations.users.index', $location)
            ->with('success', 'Ownership transferred successfully.');
    }

    /**
     * Suspend a user's access to the location.
     */
    public function suspend(Request $request, Location $location, User $user): RedirectResponse
    {
        Gate::authorize('suspendMembers', $location);

        if (!$location->hasUser($user)) {
            abort(404);
        }

        $currentRole = $location->getUserRole($user);
        $currentUserRole = $location->getUserRole($request->user());

        // Cannot suspend owner
        if ($currentRole === 'owner') {
            return back()->withErrors(['user' => 'Cannot suspend the owner.']);
        }

        // Cannot suspend co-owner unless you're the owner
        if ($currentRole === 'co_owner' && $currentUserRole !== 'owner') {
            return back()->withErrors(['user' => 'Only the owner can suspend co-owners.']);
        }

        // Cannot suspend yourself
        if ($user->id === $request->user()->id) {
            return back()->withErrors(['user' => 'You cannot suspend yourself.']);
        }

        // Check if already suspended
        if ($location->isUserSuspended($user)) {
            return back()->withErrors(['user' => 'User is already suspended.']);
        }

        $location->suspendUser($user, $request->user());

        // Log the action
        LocationMemberAuditLog::log(
            $location,
            $request->user(),
            'suspended',
            $user
        );

        return redirect()->route('locations.users.index', $location)
            ->with('success', 'User suspended successfully.');
    }

    /**
     * Unsuspend a user's access to the location.
     */
    public function unsuspend(Request $request, Location $location, User $user): RedirectResponse
    {
        Gate::authorize('suspendMembers', $location);

        if (!$location->hasUser($user)) {
            abort(404);
        }

        // Check if actually suspended
        if (!$location->isUserSuspended($user)) {
            return back()->withErrors(['user' => 'User is not suspended.']);
        }

        $location->unsuspendUser($user);

        // Log the action
        LocationMemberAuditLog::log(
            $location,
            $request->user(),
            'unsuspended',
            $user
        );

        return redirect()->route('locations.users.index', $location)
            ->with('success', 'User unsuspended successfully.');
    }

    /**
     * Approve a pending join request.
     */
    public function approveJoinRequest(Request $request, Location $location, LocationPendingJoin $pendingJoin): RedirectResponse
    {
        Gate::authorize('manageUsers', $location);

        // Ensure the pending join belongs to this location
        if ($pendingJoin->location_id !== $location->id) {
            abort(404);
        }

        // Ensure it's a join link request and is pending
        if ($pendingJoin->type !== 'join_link_request' || $pendingJoin->status !== 'pending') {
            return back()->withErrors(['request' => 'This request cannot be approved.']);
        }

        // Approve the request (this also adds the user to the location and logs the action)
        $pendingJoin->approve($request->user());

        return redirect()->route('locations.users.index', $location)
            ->with('success', 'Join request approved. User has been added to the location.');
    }

    /**
     * Reject a pending join request.
     */
    public function rejectJoinRequest(Request $request, Location $location, LocationPendingJoin $pendingJoin): RedirectResponse
    {
        Gate::authorize('manageUsers', $location);

        // Ensure the pending join belongs to this location
        if ($pendingJoin->location_id !== $location->id) {
            abort(404);
        }

        // Ensure it's a join link request and is pending
        if ($pendingJoin->type !== 'join_link_request' || $pendingJoin->status !== 'pending') {
            return back()->withErrors(['request' => 'This request cannot be rejected.']);
        }

        // Reject the request (this also logs the action)
        $pendingJoin->reject($request->user());

        return redirect()->route('locations.users.index', $location)
            ->with('success', 'Join request rejected.');
    }

    /**
     * Get available roles based on the current user's role.
     * Returns an array of role keys for validation.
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

    /**
     * Get available roles with labels based on the current user's role.
     * Returns an associative array for frontend dropdowns.
     */
    private function getAvailableRolesWithLabels(Location $location): array
    {
        $allRoles = Location::getAvailableRoles();
        $availableRoleKeys = $this->getAvailableRoles($location);

        return array_filter($allRoles, function ($key) use ($availableRoleKeys) {
            return in_array($key, $availableRoleKeys);
        }, ARRAY_FILTER_USE_KEY);
    }
}
