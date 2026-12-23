<?php

namespace App\Policies;

use App\Models\Location;
use App\Models\TrustRelationship;
use App\Models\User;

class LocationPolicy
{
    /**
     * Perform pre-authorization checks.
     * Global admins bypass all checks.
     * Suspended members are denied every location ability except viewAny.
     */
    public function before(User $user, string $ability, mixed $location): ?bool
    {
        // Global admins can do anything
        if ($user->isAdmin()) {
            return true;
        }

        // A suspended member gets no location ability, including 'view'. The
        // location.not-suspended middleware tells them they are suspended.
        // browseInventory is the exception: $location is the location being browsed, and
        // access comes from the user's other, active memberships (see browseInventory()).
        // Being suspended at the target must not block browsing it through a trusted location.
        if ($location instanceof Location && ! in_array($ability, ['viewAny', 'browseInventory'], true)) {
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
     * Location-level: admin can update.
     */
    public function update(User $user, Location $location): bool
    {
        return $user->isAdmin() || $location->userHasRole($user, 'admin');
    }

    /**
     * Determine whether the user can delete the model.
     * Global admins can delete any location.
     * Location-level: admin can delete.
     */
    public function delete(User $user, Location $location): bool
    {
        return $user->isAdmin() || $location->userHasRole($user, 'admin');
    }

    /**
     * Determine whether the user can restore the model.
     * Global admins can restore any location.
     * Location-level: admin can restore.
     */
    public function restore(User $user, Location $location): bool
    {
        return $user->isAdmin() || $location->userHasRole($user, 'admin');
    }

    /**
     * Determine whether the user can permanently delete the model.
     * Global admins can force delete any location.
     * Location-level: admin can force delete.
     */
    public function forceDelete(User $user, Location $location): bool
    {
        return $user->isAdmin() || $location->userHasRole($user, 'admin');
    }

    /**
     * Determine whether the user can manage users in the location.
     * Global admins can manage users at any location.
     * Location-level: admin can manage users.
     */
    public function manageUsers(User $user, Location $location): bool
    {
        return $user->isAdmin() || $location->userHasRole($user, 'admin');
    }

    /**
     * Determine whether the user can manage access requests.
     * Global admins can manage access requests at any location.
     * Location-level: admin can manage access requests.
     */
    public function manageAccessRequests(User $user, Location $location): bool
    {
        return $user->isAdmin() || $location->userHasRole($user, 'admin');
    }

    /**
     * Determine whether the user can manage inventory.
     * Global admins can manage inventory at any location.
     * Location-level: inventory_manager and above can manage inventory.
     */
    public function manageInventory(User $user, Location $location): bool
    {
        return $user->isAdmin() || $location->userHasRole($user, 'inventory_manager');
    }

    /**
     * Determine whether the user can create vendors.
     * Global admins can create vendors at any location.
     * Location-level: inventory_manager role or higher (inventory_manager, admin, co_owner, owner) can create vendors.
     * Members cannot create vendors.
     */
    public function createVendor(User $user, Location $location): bool
    {
        return $user->isAdmin() || $location->userHasRole($user, 'inventory_manager');
    }

    /**
     * Determine whether the user can view private vendor data (contacts and notes).
     * Global admins can view private vendor data at any location.
     * Location-level: inventory_manager role or higher can view private vendor data.
     * Members cannot view private vendor data.
     */
    public function viewVendorPrivateData(User $user, Location $location): bool
    {
        return $user->isAdmin() || $location->userHasRole($user, 'inventory_manager');
    }

    /**
     * Determine whether the user can adjust stock/quantities.
     * Global admins can adjust stock at ANY location.
     * Location-level: all members can adjust stock.
     */
    public function adjustStock(User $user, Location $location): bool
    {
        // Global system admins can adjust stock anywhere
        if ($user->isAdmin()) {
            return true;
        }

        // All location members can adjust stock
        return $location->userHasRole($user, 'member');
    }

    /**
     * Determine whether the user can checkout/checkin items.
     * Global admins can checkout items at any location.
     * Location-level: member role and above can checkout items.
     */
    public function checkoutItems(User $user, Location $location): bool
    {
        return $user->isAdmin() || $location->userHasRole($user, 'member');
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
     * Location-level: inventory_manager and above can manage categories.
     */
    public function manageCategories(User $user, Location $location): bool
    {
        return $user->isAdmin() || $location->userHasRole($user, 'inventory_manager');
    }

    /**
     * Determine whether the user can view transfers.
     * Global admins can view transfers at any location.
     * Location-level: inventory_manager and above can view transfers.
     * Members (level 1) cannot view transfers.
     */
    public function viewTransfers(User $user, Location $location): bool
    {
        return $user->isAdmin() || $location->userHasRole($user, 'inventory_manager');
    }

    /**
     * Determine whether the user can view trust relationships.
     * Global admins can view trust relationships at any location.
     * Location-level: inventory_manager and above can view trust relationships.
     * Members (level 1) cannot view trust relationships.
     */
    public function viewTrustRelationships(User $user, Location $location): bool
    {
        return $user->isAdmin() || $location->userHasRole($user, 'inventory_manager');
    }

    /**
     * Determine whether the user can manage trust relationship lifecycle.
     * This includes creating, approving, rejecting, and revoking trust relationships.
     * Global admins can manage trust relationship lifecycle at any location.
     * Location-level: admin can manage trust relationship lifecycle.
     */
    public function manageTrustRelationshipLifecycle(User $user, Location $location): bool
    {
        return $user->isAdmin() || $location->userHasRole($user, 'admin');
    }

    /**
     * Determine whether the user can view trust relationship settings (read-only).
     * This includes viewing charge settings, emergency override, notes, and balance.
     * Global admins can view trust relationship settings at any location.
     * Location-level: inventory_manager and above can view trust relationship settings.
     */
    public function viewTrustRelationshipSettings(User $user, Location $location): bool
    {
        return $user->isAdmin() || $location->userHasRole($user, 'inventory_manager');
    }

    /**
     * Determine whether the user can manage trust relationship settings and balance.
     * This includes editing settings (charge settings, emergency override, notes)
     * and creating balance adjustment requests (credit/debit).
     * Global admins can manage trust relationship settings at any location.
     * Location-level: admin can manage trust relationship settings.
     */
    public function manageTrustRelationshipSettings(User $user, Location $location): bool
    {
        return $user->isAdmin() || $location->userHasRole($user, 'admin');
    }

    /**
     * Determine whether the user can manage storage locations.
     * Global admins can manage storage locations at any location.
     * Location-level: inventory_manager and above can manage storage locations.
     */
    public function manageStorageLocations(User $user, Location $location): bool
    {
        return $user->isAdmin() || $location->userHasRole($user, 'inventory_manager');
    }

    /**
     * Determine whether the user can browse a location's inventory via trust relationship.
     * User must:
     * 1. Belong to a location that has an active trust relationship with the target location
     * 2. The target location must have granted `allow_inventory_browsing` to the user's location
     * 3. User must have at least inventory_manager role at their location
     *
     * This matches the exact logic in HandleInertiaRequests::getTrustedLocations()
     */
    public function browseInventory(User $user, Location $targetLocation): bool
    {
        // Global admins can browse any inventory
        if ($user->isAdmin()) {
            return true;
        }

        // Get all locations where user is at least inventory_manager (and not suspended)
        $userLocationIds = $user->activeLocations()
            ->wherePivotIn('role', ['admin', 'inventory_manager'])
            ->pluck('locations.id');

        if ($userLocationIds->isEmpty()) {
            return false;
        }

        // Find trusted locations that have granted inventory browsing
        return TrustRelationship::locationIdsBrowsableBy($userLocationIds)
            ->contains($targetLocation->id);
    }

    /**
     * Determine whether the user can view the shopping list.
     * Global admins can view shopping lists at any location.
     * Location-level: member role and above can view shopping lists.
     */
    public function viewShoppingList(User $user, Location $location): bool
    {
        return $user->isAdmin() || $location->userHasRole($user, 'member');
    }

    /**
     * Determine whether the user can manage the shopping list (add items).
     * Global admins can manage shopping lists at any location.
     * Location-level: member role and above can manage shopping lists.
     */
    public function manageShoppingList(User $user, Location $location): bool
    {
        return $user->isAdmin() || $location->userHasRole($user, 'member');
    }

    /**
     * Determine whether the user can delete items from the shopping list.
     * Global admins can delete shopping list items at any location.
     * Location-level: inventory_manager role and above can delete shopping list items.
     */
    public function deleteShoppingListItems(User $user, Location $location): bool
    {
        return $user->isAdmin() || $location->userHasRole($user, 'inventory_manager');
    }

    /**
     * Determine whether the user can view purchase orders.
     * Global admins can view purchase orders at any location.
     * Location-level: member role and above can view purchase orders.
     */
    public function viewPurchaseOrders(User $user, Location $location): bool
    {
        return $user->isAdmin() || $location->userHasRole($user, 'member');
    }

    /**
     * Determine whether the user can manage purchase orders (create/edit/receive).
     * Global admins can manage purchase orders at any location.
     * Location-level: inventory_manager role and above can manage purchase orders.
     */
    public function managePurchaseOrders(User $user, Location $location): bool
    {
        return $user->isAdmin() || $location->userHasRole($user, 'inventory_manager');
    }

    /**
     * Determine whether the user can view the team's finances (accounts, categories, mapping).
     * Location-level: member role and above.
     */
    public function viewFinances(User $user, Location $location): bool
    {
        return $user->isAdmin() || $location->userHasRole($user, 'member');
    }

    /**
     * Determine whether the user can edit the team's finance accounts, categories and mapping.
     * Location-level: inventory_manager role and above.
     */
    public function manageFinances(User $user, Location $location): bool
    {
        return $user->isAdmin() || $location->userHasRole($user, 'inventory_manager');
    }
}
