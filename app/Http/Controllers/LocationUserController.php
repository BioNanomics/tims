<?php

namespace App\Http\Controllers;

use App\Models\Location;
use App\Models\LocationMemberAuditLog;
use App\Models\LocationPendingJoin;
use App\Models\User;
use App\Notifications\LocationMemberInvitationNotification;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Notification;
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
            // Use CASE WHEN for database-agnostic role ordering
            $query->orderByRaw("CASE location_user.role
                WHEN 'admin' THEN 1
                WHEN 'inventory_manager' THEN 2
                WHEN 'member' THEN 3
                ELSE 4 END");
        }]);

        // Get pending email invitations
        $pendingInvitations = $location->pendingJoins()
            ->emailInvitations()
            ->pending()
            ->with('invitedBy')
            ->get();

        // Get pending join link requests (uses pending() scope to filter expired)
        $pendingJoinRequests = $location->pendingJoins()
            ->joinLinkRequests()
            ->pending()
            ->with(['user', 'joinToken'])
            ->orderBy('created_at', 'desc')
            ->get();

        // Active join links, only for people who can manage them: anyone with one can sign up (#255).
        $joinLinks = Gate::allows('manageJoinLinks', $location)
            ? $location->joinTokens()->valid()->with('createdBy')->get()
            : collect();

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
     * Unified add member endpoint - checks if email exists and routes to appropriate workflow.
     * If email exists: adds user directly to location
     * If email doesn't exist: sends invitation email
     */
    public function addMember(Request $request, Location $location): RedirectResponse
    {
        // Check if user has either permission (inviteMembers OR manageUsers)
        if (!Gate::allows('inviteMembers', $location) && !Gate::allows('manageUsers', $location)) {
            abort(403);
        }

        $validated = $request->validate([
            'email' => 'required|email|max:255',
            'role' => ['required', Rule::in(['admin', 'inventory_manager', 'member'])],
            'custom_message' => 'nullable|string|max:500',
        ]);

        $email = strtolower($validated['email']);
        $existingUser = User::where('email', $email)->first();

        // Check if user is already a member
        if ($existingUser && $location->hasUser($existingUser)) {
            return back()->withErrors(['email' => 'This user is already a member of this location.']);
        }

        // If user exists in TIMS, add them directly (requires manageUsers permission)
        if ($existingUser) {
            Gate::authorize('manageUsers', $location);

            $location->addUser($existingUser, $validated['role']);

            // Log the action
            LocationMemberAuditLog::log(
                $location,
                $request->user(),
                'member_added',
                $existingUser,
                null,
                ['role' => $validated['role']]
            );

            return redirect()->route('locations.users.index', $location)
                ->with('success', 'User added successfully.');
        }

        // If user doesn't exist, send invitation (requires inviteMembers permission)
        Gate::authorize('inviteMembers', $location);

        // Check for pending invitation
        $pendingInvitation = LocationPendingJoin::where('location_id', $location->id)
            ->byEmail($email)
            ->pending()
            ->first();

        if ($pendingInvitation) {
            return back()->withErrors(['email' => 'An invitation has already been sent to this email.']);
        }

        // Create the invitation
        $invitation = LocationPendingJoin::create([
            'location_id' => $location->id,
            'type' => 'email_invitation',
            'email' => $email,
            'token' => LocationPendingJoin::generateToken(),
            'invited_by_user_id' => $request->user()->id,
            'user_id' => null, // User doesn't exist yet
            'role' => $validated['role'],
            'custom_message' => $validated['custom_message'],
            'expires_at' => now()->addDays(7),
        ]);

        // Send notification email
        try {
            // For non-users, we'll send a mail notification to the email
            Notification::route('mail', $email)
                ->notify(new LocationMemberInvitationNotification($invitation));
        } catch (\Throwable $e) {
            // Log the error but don't fail the invitation creation
            Log::channel('notifications')->error('Failed to send location member invitation notification', [
                'invitation_id' => $invitation->id,
                'location_id' => $location->id,
                'email' => $email,
                'error' => $e->getMessage(),
                'trace' => $e->getTraceAsString(),
            ]);

            // Still show success since the invitation was created
            return redirect()->route('locations.users.index', $location)
                ->with('warning', 'Invitation created but notification email may not have been sent.');
        }

        // Log the action
        LocationMemberAuditLog::log(
            $location,
            $request->user(),
            'invited',
            null,
            null,
            ['email' => $email, 'role' => $validated['role']]
        );

        return redirect()->route('locations.users.index', $location)
            ->with('success', 'Invitation sent successfully.');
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

        $validated = $request->validate([
            'role' => ['required', Rule::in($this->getAvailableRoles($location))],
        ]);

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

        $removedRole = $location->getUserRole($user);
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
     * Suspend a user's access to the location.
     */
    public function suspend(Request $request, Location $location, User $user): RedirectResponse
    {
        Gate::authorize('suspendMembers', $location);

        if (!$location->hasUser($user)) {
            abort(404);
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

        // Ensure it's a join link request and is valid (pending and not expired)
        if ($pendingJoin->type !== 'join_link_request' || !$pendingJoin->isValid()) {
            return back()->withErrors(['request' => 'This request cannot be approved. It may have expired or already been processed.']);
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

        // Ensure it's a join link request and is valid (pending and not expired)
        if ($pendingJoin->type !== 'join_link_request' || !$pendingJoin->isValid()) {
            return back()->withErrors(['request' => 'This request cannot be rejected. It may have expired or already been processed.']);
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
        // All admins can assign any role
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
