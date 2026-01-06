<?php

namespace App\Policies;

use App\Models\ItemCheckout;
use App\Models\Location;
use App\Models\User;

class ItemCheckoutPolicy
{
    /**
     * Perform pre-authorization checks.
     * Global admins can perform any action on checkouts.
     */
    public function before(User $user, string $ability): ?bool
    {
        // Global admins can do anything
        if ($user->isAdmin()) {
            return true;
        }

        return null; // Fall through to specific policy method
    }

    /**
     * Determine whether the user can check in (return) the checkout.
     * 
     * Authorization rules:
     * - Global admins: can return any checkout (handled by before())
     * - Location admins: can return any checkout at their location
     * - Location inventory managers: can return any checkout at their location
     * - Location members: can only return checkouts they personally checked out
     */
    public function checkin(User $user, ItemCheckout $checkout): bool
    {
        // Get the location from the checkout's item
        $location = $checkout->item->location;

        // Check if user is suspended at this location
        if ($location->isUserSuspended($user)) {
            return false;
        }

        // Get user's role at the location
        $userRole = $location->getUserRole($user);

        // User must be a member of the location
        if (!$userRole) {
            return false;
        }

        // Admins and inventory managers can return any checkout at their location
        if ($location->userHasRole($user, 'inventory_manager')) {
            return true;
        }

        // Members can only return their own checkouts
        return $checkout->user_id === $user->id;
    }
}

