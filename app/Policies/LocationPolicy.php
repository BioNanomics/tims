<?php

namespace App\Policies;

use App\Models\Location;
use App\Models\User;

class LocationPolicy
{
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
     * Global admins can transfer ownership at any location.
     * Location-level: only owner can transfer ownership.
     */
    public function transferOwnership(User $user, Location $location): bool
    {
        return $user->isAdmin() || $location->getUserRole($user) === 'owner';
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
}
