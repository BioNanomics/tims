<?php

namespace Tests\Unit\Policies;

use App\Models\Location;
use App\Models\TrustRelationship;
use App\Models\User;
use App\Policies\LocationPolicy;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class LocationPolicyTest extends TestCase
{
    use RefreshDatabase;

    private LocationPolicy $policy;

    protected function setUp(): void
    {
        parent::setUp();
        $this->policy = new LocationPolicy();
    }

    // ──────────────────────────────────────────────────
    // before() — admin bypass
    // ──────────────────────────────────────────────────

    public function test_before_global_admin_bypasses_all_checks(): void
    {
        $admin = User::factory()->create(['is_admin' => true]);
        $location = Location::factory()->create();

        $result = $this->policy->before($admin, 'manageUsers', $location);

        $this->assertTrue($result);
    }

    public function test_before_global_admin_bypasses_even_when_not_member(): void
    {
        $admin = User::factory()->create(['is_admin' => true]);
        $location = Location::factory()->create();

        $result = $this->policy->before($admin, 'delete', $location);

        $this->assertTrue($result);
    }

    // ──────────────────────────────────────────────────
    // before() — suspended user blocking
    // ──────────────────────────────────────────────────

    public function test_before_suspended_user_is_blocked(): void
    {
        $user = User::factory()->create();
        $location = Location::factory()->create();
        $location->addUser($user, 'admin');
        $location->users()->updateExistingPivot($user->id, ['suspended_at' => now()]);
        Location::clearMembershipCache();

        $result = $this->policy->before($user, 'manageUsers', $location);

        $this->assertFalse($result);
    }

    public function test_before_leaves_browse_inventory_to_the_ability_for_suspended_user(): void
    {
        $user = User::factory()->create();
        $location = Location::factory()->create();
        $location->addUser($user, 'member');
        $location->users()->updateExistingPivot($user->id, ['suspended_at' => now()]);
        Location::clearMembershipCache();

        // browseInventory() decides from the user's active memberships at other locations.
        $this->assertNull($this->policy->before($user, 'browseInventory', $location));
    }

    public function test_before_suspended_user_cannot_view(): void
    {
        $user = User::factory()->create();
        $location = Location::factory()->create();
        $location->addUser($user, 'member');
        $location->users()->updateExistingPivot($user->id, ['suspended_at' => now()]);
        Location::clearMembershipCache();

        $result = $this->policy->before($user, 'view', $location);

        $this->assertFalse($result);
    }

    public function test_before_suspended_user_can_still_view_any(): void
    {
        $user = User::factory()->create();
        $location = Location::factory()->create();
        $location->addUser($user, 'member');
        $location->users()->updateExistingPivot($user->id, ['suspended_at' => now()]);
        Location::clearMembershipCache();

        $result = $this->policy->before($user, 'viewAny', $location);

        $this->assertNull($result);
    }

    public function test_before_non_admin_non_suspended_falls_through(): void
    {
        $user = User::factory()->create();
        $location = Location::factory()->create();
        $location->addUser($user, 'member');

        $result = $this->policy->before($user, 'manageInventory', $location);

        $this->assertNull($result);
    }

    // ──────────────────────────────────────────────────
    // viewAny / create — always allowed
    // ──────────────────────────────────────────────────

    public function test_any_authenticated_user_can_view_any(): void
    {
        $user = User::factory()->create();

        $this->assertTrue($this->policy->viewAny($user));
    }

    public function test_any_authenticated_user_can_create(): void
    {
        $user = User::factory()->create();

        $this->assertTrue($this->policy->create($user));
    }

    // ──────────────────────────────────────────────────
    // view — requires membership
    // ──────────────────────────────────────────────────

    public function test_view_allowed_for_member(): void
    {
        $user = User::factory()->create();
        $location = Location::factory()->create();
        $location->addUser($user, 'member');

        $this->assertTrue($this->policy->view($user, $location));
    }

    public function test_view_allowed_for_global_admin_even_without_membership(): void
    {
        $admin = User::factory()->create(['is_admin' => true]);
        $location = Location::factory()->create();

        $this->assertTrue($this->policy->view($admin, $location));
    }

    public function test_view_denied_for_non_member(): void
    {
        $user = User::factory()->create();
        $location = Location::factory()->create();

        $this->assertFalse($this->policy->view($user, $location));
    }

    // ──────────────────────────────────────────────────
    // Admin-required methods
    // (update, delete, restore, forceDelete, manageUsers,
    //  manageAccessRequests, manageMembers, suspendMembers,
    //  inviteMembers, manageJoinLinks, viewMemberAuditLog,
    //  manageTrustRelationshipLifecycle, manageTrustRelationshipSettings)
    // ──────────────────────────────────────────────────

    #[DataProvider('adminRequiredMethodsProvider')]
    public function test_admin_required_methods_allowed_for_location_admin(string $method): void
    {
        $user = User::factory()->create();
        $location = Location::factory()->create();
        $location->addUser($user, 'admin');

        $this->assertTrue($this->policy->$method($user, $location));
    }

    #[DataProvider('adminRequiredMethodsProvider')]
    public function test_admin_required_methods_denied_for_inventory_manager(string $method): void
    {
        $user = User::factory()->create();
        $location = Location::factory()->create();
        $location->addUser($user, 'inventory_manager');

        $this->assertFalse($this->policy->$method($user, $location));
    }

    #[DataProvider('adminRequiredMethodsProvider')]
    public function test_admin_required_methods_denied_for_member(string $method): void
    {
        $user = User::factory()->create();
        $location = Location::factory()->create();
        $location->addUser($user, 'member');

        $this->assertFalse($this->policy->$method($user, $location));
    }

    #[DataProvider('adminRequiredMethodsProvider')]
    public function test_admin_required_methods_denied_for_non_member(string $method): void
    {
        $user = User::factory()->create();
        $location = Location::factory()->create();

        $this->assertFalse($this->policy->$method($user, $location));
    }

    public static function adminRequiredMethodsProvider(): array
    {
        return [
            'update' => ['update'],
            'delete' => ['delete'],
            'restore' => ['restore'],
            'forceDelete' => ['forceDelete'],
            'manageUsers' => ['manageUsers'],
            'manageAccessRequests' => ['manageAccessRequests'],
            'manageMembers' => ['manageMembers'],
            'suspendMembers' => ['suspendMembers'],
            'inviteMembers' => ['inviteMembers'],
            'manageJoinLinks' => ['manageJoinLinks'],
            'viewMemberAuditLog' => ['viewMemberAuditLog'],
            'manageTrustRelationshipLifecycle' => ['manageTrustRelationshipLifecycle'],
            'manageTrustRelationshipSettings' => ['manageTrustRelationshipSettings'],
        ];
    }

    // ──────────────────────────────────────────────────
    // Inventory-manager-required methods
    // (manageInventory, createVendor, viewVendorPrivateData,
    //  manageCategories, viewTransfers, viewTrustRelationships,
    //  viewTrustRelationshipSettings, manageStorageLocations,
    //  deleteShoppingListItems, managePurchaseOrders)
    // ──────────────────────────────────────────────────

    #[DataProvider('inventoryManagerRequiredMethodsProvider')]
    public function test_inventory_manager_methods_allowed_for_inventory_manager(string $method): void
    {
        $user = User::factory()->create();
        $location = Location::factory()->create();
        $location->addUser($user, 'inventory_manager');

        $this->assertTrue($this->policy->$method($user, $location));
    }

    #[DataProvider('inventoryManagerRequiredMethodsProvider')]
    public function test_inventory_manager_methods_allowed_for_admin(string $method): void
    {
        $user = User::factory()->create();
        $location = Location::factory()->create();
        $location->addUser($user, 'admin');

        $this->assertTrue($this->policy->$method($user, $location));
    }

    #[DataProvider('inventoryManagerRequiredMethodsProvider')]
    public function test_inventory_manager_methods_denied_for_member(string $method): void
    {
        $user = User::factory()->create();
        $location = Location::factory()->create();
        $location->addUser($user, 'member');

        $this->assertFalse($this->policy->$method($user, $location));
    }

    #[DataProvider('inventoryManagerRequiredMethodsProvider')]
    public function test_inventory_manager_methods_denied_for_non_member(string $method): void
    {
        $user = User::factory()->create();
        $location = Location::factory()->create();

        $this->assertFalse($this->policy->$method($user, $location));
    }

    public static function inventoryManagerRequiredMethodsProvider(): array
    {
        return [
            'manageInventory' => ['manageInventory'],
            'createVendor' => ['createVendor'],
            'viewVendorPrivateData' => ['viewVendorPrivateData'],
            'manageCategories' => ['manageCategories'],
            'viewTransfers' => ['viewTransfers'],
            'viewTrustRelationships' => ['viewTrustRelationships'],
            'viewTrustRelationshipSettings' => ['viewTrustRelationshipSettings'],
            'manageStorageLocations' => ['manageStorageLocations'],
            'deleteShoppingListItems' => ['deleteShoppingListItems'],
            'managePurchaseOrders' => ['managePurchaseOrders'],
        ];
    }

    // ──────────────────────────────────────────────────
    // Member-required methods
    // (adjustStock, checkoutItems, viewShoppingList,
    //  manageShoppingList, viewPurchaseOrders)
    // ──────────────────────────────────────────────────

    #[DataProvider('memberRequiredMethodsProvider')]
    public function test_member_methods_allowed_for_member(string $method): void
    {
        $user = User::factory()->create();
        $location = Location::factory()->create();
        $location->addUser($user, 'member');

        $this->assertTrue($this->policy->$method($user, $location));
    }

    #[DataProvider('memberRequiredMethodsProvider')]
    public function test_member_methods_allowed_for_inventory_manager(string $method): void
    {
        $user = User::factory()->create();
        $location = Location::factory()->create();
        $location->addUser($user, 'inventory_manager');

        $this->assertTrue($this->policy->$method($user, $location));
    }

    #[DataProvider('memberRequiredMethodsProvider')]
    public function test_member_methods_allowed_for_admin(string $method): void
    {
        $user = User::factory()->create();
        $location = Location::factory()->create();
        $location->addUser($user, 'admin');

        $this->assertTrue($this->policy->$method($user, $location));
    }

    #[DataProvider('memberRequiredMethodsProvider')]
    public function test_member_methods_denied_for_non_member(string $method): void
    {
        $user = User::factory()->create();
        $location = Location::factory()->create();

        $this->assertFalse($this->policy->$method($user, $location));
    }

    public static function memberRequiredMethodsProvider(): array
    {
        return [
            'adjustStock' => ['adjustStock'],
            'checkoutItems' => ['checkoutItems'],
            'viewShoppingList' => ['viewShoppingList'],
            'manageShoppingList' => ['manageShoppingList'],
            'viewPurchaseOrders' => ['viewPurchaseOrders'],
        ];
    }

    // ──────────────────────────────────────────────────
    // browseInventory — trust relationship logic
    // ──────────────────────────────────────────────────

    public function test_browse_inventory_allowed_for_global_admin(): void
    {
        $admin = User::factory()->create(['is_admin' => true]);
        $targetLocation = Location::factory()->create();

        $this->assertTrue($this->policy->browseInventory($admin, $targetLocation));
    }

    public function test_browse_inventory_denied_for_user_without_inventory_manager_role(): void
    {
        $user = User::factory()->create();
        $userLocation = Location::factory()->create();
        $userLocation->addUser($user, 'member');

        $targetLocation = Location::factory()->create();

        TrustRelationship::factory()->approved()->create([
            'requester_location_id' => $userLocation->id,
            'requested_location_id' => $targetLocation->id,
            'requested_allow_inventory_browsing' => true,
        ]);

        $this->assertFalse($this->policy->browseInventory($user, $targetLocation));
    }

    public function test_browse_inventory_allowed_via_requester_side_trust(): void
    {
        $user = User::factory()->create();
        $userLocation = Location::factory()->create();
        $userLocation->addUser($user, 'inventory_manager');

        $targetLocation = Location::factory()->create();

        TrustRelationship::factory()->approved()->create([
            'requester_location_id' => $userLocation->id,
            'requested_location_id' => $targetLocation->id,
            'requested_allow_inventory_browsing' => true,
        ]);

        $this->assertTrue($this->policy->browseInventory($user, $targetLocation));
    }

    public function test_browse_inventory_allowed_via_requested_side_trust(): void
    {
        $user = User::factory()->create();
        $userLocation = Location::factory()->create();
        $userLocation->addUser($user, 'inventory_manager');

        $targetLocation = Location::factory()->create();

        TrustRelationship::factory()->approved()->create([
            'requester_location_id' => $targetLocation->id,
            'requested_location_id' => $userLocation->id,
            'requester_allow_inventory_browsing' => true,
        ]);

        $this->assertTrue($this->policy->browseInventory($user, $targetLocation));
    }

    public function test_browse_inventory_denied_when_browsing_not_enabled(): void
    {
        $user = User::factory()->create();
        $userLocation = Location::factory()->create();
        $userLocation->addUser($user, 'inventory_manager');

        $targetLocation = Location::factory()->create();

        TrustRelationship::factory()->approved()->create([
            'requester_location_id' => $userLocation->id,
            'requested_location_id' => $targetLocation->id,
            'requested_allow_inventory_browsing' => false,
        ]);

        $this->assertFalse($this->policy->browseInventory($user, $targetLocation));
    }

    public function test_browse_inventory_denied_for_revoked_trust(): void
    {
        $user = User::factory()->create();
        $userLocation = Location::factory()->create();
        $userLocation->addUser($user, 'inventory_manager');

        $targetLocation = Location::factory()->create();

        TrustRelationship::factory()->revoked()->create([
            'requester_location_id' => $userLocation->id,
            'requested_location_id' => $targetLocation->id,
            'requested_allow_inventory_browsing' => true,
        ]);

        $this->assertFalse($this->policy->browseInventory($user, $targetLocation));
    }

    public function test_browse_inventory_denied_for_pending_trust(): void
    {
        $user = User::factory()->create();
        $userLocation = Location::factory()->create();
        $userLocation->addUser($user, 'inventory_manager');

        $targetLocation = Location::factory()->create();

        TrustRelationship::factory()->create([
            'requester_location_id' => $userLocation->id,
            'requested_location_id' => $targetLocation->id,
            'requested_allow_inventory_browsing' => true,
        ]);

        $this->assertFalse($this->policy->browseInventory($user, $targetLocation));
    }

    public function test_browse_inventory_denied_for_non_member(): void
    {
        $user = User::factory()->create();
        $targetLocation = Location::factory()->create();

        $this->assertFalse($this->policy->browseInventory($user, $targetLocation));
    }

    public function test_browse_inventory_allowed_for_admin_role_via_trust(): void
    {
        $user = User::factory()->create();
        $userLocation = Location::factory()->create();
        $userLocation->addUser($user, 'admin');

        $targetLocation = Location::factory()->create();

        TrustRelationship::factory()->approved()->create([
            'requester_location_id' => $userLocation->id,
            'requested_location_id' => $targetLocation->id,
            'requested_allow_inventory_browsing' => true,
        ]);

        $this->assertTrue($this->policy->browseInventory($user, $targetLocation));
    }

    public function test_browse_inventory_denied_when_wrong_side_allows_browsing(): void
    {
        $user = User::factory()->create();
        $userLocation = Location::factory()->create();
        $userLocation->addUser($user, 'inventory_manager');

        $targetLocation = Location::factory()->create();

        // User's location is requester, but requester_allow is set (wrong side)
        // The target (requested) needs to grant browsing via requested_allow_inventory_browsing
        TrustRelationship::factory()->approved()->create([
            'requester_location_id' => $userLocation->id,
            'requested_location_id' => $targetLocation->id,
            'requester_allow_inventory_browsing' => true,
            'requested_allow_inventory_browsing' => false,
        ]);

        $this->assertFalse($this->policy->browseInventory($user, $targetLocation));
    }
}
