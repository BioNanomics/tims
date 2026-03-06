<?php

namespace Tests\Unit;

use App\Models\Location;
use App\Models\User;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class LocationTest extends TestCase
{
    use RefreshDatabase;

    // ──────────────────────────────────────────────────
    // Membership management
    // ──────────────────────────────────────────────────

    public function test_add_user_with_default_role(): void
    {
        $location = Location::factory()->create();
        $user = User::factory()->create();

        $location->addUser($user);

        $this->assertTrue($location->hasUser($user));
        $this->assertEquals('member', $location->getUserRole($user));
    }

    public function test_add_user_with_specific_role(): void
    {
        $location = Location::factory()->create();
        $user = User::factory()->create();

        $location->addUser($user, 'admin');

        $this->assertTrue($location->hasUser($user));
        $this->assertEquals('admin', $location->getUserRole($user));
    }

    public function test_add_user_as_inventory_manager(): void
    {
        $location = Location::factory()->create();
        $user = User::factory()->create();

        $location->addUser($user, 'inventory_manager');

        $this->assertTrue($location->hasUser($user));
        $this->assertEquals('inventory_manager', $location->getUserRole($user));
    }

    public function test_remove_user(): void
    {
        $location = Location::factory()->create();
        $user = User::factory()->create();
        $location->addUser($user, 'admin');

        $location->removeUser($user);

        $this->assertFalse($location->hasUser($user));
        $this->assertNull($location->getUserRole($user));
    }

    public function test_update_user_role(): void
    {
        $location = Location::factory()->create();
        $user = User::factory()->create();
        $location->addUser($user, 'member');

        $location->updateUserRole($user, 'admin');

        $this->assertEquals('admin', $location->getUserRole($user));
    }

    public function test_has_user_returns_false_for_non_member(): void
    {
        $location = Location::factory()->create();
        $user = User::factory()->create();

        $this->assertFalse($location->hasUser($user));
    }

    public function test_get_user_role_returns_null_for_non_member(): void
    {
        $location = Location::factory()->create();
        $user = User::factory()->create();

        $this->assertNull($location->getUserRole($user));
    }

    // ──────────────────────────────────────────────────
    // Role hierarchy
    // ──────────────────────────────────────────────────

    public function test_user_has_role_admin_satisfies_all_roles(): void
    {
        $location = Location::factory()->create();
        $user = User::factory()->create();
        $location->addUser($user, 'admin');

        $this->assertTrue($location->userHasRole($user, 'admin'));
        $this->assertTrue($location->userHasRole($user, 'inventory_manager'));
        $this->assertTrue($location->userHasRole($user, 'member'));
    }

    public function test_user_has_role_inventory_manager_satisfies_manager_and_member(): void
    {
        $location = Location::factory()->create();
        $user = User::factory()->create();
        $location->addUser($user, 'inventory_manager');

        $this->assertFalse($location->userHasRole($user, 'admin'));
        $this->assertTrue($location->userHasRole($user, 'inventory_manager'));
        $this->assertTrue($location->userHasRole($user, 'member'));
    }

    public function test_user_has_role_member_satisfies_only_member(): void
    {
        $location = Location::factory()->create();
        $user = User::factory()->create();
        $location->addUser($user, 'member');

        $this->assertFalse($location->userHasRole($user, 'admin'));
        $this->assertFalse($location->userHasRole($user, 'inventory_manager'));
        $this->assertTrue($location->userHasRole($user, 'member'));
    }

    public function test_user_has_role_returns_false_for_non_member(): void
    {
        $location = Location::factory()->create();
        $user = User::factory()->create();

        $this->assertFalse($location->userHasRole($user, 'member'));
    }

    public function test_is_user_suspended_returns_false_when_not_suspended(): void
    {
        $location = Location::factory()->create();
        $user = User::factory()->create();
        $location->addUser($user, 'member');

        $this->assertFalse($location->isUserSuspended($user));
    }

    public function test_suspend_user(): void
    {
        $location = Location::factory()->create();
        $user = User::factory()->create();
        $admin = User::factory()->create();
        $location->addUser($user, 'member');

        $location->suspendUser($user, $admin);

        $this->assertTrue($location->isUserSuspended($user));
    }

    public function test_unsuspend_user(): void
    {
        $location = Location::factory()->create();
        $user = User::factory()->create();
        $admin = User::factory()->create();
        $location->addUser($user, 'member');

        $location->suspendUser($user, $admin);
        $this->assertTrue($location->isUserSuspended($user));

        $location->unsuspendUser($user);
        $this->assertFalse($location->isUserSuspended($user));
    }

    // ──────────────────────────────────────────────────
    // Membership caching
    // ──────────────────────────────────────────────────

    public function test_get_user_membership_returns_pivot_data(): void
    {
        $location = Location::factory()->create();
        $user = User::factory()->create();
        $location->addUser($user, 'admin');

        $membership = $location->getUserMembership($user);

        $this->assertNotNull($membership);
        $this->assertEquals('admin', $membership->role);
    }

    public function test_get_user_membership_returns_null_for_non_member(): void
    {
        $location = Location::factory()->create();
        $user = User::factory()->create();

        $this->assertNull($location->getUserMembership($user));
    }

    public function test_clear_membership_cache(): void
    {
        $location = Location::factory()->create();
        $user = User::factory()->create();
        $location->addUser($user, 'member');

        // Populate cache
        $location->getUserMembership($user);

        // Manually update role via DB to bypass cache-clearing methods
        $location->users()->updateExistingPivot($user->id, ['role' => 'admin']);

        // Cache should still return old value
        $this->assertEquals('member', $location->getUserMembership($user)->role);

        // Clear entire cache
        Location::clearMembershipCache();

        // Now should return updated value
        $this->assertEquals('admin', $location->getUserMembership($user)->role);
    }

    public function test_clear_user_membership_cache(): void
    {
        $location = Location::factory()->create();
        $user1 = User::factory()->create();
        $user2 = User::factory()->create();
        $location->addUser($user1, 'member');
        $location->addUser($user2, 'admin');

        // Populate cache
        $location->getUserMembership($user1);
        $location->getUserMembership($user2);

        // Manually update user1's role
        $location->users()->updateExistingPivot($user1->id, ['role' => 'admin']);

        // Clear only user1's cache
        $location->clearUserMembershipCache($user1);

        // user1 should reflect new role, user2 should still be cached
        $this->assertEquals('admin', $location->getUserMembership($user1)->role);
        $this->assertEquals('admin', $location->getUserMembership($user2)->role);
    }

    // ──────────────────────────────────────────────────
    // Relationships — verify correct return types
    // ──────────────────────────────────────────────────

    public function test_users_relationship(): void
    {
        $location = Location::factory()->create();
        $this->assertInstanceOf(BelongsToMany::class, $location->users());
    }

    public function test_active_users_relationship(): void
    {
        $location = Location::factory()->create();
        $this->assertInstanceOf(BelongsToMany::class, $location->activeUsers());
    }

    public function test_suspended_users_relationship(): void
    {
        $location = Location::factory()->create();
        $this->assertInstanceOf(BelongsToMany::class, $location->suspendedUsers());
    }

    public function test_admins_relationship(): void
    {
        $location = Location::factory()->create();
        $this->assertInstanceOf(BelongsToMany::class, $location->admins());
    }

    public function test_inventory_managers_relationship(): void
    {
        $location = Location::factory()->create();
        $this->assertInstanceOf(BelongsToMany::class, $location->inventoryManagers());
    }

    public function test_members_relationship(): void
    {
        $location = Location::factory()->create();
        $this->assertInstanceOf(BelongsToMany::class, $location->members());
    }

    public function test_join_tokens_relationship(): void
    {
        $location = Location::factory()->create();
        $this->assertInstanceOf(HasMany::class, $location->joinTokens());
    }

    public function test_trust_invitation_tokens_relationship(): void
    {
        $location = Location::factory()->create();
        $this->assertInstanceOf(HasMany::class, $location->trustInvitationTokens());
    }

    public function test_pending_joins_relationship(): void
    {
        $location = Location::factory()->create();
        $this->assertInstanceOf(HasMany::class, $location->pendingJoins());
    }

    public function test_member_audit_logs_relationship(): void
    {
        $location = Location::factory()->create();
        $this->assertInstanceOf(HasMany::class, $location->memberAuditLogs());
    }

    public function test_outgoing_trust_requests_relationship(): void
    {
        $location = Location::factory()->create();
        $this->assertInstanceOf(HasMany::class, $location->outgoingTrustRequests());
    }

    public function test_incoming_trust_requests_relationship(): void
    {
        $location = Location::factory()->create();
        $this->assertInstanceOf(HasMany::class, $location->incomingTrustRequests());
    }

    public function test_trust_accounts_relationship(): void
    {
        // TrustAccount model does not yet exist; skip until it is created
        $this->markTestSkipped('TrustAccount model not yet implemented.');
    }

    public function test_categories_relationship(): void
    {
        $location = Location::factory()->create();
        $this->assertInstanceOf(HasMany::class, $location->categories());
    }

    public function test_root_categories_relationship(): void
    {
        $location = Location::factory()->create();
        $this->assertInstanceOf(HasMany::class, $location->rootCategories());
    }

    public function test_vendors_relationship(): void
    {
        $location = Location::factory()->create();
        $this->assertInstanceOf(HasMany::class, $location->vendors());
    }

    public function test_vendor_notes_relationship(): void
    {
        $location = Location::factory()->create();
        $this->assertInstanceOf(HasMany::class, $location->vendorNotes());
    }

    public function test_contacts_relationship(): void
    {
        $location = Location::factory()->create();
        $this->assertInstanceOf(HasMany::class, $location->contacts());
    }

    public function test_items_relationship(): void
    {
        $location = Location::factory()->create();
        $this->assertInstanceOf(HasMany::class, $location->items());
    }

    public function test_storage_locations_relationship(): void
    {
        $location = Location::factory()->create();
        $this->assertInstanceOf(HasMany::class, $location->storageLocations());
    }

    public function test_root_storage_locations_relationship(): void
    {
        $location = Location::factory()->create();
        $this->assertInstanceOf(HasMany::class, $location->rootStorageLocations());
    }

    public function test_outgoing_transfers_relationship(): void
    {
        $location = Location::factory()->create();
        $this->assertInstanceOf(HasMany::class, $location->outgoingTransfers());
    }

    public function test_incoming_transfers_relationship(): void
    {
        $location = Location::factory()->create();
        $this->assertInstanceOf(HasMany::class, $location->incomingTransfers());
    }

    public function test_shopping_list_items_relationship(): void
    {
        $location = Location::factory()->create();
        $this->assertInstanceOf(HasMany::class, $location->shoppingListItems());
    }

    public function test_purchase_orders_relationship(): void
    {
        $location = Location::factory()->create();
        $this->assertInstanceOf(HasMany::class, $location->purchaseOrders());
    }

    // ──────────────────────────────────────────────────
    // Relationship filtering behavior
    // ──────────────────────────────────────────────────

    public function test_active_users_excludes_suspended(): void
    {
        $location = Location::factory()->create();
        $activeUser = User::factory()->create();
        $suspendedUser = User::factory()->create();
        $admin = User::factory()->create();
        $location->addUser($activeUser, 'member');
        $location->addUser($suspendedUser, 'member');
        $location->addUser($admin, 'admin');

        $location->suspendUser($suspendedUser, $admin);

        $activeUsers = $location->activeUsers()->get();
        $this->assertTrue($activeUsers->contains($activeUser));
        $this->assertTrue($activeUsers->contains($admin));
        $this->assertFalse($activeUsers->contains($suspendedUser));
    }

    public function test_suspended_users_only_returns_suspended(): void
    {
        $location = Location::factory()->create();
        $activeUser = User::factory()->create();
        $suspendedUser = User::factory()->create();
        $admin = User::factory()->create();
        $location->addUser($activeUser, 'member');
        $location->addUser($suspendedUser, 'member');
        $location->addUser($admin, 'admin');

        $location->suspendUser($suspendedUser, $admin);

        $suspendedUsers = $location->suspendedUsers()->get();
        $this->assertFalse($suspendedUsers->contains($activeUser));
        $this->assertFalse($suspendedUsers->contains($admin));
        $this->assertTrue($suspendedUsers->contains($suspendedUser));
    }

    public function test_admins_only_returns_admin_role(): void
    {
        $location = Location::factory()->create();
        $admin = User::factory()->create();
        $manager = User::factory()->create();
        $member = User::factory()->create();
        $location->addUser($admin, 'admin');
        $location->addUser($manager, 'inventory_manager');
        $location->addUser($member, 'member');

        $admins = $location->admins()->get();
        $this->assertCount(1, $admins);
        $this->assertTrue($admins->contains($admin));
    }

    public function test_inventory_managers_only_returns_inventory_manager_role(): void
    {
        $location = Location::factory()->create();
        $admin = User::factory()->create();
        $manager = User::factory()->create();
        $member = User::factory()->create();
        $location->addUser($admin, 'admin');
        $location->addUser($manager, 'inventory_manager');
        $location->addUser($member, 'member');

        $managers = $location->inventoryManagers()->get();
        $this->assertCount(1, $managers);
        $this->assertTrue($managers->contains($manager));
    }

    public function test_members_only_returns_member_role(): void
    {
        $location = Location::factory()->create();
        $admin = User::factory()->create();
        $manager = User::factory()->create();
        $member = User::factory()->create();
        $location->addUser($admin, 'admin');
        $location->addUser($manager, 'inventory_manager');
        $location->addUser($member, 'member');

        $members = $location->members()->get();
        $this->assertCount(1, $members);
        $this->assertTrue($members->contains($member));
    }

    // ──────────────────────────────────────────────────
    // Static methods
    // ──────────────────────────────────────────────────

    public function test_validation_rules_returns_expected_keys(): void
    {
        $rules = Location::validationRules();

        $this->assertIsArray($rules);
        $this->assertArrayHasKey('name', $rules);
        $this->assertArrayHasKey('description', $rules);
        $this->assertArrayHasKey('contact_email', $rules);
        $this->assertArrayHasKey('contact_phone', $rules);
    }

    public function test_get_available_roles_returns_expected_roles(): void
    {
        $roles = Location::getAvailableRoles();

        $this->assertIsArray($roles);
        $this->assertArrayHasKey('admin', $roles);
        $this->assertArrayHasKey('inventory_manager', $roles);
        $this->assertArrayHasKey('member', $roles);
        $this->assertCount(3, $roles);
    }

    public function test_get_role_hierarchy_returns_correct_levels(): void
    {
        $hierarchy = Location::getRoleHierarchy();

        $this->assertIsArray($hierarchy);
        $this->assertEquals(3, $hierarchy['admin']);
        $this->assertEquals(2, $hierarchy['inventory_manager']);
        $this->assertEquals(1, $hierarchy['member']);
        $this->assertGreaterThan($hierarchy['inventory_manager'], $hierarchy['admin']);
        $this->assertGreaterThan($hierarchy['member'], $hierarchy['inventory_manager']);
    }

    // ──────────────────────────────────────────────────
    // SoftDeletes
    // ──────────────────────────────────────────────────

    public function test_location_uses_soft_deletes(): void
    {
        $location = Location::factory()->create();

        $location->delete();

        $this->assertSoftDeleted('locations', ['id' => $location->id]);
        $this->assertNotNull(Location::withTrashed()->find($location->id));
    }
}
