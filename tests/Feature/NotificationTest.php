<?php

namespace Tests\Feature;

use App\Models\AccessRequest;
use App\Models\Category;
use App\Models\Item;
use App\Models\ItemCheckout;
use App\Models\Location;
use App\Models\NotificationPreference;
use App\Models\Transfer;
use App\Models\TrustRelationship;
use App\Models\User;
use App\Notifications\AccessRequestNotification;
use App\Notifications\CheckoutOverdueNotification;
use App\Notifications\LowStockNotification;
use App\Notifications\TransferApprovedNotification;
use App\Notifications\TransferRejectedNotification;
use App\Notifications\TransferRequestNotification;
use App\Notifications\TrustRequestNotification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

class NotificationTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
    }

    public function test_index_renders_notification_page_with_notifications()
    {
        $user = User::factory()->create();
        $location = Location::factory()->create();
        $item = Item::factory()->create(['location_id' => $location->id]);

        // Create notifications
        $user->notify(new LowStockNotification($item));
        $user->notify(new LowStockNotification($item));

        $response = $this->actingAs($user)->get('/notifications');

        $response->assertOk();
        $response->assertInertia(fn ($page) => $page
            ->component('Notifications/Index')
            ->has('notifications.data', 2)
        );
    }

    public function test_index_paginates_notifications()
    {
        $user = User::factory()->create();
        $location = Location::factory()->create();
        $item = Item::factory()->create(['location_id' => $location->id]);

        // Create more than 20 notifications to trigger pagination
        for ($i = 0; $i < 25; $i++) {
            $user->notify(new LowStockNotification($item));
        }

        $response = $this->actingAs($user)->get('/notifications');

        $response->assertOk();
        $response->assertInertia(fn ($page) => $page
            ->component('Notifications/Index')
            ->has('notifications.data', 20)
            ->where('notifications.total', 25)
        );
    }

    public function test_index_requires_authentication()
    {
        $response = $this->get('/notifications');

        $response->assertRedirect('/login');
    }

    public function test_destroy_deletes_notification()
    {
        $user = User::factory()->create();
        $location = Location::factory()->create();
        $item = Item::factory()->create(['location_id' => $location->id]);

        $user->notify(new LowStockNotification($item));

        $notification = $user->notifications()->first();
        $this->assertNotNull($notification);

        $response = $this->actingAs($user)->delete("/notifications/{$notification->id}");

        $response->assertRedirect();
        $this->assertDatabaseMissing('notifications', ['id' => $notification->id]);
    }

    public function test_destroy_requires_notification_ownership()
    {
        $user = User::factory()->create();
        $otherUser = User::factory()->create();
        $location = Location::factory()->create();
        $item = Item::factory()->create(['location_id' => $location->id]);

        // Create notification for the other user
        $otherUser->notify(new LowStockNotification($item));

        $notification = $otherUser->notifications()->first();
        $this->assertNotNull($notification);

        // Try to delete another user's notification
        $response = $this->actingAs($user)->delete("/notifications/{$notification->id}");

        $response->assertNotFound();
        $this->assertDatabaseHas('notifications', ['id' => $notification->id]);
    }

    public function test_low_stock_notification_sent()
    {
        Notification::fake();

        $user = User::factory()->create();
        $location = Location::factory()->create();
        $location->users()->attach($user->id, ['role' => 'admin']);

        $item = Item::factory()->create([
            'location_id' => $location->id,
            'quantity_on_hand' => 5,
            'restock_threshold' => 10,
        ]);

        // Send notification
        $user->notify(new LowStockNotification($item));

        Notification::assertSentTo($user, LowStockNotification::class);
    }

    public function test_transfer_request_notification_sent()
    {
        Notification::fake();

        $sourceUser = User::factory()->create();
        $destUser = User::factory()->create();

        $sourceLocation = Location::factory()->create();
        $destLocation = Location::factory()->create();

        $sourceLocation->users()->attach($sourceUser->id, ['role' => 'admin']);
        $destLocation->users()->attach($destUser->id, ['role' => 'admin']);

        // Create trust relationship
        $trust = TrustRelationship::factory()->create([
            'requester_location_id' => $sourceLocation->id,
            'requested_location_id' => $destLocation->id,
            'status' => 'approved',
        ]);

        $item = Item::factory()->create(['location_id' => $sourceLocation->id]);

        $transfer = Transfer::factory()->create([
            'source_location_id' => $sourceLocation->id,
            'destination_location_id' => $destLocation->id,
            'requested_by_user_id' => $sourceUser->id,
            'quantity_requested' => 5,
            'status' => 'pending',
        ]);

        // Send notification
        $destUser->notify(new TransferRequestNotification($transfer));

        Notification::assertSentTo($destUser, TransferRequestNotification::class);
    }

    public function test_transfer_approved_notification_sent()
    {
        Notification::fake();

        $sourceUser = User::factory()->create();
        $destUser = User::factory()->create();

        $sourceLocation = Location::factory()->create();
        $destLocation = Location::factory()->create();

        $transfer = Transfer::factory()->create([
            'source_location_id' => $sourceLocation->id,
            'destination_location_id' => $destLocation->id,
            'requested_by_user_id' => $sourceUser->id,
            'approved_by_user_id' => $destUser->id,
            'status' => 'approved',
        ]);

        // Send notification
        $sourceUser->notify(new TransferApprovedNotification($transfer));

        Notification::assertSentTo($sourceUser, TransferApprovedNotification::class);
    }

    public function test_transfer_rejected_notification_sent()
    {
        Notification::fake();

        $sourceUser = User::factory()->create();
        $destUser = User::factory()->create();

        $sourceLocation = Location::factory()->create();
        $destLocation = Location::factory()->create();

        $transfer = Transfer::factory()->create([
            'source_location_id' => $sourceLocation->id,
            'destination_location_id' => $destLocation->id,
            'requested_by_user_id' => $sourceUser->id,
            'status' => 'rejected',
        ]);

        // Send notification
        $sourceUser->notify(new TransferRejectedNotification($transfer));

        Notification::assertSentTo($sourceUser, TransferRejectedNotification::class);
    }

    public function test_access_request_notification_sent()
    {
        Notification::fake();

        $owner = User::factory()->create();
        $requester = User::factory()->create();

        $location = Location::factory()->create();
        $location->users()->attach($owner->id, ['role' => 'admin']);

        $accessRequest = AccessRequest::factory()->create([
            'user_id' => $requester->id,
            'location_id' => $location->id,
            'status' => 'pending',
        ]);

        // Send notification
        $owner->notify(new AccessRequestNotification($accessRequest));

        Notification::assertSentTo($owner, AccessRequestNotification::class);
    }

    public function test_trust_request_notification_sent()
    {
        Notification::fake();

        $trustingUser = User::factory()->create();
        $trustedUser = User::factory()->create();

        $trustingLocation = Location::factory()->create();
        $trustedLocation = Location::factory()->create();

        $trustRelationship = TrustRelationship::factory()->create([
            'requester_location_id' => $trustingLocation->id,
            'requested_location_id' => $trustedLocation->id,
            'status' => 'pending',
        ]);

        // Send notification
        $trustedUser->notify(new TrustRequestNotification($trustRelationship));

        Notification::assertSentTo($trustedUser, TrustRequestNotification::class);
    }

    public function test_checkout_overdue_notification_sent()
    {
        Notification::fake();

        $user = User::factory()->create();
        $location = Location::factory()->create();
        $location->users()->attach($user->id, ['role' => 'admin']);

        $item = Item::factory()->create(['location_id' => $location->id]);

        $checkout = ItemCheckout::factory()->create([
            'item_id' => $item->id,
            'user_id' => $user->id,
            'expected_return_at' => now()->subDays(5),
        ]);

        // Send notification
        $user->notify(new CheckoutOverdueNotification($checkout));

        Notification::assertSentTo($user, CheckoutOverdueNotification::class);
    }

    public function test_notification_preferences_can_be_created()
    {
        $user = User::factory()->create();
        $location = Location::factory()->create();

        $preference = NotificationPreference::create([
            'user_id' => $user->id,
            'location_id' => $location->id,
            'notification_type' => 'low_stock_immediate',
            'email_enabled' => false,
            'in_app_enabled' => true,
        ]);

        $this->assertDatabaseHas('notification_preferences', [
            'user_id' => $user->id,
            'location_id' => $location->id,
            'notification_type' => 'low_stock_immediate',
            'email_enabled' => false,
            'in_app_enabled' => true,
        ]);
    }

    public function test_notification_preferences_should_notify_respects_preferences()
    {
        $user = User::factory()->create();
        $location = Location::factory()->create();

        // Create preference to disable email notifications
        NotificationPreference::create([
            'user_id' => $user->id,
            'location_id' => $location->id,
            'notification_type' => 'low_stock_immediate',
            'email_enabled' => false,
            'in_app_enabled' => true,
        ]);

        $this->assertFalse(
            NotificationPreference::shouldNotify($user, 'low_stock_immediate', $location, 'email')
        );

        $this->assertTrue(
            NotificationPreference::shouldNotify($user, 'low_stock_immediate', $location, 'in_app')
        );
    }

    public function test_notification_preferences_defaults_to_enabled()
    {
        $user = User::factory()->create();
        $location = Location::factory()->create();

        // No preference set, should default to enabled
        $this->assertTrue(
            NotificationPreference::shouldNotify($user, 'low_stock_immediate', $location, 'email')
        );

        $this->assertTrue(
            NotificationPreference::shouldNotify($user, 'low_stock_immediate', $location, 'in_app')
        );
    }

    public function test_location_specific_preferences_override_global_preferences()
    {
        $user = User::factory()->create();
        $location = Location::factory()->create();

        // Create global preference (enabled)
        NotificationPreference::create([
            'user_id' => $user->id,
            'location_id' => null,
            'notification_type' => 'low_stock',
            'email_enabled' => true,
            'in_app_enabled' => true,
        ]);

        // Create location-specific preference (disabled)
        NotificationPreference::create([
            'user_id' => $user->id,
            'location_id' => $location->id,
            'notification_type' => 'low_stock',
            'email_enabled' => false,
            'in_app_enabled' => false,
        ]);

        // Location-specific preference should override global
        $this->assertFalse(
            NotificationPreference::shouldNotify($user, 'low_stock', $location, 'email')
        );

        $this->assertFalse(
            NotificationPreference::shouldNotify($user, 'low_stock', $location, 'in_app')
        );

        // Without location context, should use global preference
        $this->assertTrue(
            NotificationPreference::shouldNotify($user, 'low_stock', null, 'email')
        );
    }

    public function test_falls_back_to_global_preference_when_no_location_specific_preference()
    {
        $user = User::factory()->create();
        $location = Location::factory()->create();

        // Create global preference (disabled)
        NotificationPreference::create([
            'user_id' => $user->id,
            'location_id' => null,
            'notification_type' => 'low_stock_immediate',
            'email_enabled' => false,
            'in_app_enabled' => true,
        ]);

        // No location-specific preference, should fall back to global
        $this->assertFalse(
            NotificationPreference::shouldNotify($user, 'low_stock_immediate', $location, 'email')
        );

        $this->assertTrue(
            NotificationPreference::shouldNotify($user, 'low_stock_immediate', $location, 'in_app')
        );
    }

    public function test_user_can_mark_notification_as_read()
    {
        $user = User::factory()->create();
        $location = Location::factory()->create();
        $item = Item::factory()->create(['location_id' => $location->id]);

        // Create a notification
        $user->notify(new LowStockNotification($item));

        $notification = $user->unreadNotifications->first();
        $this->assertNotNull($notification);

        // Mark as read
        $response = $this->actingAs($user)->patch("/notifications/{$notification->id}/read");

        $response->assertRedirect();
        $this->assertDatabaseHas('notifications', [
            'id' => $notification->id,
            'read_at' => $notification->fresh()->read_at,
        ]);
        $this->assertNotNull($notification->fresh()->read_at);
    }

    public function test_user_can_mark_all_notifications_as_read()
    {
        $user = User::factory()->create();
        $location = Location::factory()->create();
        $item = Item::factory()->create(['location_id' => $location->id]);

        // Create multiple notifications
        $user->notify(new LowStockNotification($item));
        $user->notify(new LowStockNotification($item));

        $this->assertEquals(2, $user->unreadNotifications->count());

        // Mark all as read
        $response = $this->actingAs($user)->post('/notifications/read-all');

        $response->assertRedirect();
        $this->assertEquals(0, $user->fresh()->unreadNotifications->count());
    }

    public function test_all_users_can_receive_overdue_checkout_notifications()
    {
        // Create users with different roles
        $admin = User::factory()->create();
        $inventoryManager = User::factory()->create();
        $member = User::factory()->create();

        $location = Location::factory()->create();
        $location->users()->attach($admin->id, ['role' => 'admin']);
        $location->users()->attach($inventoryManager->id, ['role' => 'inventory_manager']);
        $location->users()->attach($member->id, ['role' => 'member']);

        // All users should be eligible for overdue checkout notifications
        $this->assertTrue($admin->canReceiveNotificationType('checkout_overdue'));
        $this->assertTrue($inventoryManager->canReceiveNotificationType('checkout_overdue'));
        $this->assertTrue($member->canReceiveNotificationType('checkout_overdue'));

        // Verify it's in their eligible types
        $this->assertContains('checkout_overdue', $admin->getEligibleNotificationTypes());
        $this->assertContains('checkout_overdue', $inventoryManager->getEligibleNotificationTypes());
        $this->assertContains('checkout_overdue', $member->getEligibleNotificationTypes());
    }

    public function test_member_only_eligible_for_overdue_checkout_notifications()
    {
        $member = User::factory()->create();
        $location = Location::factory()->create();
        $location->users()->attach($member->id, ['role' => 'member']);

        $eligibleTypes = $member->getEligibleNotificationTypes();

        // Member should be eligible for checkout_overdue, shopping_list_item_ordered, and purchase_order_items_received notifications
        $this->assertCount(3, $eligibleTypes);
        $this->assertContains('checkout_overdue', $eligibleTypes);
        $this->assertContains('shopping_list_item_ordered', $eligibleTypes);
        $this->assertContains('purchase_order_items_received', $eligibleTypes);

        // Member should NOT be eligible for other notification types
        $this->assertNotContains('low_stock_immediate', $eligibleTypes);
        $this->assertNotContains('low_stock_summary', $eligibleTypes);
        $this->assertNotContains('transfer_request', $eligibleTypes);
        $this->assertNotContains('access_request', $eligibleTypes);
        $this->assertNotContains('trust_request', $eligibleTypes);
        $this->assertNotContains('trust_balance_adjustment', $eligibleTypes);
    }

    public function test_inventory_manager_eligible_for_transfer_requests()
    {
        $inventoryManager = User::factory()->create();
        $location = Location::factory()->create();
        $location->users()->attach($inventoryManager->id, ['role' => 'inventory_manager']);

        $eligibleTypes = $inventoryManager->getEligibleNotificationTypes();

        // Inventory manager should be eligible for low_stock_immediate, low_stock_summary, transfer_request, transfer_approved, transfer_rejected, trust_balance_adjustment, and checkout_overdue
        $this->assertContains('low_stock_immediate', $eligibleTypes);
        $this->assertContains('low_stock_summary', $eligibleTypes);
        $this->assertContains('transfer_request', $eligibleTypes);
        $this->assertContains('transfer_approved', $eligibleTypes);
        $this->assertContains('transfer_rejected', $eligibleTypes);
        $this->assertContains('trust_balance_adjustment', $eligibleTypes);
        $this->assertContains('checkout_overdue', $eligibleTypes);

        // Inventory manager should NOT be eligible for admin-only notifications
        $this->assertNotContains('access_request', $eligibleTypes);
        $this->assertNotContains('trust_request', $eligibleTypes);
    }
}
