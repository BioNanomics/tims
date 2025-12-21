<?php

namespace App\Policies;

use App\Models\Location;
use App\Models\User;

class LocationPolicy
{
    /**
     * Perform pre-authorization checks.
     * Global admins bypass all checks except transferOwnership.
     * Suspended users are denied access (except for viewing).
     */
    public function before(User $user, string $ability, mixed $location): ?bool
    {
        // Global admins can do anything EXCEPT transfer ownership
        // Only the location owner can transfer ownership
        if ($user->isAdmin() && $ability !== 'transferOwnership') {
            return true;
        }

        // For location-specific abilities, check if user is suspended
        // Allow 'view' so suspended users can see they're suspended
        if ($location instanceof Location && $ability !== 'view' && $ability !== 'viewAny') {
            if ($location->isUserSuspended($user)) {
                return false;
            }
        }

        return null; // Fall through to specific policy method
    }

    /**
     * Determine whether the user can view any models.
     * Any authenticated user can view their own locations.
     */
    public function viewAny(User $user): bool
    {
        return true;
    }

    /**
     * Determine whether the user can view the model.
     * Global admins can view any location.
     * Regular users must be a member of the location.
     */
    public function view(User $user, Location $location): bool
    {
        return $user->isAdmin() || $location->hasUser($user);
    }

    /**
     * Determine whether the user can create models.
     * Any authenticated user can create a location.
     */
    public function create(User $user): bool
    {
        return true;
    }

    /**
     * Determine whether the user can update the model.
     * Global admins can update any location.
     * Location-level: owner, co-owner, or admin can update.
     */
    public function update(User $user, Location $location): bool
    {
        return $user->isAdmin() || $location->userHasRole($user, 'admin');
    }

    /**
     * Determine whether the user can delete the model.
     * Global admins can delete any location.
     * Location-level: only owner can delete.
     */
    public function delete(User $user, Location $location): bool
    {
        return $user->isAdmin() || $location->getUserRole($user) === 'owner';
    }

    /**
     * Determine whether the user can restore the model.
     * Global admins can restore any location.
     * Location-level: only owner can restore.
     */
    public function restore(User $user, Location $location): bool
    {
        return $user->isAdmin() || $location->getUserRole($user) === 'owner';
    }

    /**
     * Determine whether the user can permanently delete the model.
     * Global admins can force delete any location.
     * Location-level: only owner can force delete.
     */
    public function forceDelete(User $user, Location $location): bool
    {
        return $user->isAdmin() || $location->getUserRole($user) === 'owner';
    }

    /**
     * Determine whether the user can manage users in the location.
     * Global admins can manage users at any location.
     * Location-level: owner, co-owner, or admin can manage users.
     */
    public function manageUsers(User $user, Location $location): bool
    {
        return $user->isAdmin() || $location->userHasRole($user, 'admin');
    }

    /**
     * Determine whether the user can transfer ownership.
     * Only the location owner can transfer ownership.
     */
    public function transferOwnership(User $user, Location $location): bool
    {
        return $location->getUserRole($user) === 'owner';
    }

    /**
     * Determine whether the user can manage access requests.
     * Global admins can manage access requests at any location.
     * Location-level: owner or co-owner can manage access requests.
     */
    public function manageAccessRequests(User $user, Location $location): bool
    {
        return $user->isAdmin() || $location->userHasRole($user, 'co_owner');
    }

    /**
     * Determine whether the user can manage inventory.
     * Global admins can manage inventory at any location.
     * Location-level: owner, co-owner, admin, or inventory manager can manage inventory.
     */
    public function manageInventory(User $user, Location $location): bool
    {
        return $user->isAdmin() || $location->userHasRole($user, 'inventory_manager');
    }

    /**
     * Determine whether the user can create vendors.
     * Global admins can create vendors at any location.
     * Location-level: any member (including basic members) can create vendors.
     * Basic members can create local vendors and request global vendor status.
     */
    public function createVendor(User $user, Location $location): bool
    {
        return $user->isAdmin() || $location->userHasRole($user, 'member');
    }

    /**
     * Determine whether the user can adjust stock/quantities.
     * Global admins can adjust stock at ANY location.
     * Location admins (admin, co_owner, owner) can adjust stock at their location.
     */
    public function adjustStock(User $user, Location $location): bool
    {
        // Global system admins can adjust stock anywhere
        if ($user->isAdmin()) {
            return true;
        }

        // Location-level admins can adjust stock at their location
        return $location->userHasRole($user, 'admin');
    }

    /**
     * Determine whether the user can manage members (suspend, change roles, etc.).
     * Global admins can manage members at any location.
     * Location-level: owner, co-owner, or admin can manage members.
     */
    public function manageMembers(User $user, Location $location): bool
    {
        return $user->isAdmin() || $location->userHasRole($user, 'admin');
    }

    /**
     * Determine whether the user can suspend/unsuspend members.
     * Global admins can suspend members at any location.
     * Location-level: owner, co-owner, or admin can suspend members.
     */
    public function suspendMembers(User $user, Location $location): bool
    {
        return $user->isAdmin() || $location->userHasRole($user, 'admin');
    }

    /**
     * Determine whether the user can invite new members.
     * Global admins can invite members to any location.
     * Location-level: owner, co-owner, or admin can invite members.
     */
    public function inviteMembers(User $user, Location $location): bool
    {
        return $user->isAdmin() || $location->userHasRole($user, 'admin');
    }

    /**
     * Determine whether the user can create/manage join links.
     * Global admins can manage join links at any location.
     * Location-level: owner, co-owner, or admin can manage join links.
     */
    public function manageJoinLinks(User $user, Location $location): bool
    {
        return $user->isAdmin() || $location->userHasRole($user, 'admin');
    }

    /**
     * Determine whether the user can view the member audit log.
     * Global admins can view audit logs at any location.
     * Location-level: owner, co-owner, or admin can view audit logs.
     */
    public function viewMemberAuditLog(User $user, Location $location): bool
    {
        return $user->isAdmin() || $location->userHasRole($user, 'admin');
    }

    /**
     * Determine whether the user can manage categories.
     * Global admins can manage categories at any location.
     * Location-level: only owner or admin can manage categories.
     * Inventory managers and members cannot manage categories.
     */
    public function manageCategories(User $user, Location $location): bool
    {
        return $user->isAdmin() || $location->userHasRole($user, 'admin');
    }

    /**
     * Determine whether the user can manage trust relationship lifecycle.
     * This includes creating, approving, rejecting, and revoking trust relationships.
     * Global admins can manage trust relationship lifecycle at any location.
     * Location-level: only owner or co_owner can manage trust relationship lifecycle.
     * Admins, inventory managers, and members cannot manage trust relationship lifecycle.
     */
    public function manageTrustRelationshipLifecycle(User $user, Location $location): bool
    {
        return $user->isAdmin() || $location->userHasRole($user, 'co_owner');
    }

    /**
     * Determine whether the user can manage trust relationship settings and balance.
     * This includes editing settings (charge settings, emergency override, notes)
     * and creating balance adjustment requests (credit/debit).
     * Global admins can manage trust relationship settings at any location.
     * Location-level: owner, co_owner, or admin can manage trust relationship settings.
     * Inventory managers and members cannot manage trust relationship settings.
     */
    public function manageTrustRelationshipSettings(User $user, Location $location): bool
    {
        return $user->isAdmin() || $location->userHasRole($user, 'admin');
    }
}
