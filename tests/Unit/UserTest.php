<?php

namespace Tests\Unit;

use App\Models\AccessRequest;
use App\Models\Location;
use App\Models\NotificationPreference;
use App\Models\PurchaseOrder;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class UserTest extends TestCase
{
    use RefreshDatabase;

    // ========== Admin Check ==========

    public function test_is_admin_returns_true_when_user_has_admin_flag(): void
    {
        $user = User::factory()->create(['is_admin' => true]);

        $this->assertTrue($user->isAdmin());
    }

    public function test_is_admin_returns_false_when_user_does_not_have_admin_flag(): void
    {
        $user = User::factory()->create(['is_admin' => false]);

        $this->assertFalse($user->isAdmin());
    }

    public function test_is_admin_returns_false_by_default(): void
    {
        $user = User::factory()->create();

        $this->assertFalse($user->isAdmin());
    }

    // ========== Avatar URL ==========

    public function test_avatar_url_returns_stored_avatar_when_present(): void
    {
        $user = User::factory()->create(['avatar' => 'avatars/test.jpg']);

        $this->assertStringContainsString('storage/avatars/test.jpg', $user->avatar_url);
    }

    public function test_avatar_url_returns_gravatar_fallback_when_no_avatar(): void
    {
        $user = User::factory()->create(['avatar' => null, 'email' => 'test@example.com']);

        $expectedHash = md5(strtolower(trim('test@example.com')));
        $this->assertEquals(
            "https://www.gravatar.com/avatar/{$expectedHash}?d=mp&s=200",
            $user->avatar_url
        );
    }

    // ========== Role Checks ==========

    public function test_get_role_at_returns_correct_role(): void
    {
        $user = User::factory()->create();
        $location = Location::factory()->create();
        $location->addUser($user, 'inventory_manager');

        $this->assertEquals('inventory_manager', $user->getRoleAt($location));
    }

    public function test_get_role_at_returns_null_when_user_not_at_location(): void
    {
        $user = User::factory()->create();
        $location = Location::factory()->create();

        $this->assertNull($user->getRoleAt($location));
    }

    public function test_has_role_at_delegates_to_location(): void
    {
        $user = User::factory()->create();
        $location = Location::factory()->create();
        $location->addUser($user, 'admin');

        $this->assertTrue($user->hasRoleAt($location, 'member'));
        $this->assertTrue($user->hasRoleAt($location, 'inventory_manager'));
        $this->assertTrue($user->hasRoleAt($location, 'admin'));
    }

    public function test_has_role_at_returns_false_for_higher_role(): void
    {
        $user = User::factory()->create();
        $location = Location::factory()->create();
        $location->addUser($user, 'member');

        $this->assertFalse($user->hasRoleAt($location, 'inventory_manager'));
        $this->assertFalse($user->hasRoleAt($location, 'admin'));
    }

    // ========== Notification Eligibility ==========

    public function test_member_eligible_notification_types(): void
    {
        $user = User::factory()->create();
        $location = Location::factory()->create();
        $location->addUser($user, 'member');

        $types = $user->getEligibleNotificationTypes();

        $this->assertContains('checkout_overdue', $types);
        $this->assertContains('shopping_list_item_ordered', $types);
        $this->assertContains('purchase_order_items_received', $types);

        // Should NOT have inventory_manager+ types
        $this->assertNotContains('low_stock_immediate', $types);
        $this->assertNotContains('low_stock_summary', $types);
        $this->assertNotContains('transfer_request', $types);
        $this->assertNotContains('access_request', $types);
        $this->assertNotContains('global_vendor_approval', $types);
    }

    public function test_inventory_manager_eligible_notification_types(): void
    {
        $user = User::factory()->create();
        $location = Location::factory()->create();
        $location->addUser($user, 'inventory_manager');

        $types = $user->getEligibleNotificationTypes();

        // Member types
        $this->assertContains('checkout_overdue', $types);
        $this->assertContains('shopping_list_item_ordered', $types);
        $this->assertContains('purchase_order_items_received', $types);

        // Inventory manager types
        $this->assertContains('low_stock_immediate', $types);
        $this->assertContains('low_stock_summary', $types);
        $this->assertContains('shopping_list_summary', $types);
        $this->assertContains('shopping_list_urgent', $types);
        $this->assertContains('transfer_request', $types);
        $this->assertContains('transfer_approved', $types);
        $this->assertContains('transfer_rejected', $types);
        $this->assertContains('trust_balance_adjustment', $types);

        // Should NOT have admin types
        $this->assertNotContains('access_request', $types);
        $this->assertNotContains('trust_request', $types);
        $this->assertNotContains('global_vendor_approval', $types);
    }

    public function test_admin_eligible_notification_types(): void
    {
        $user = User::factory()->create();
        $location = Location::factory()->create();
        $location->addUser($user, 'admin');

        $types = $user->getEligibleNotificationTypes();

        // All location-level types
        $this->assertContains('checkout_overdue', $types);
        $this->assertContains('low_stock_immediate', $types);
        $this->assertContains('access_request', $types);
        $this->assertContains('trust_request', $types);
        $this->assertContains('trust_balance_adjustment', $types);

        // Should NOT have global admin types
        $this->assertNotContains('global_vendor_approval', $types);
    }

    public function test_global_admin_eligible_notification_types(): void
    {
        $user = User::factory()->create(['is_admin' => true]);
        $location = Location::factory()->create();
        $location->addUser($user, 'admin');

        $types = $user->getEligibleNotificationTypes();

        $this->assertContains('global_vendor_approval', $types);
        $this->assertContains('access_request', $types);
        $this->assertContains('low_stock_immediate', $types);
    }

    public function test_user_with_no_locations_gets_minimal_notification_types(): void
    {
        $user = User::factory()->create();

        $types = $user->getEligibleNotificationTypes();

        $this->assertContains('checkout_overdue', $types);
        $this->assertNotContains('shopping_list_item_ordered', $types);
        $this->assertNotContains('low_stock_immediate', $types);
    }

    public function test_suspended_user_excluded_from_notification_eligibility(): void
    {
        $user = User::factory()->create();
        $admin = User::factory()->create();
        $location = Location::factory()->create();
        $location->addUser($user, 'admin');
        $location->addUser($admin, 'admin');
        $location->suspendUser($user, $admin);

        $types = $user->getEligibleNotificationTypes();

        $this->assertNotContains('access_request', $types);
        $this->assertNotContains('low_stock_immediate', $types);
    }

    // ========== Location-Scoped Notification Eligibility ==========

    public function test_eligible_notification_types_for_location_with_member_role(): void
    {
        $user = User::factory()->create();
        $location = Location::factory()->create();
        $location->addUser($user, 'member');

        $types = $user->getEligibleNotificationTypesForLocation($location->id);

        $this->assertContains('checkout_overdue', $types);
        $this->assertContains('shopping_list_item_ordered', $types);
        $this->assertContains('purchase_order_items_received', $types);
        $this->assertNotContains('low_stock_immediate', $types);
        $this->assertNotContains('access_request', $types);
    }

    public function test_eligible_notification_types_for_location_with_admin_role(): void
    {
        $user = User::factory()->create();
        $location = Location::factory()->create();
        $location->addUser($user, 'admin');

        $types = $user->getEligibleNotificationTypesForLocation($location->id);

        $this->assertContains('access_request', $types);
        $this->assertContains('trust_request', $types);
        $this->assertContains('low_stock_immediate', $types);
        // Global vendor approval should NOT be in location-scoped results
        $this->assertNotContains('global_vendor_approval', $types);
    }

    public function test_eligible_notification_types_for_location_user_not_member_of(): void
    {
        $user = User::factory()->create();
        $location = Location::factory()->create();

        $types = $user->getEligibleNotificationTypesForLocation($location->id);

        $this->assertEmpty($types);
    }

    public function test_eligible_notification_types_for_location_when_suspended(): void
    {
        $user = User::factory()->create();
        $admin = User::factory()->create();
        $location = Location::factory()->create();
        $location->addUser($user, 'admin');
        $location->addUser($admin, 'admin');
        $location->suspendUser($user, $admin);

        $types = $user->getEligibleNotificationTypesForLocation($location->id);

        $this->assertEmpty($types);
    }

    // ========== canReceiveNotificationType ==========

    public function test_can_receive_notification_type_returns_true_for_eligible_type(): void
    {
        $user = User::factory()->create();
        $location = Location::factory()->create();
        $location->addUser($user, 'admin');

        $this->assertTrue($user->canReceiveNotificationType('access_request'));
    }

    public function test_can_receive_notification_type_returns_false_for_ineligible_type(): void
    {
        $user = User::factory()->create();
        $location = Location::factory()->create();
        $location->addUser($user, 'member');

        $this->assertFalse($user->canReceiveNotificationType('access_request'));
    }

    // ========== Relationships ==========

    public function test_locations_relationship(): void
    {
        $user = User::factory()->create();
        $location = Location::factory()->create();
        $location->addUser($user, 'member');

        $this->assertCount(1, $user->locations);
        $this->assertTrue($user->locations->contains($location));
    }

    public function test_admin_locations_relationship(): void
    {
        $user = User::factory()->create();
        $adminLocation = Location::factory()->create();
        $memberLocation = Location::factory()->create();
        $adminLocation->addUser($user, 'admin');
        $memberLocation->addUser($user, 'member');

        $adminLocations = $user->adminLocations()->get();

        $this->assertCount(1, $adminLocations);
        $this->assertTrue($adminLocations->contains($adminLocation));
        $this->assertFalse($adminLocations->contains($memberLocation));
    }

    public function test_access_requests_relationship(): void
    {
        $user = User::factory()->create();
        $location = Location::factory()->create();

        $user->accessRequests()->create([
            'location_id' => $location->id,
            'status' => 'pending',
        ]);

        $this->assertCount(1, $user->accessRequests);
        $this->assertInstanceOf(AccessRequest::class, $user->accessRequests->first());
    }

    public function test_notification_preferences_relationship(): void
    {
        $user = User::factory()->create();
        $location = Location::factory()->create();

        $user->notificationPreferences()->create([
            'location_id' => $location->id,
            'notification_type' => 'low_stock_immediate',
            'channels' => ['mail'],
        ]);

        $this->assertCount(1, $user->notificationPreferences);
        $this->assertInstanceOf(NotificationPreference::class, $user->notificationPreferences->first());
    }

    public function test_subscribed_purchase_orders_relationship(): void
    {
        $user = User::factory()->create();
        $location = Location::factory()->create();

        $po = PurchaseOrder::factory()->create([
            'location_id' => $location->id,
        ]);

        $user->subscribedPurchaseOrders()->attach($po->id);

        $this->assertCount(1, $user->subscribedPurchaseOrders);
        $this->assertTrue($user->subscribedPurchaseOrders->contains($po));
    }
}
