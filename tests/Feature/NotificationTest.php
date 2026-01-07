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
            'notification_type' => 'low_stock',
            'email_enabled' => false,
            'in_app_enabled' => true,
        ]);

        $this->assertDatabaseHas('notification_preferences', [
            'user_id' => $user->id,
            'location_id' => $location->id,
            'notification_type' => 'low_stock',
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
            'notification_type' => 'low_stock',
            'email_enabled' => false,
            'in_app_enabled' => true,
        ]);

        $this->assertFalse(
            NotificationPreference::shouldNotify($user, 'low_stock', $location, 'email')
        );

        $this->assertTrue(
            NotificationPreference::shouldNotify($user, 'low_stock', $location, 'in_app')
        );
    }

    public function test_notification_preferences_defaults_to_enabled()
    {
        $user = User::factory()->create();
        $location = Location::factory()->create();

        // No preference set, should default to enabled
        $this->assertTrue(
            NotificationPreference::shouldNotify($user, 'low_stock', $location, 'email')
        );

        $this->assertTrue(
            NotificationPreference::shouldNotify($user, 'low_stock', $location, 'in_app')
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
}
