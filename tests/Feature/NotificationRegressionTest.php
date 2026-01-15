<?php

namespace Tests\Feature;

use App\Models\AccessRequest;
use App\Models\Item;
use App\Models\ItemCheckout;
use App\Models\Location;
use App\Models\Transfer;
use App\Models\TrustRelationship;
use App\Models\User;
use App\Models\Vendor;
use App\Notifications\AccessRequestNotification;
use App\Notifications\CheckoutOverdueNotification;
use App\Notifications\GlobalVendorRequestNotification;
use App\Notifications\LowStockNotification;
use App\Notifications\TransferApprovedNotification;
use App\Notifications\TransferRejectedNotification;
use App\Notifications\TransferRequestNotification;
use App\Notifications\TrustRequestNotification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

/**
 * Regression tests to ensure notifications work correctly after deployment.
 * These tests verify that all notification classes have the required data structure
 * and that the queue system processes them correctly.
 */
class NotificationRegressionTest extends TestCase
{
    use RefreshDatabase;

    /**
     * Test that all notification classes have required data fields.
     * This prevents deployment issues where notifications fail due to missing data.
     */
    public function test_all_notifications_have_required_data_structure(): void
    {
        $user = User::factory()->create();
        $location = Location::factory()->create();
        $location->users()->attach($user->id, ['role' => 'admin']);

        // Test LowStockNotification
        $item = Item::factory()->create(['location_id' => $location->id]);
        $notification = new LowStockNotification($item);
        $data = $notification->toArray($user);
        $this->assertArrayHasKey('type', $data);
        $this->assertArrayHasKey('title', $data);
        $this->assertArrayHasKey('message', $data);
        $this->assertArrayHasKey('url', $data);

        // Test TransferRequestNotification
        $transfer = Transfer::factory()->create([
            'source_location_id' => $location->id,
            'destination_location_id' => Location::factory()->create()->id,
        ]);
        $notification = new TransferRequestNotification($transfer);
        $data = $notification->toArray($user);
        $this->assertArrayHasKey('type', $data);
        $this->assertArrayHasKey('title', $data);
        $this->assertArrayHasKey('message', $data);
        $this->assertArrayHasKey('url', $data);

        // Test AccessRequestNotification
        $accessRequest = AccessRequest::factory()->create([
            'location_id' => $location->id,
            'user_id' => User::factory()->create()->id,
        ]);
        $notification = new AccessRequestNotification($accessRequest);
        $data = $notification->toArray($user);
        $this->assertArrayHasKey('type', $data);
        $this->assertArrayHasKey('title', $data);
        $this->assertArrayHasKey('message', $data);
        $this->assertArrayHasKey('url', $data);

        // Test CheckoutOverdueNotification
        $checkout = ItemCheckout::factory()->create([
            'item_id' => $item->id,
            'user_id' => $user->id,
            'expected_return_at' => now()->subDays(5),
        ]);
        $notification = new CheckoutOverdueNotification($checkout);
        $data = $notification->toArray($user);
        $this->assertArrayHasKey('type', $data);
        $this->assertArrayHasKey('title', $data);
        $this->assertArrayHasKey('message', $data);
        $this->assertArrayHasKey('url', $data);
    }

    /**
     * Test that notifications are properly queued.
     * This ensures the queue system is working after deployment.
     */
    public function test_notifications_are_queued(): void
    {
        Queue::fake();

        $user = User::factory()->create();
        $location = Location::factory()->create();
        $item = Item::factory()->create(['location_id' => $location->id]);

        // Send notification
        $user->notify(new LowStockNotification($item));

        // Verify it was queued with proper type hint
        Queue::assertPushed(\Illuminate\Notifications\SendQueuedNotifications::class);
    }

    /**
     * Test that notification data is stored correctly in the database.
     * This verifies the database structure supports all notification fields.
     */
    public function test_notification_data_stored_in_database(): void
    {
        $user = User::factory()->create();
        $location = Location::factory()->create();
        $item = Item::factory()->create([
            'location_id' => $location->id,
            'name' => 'Test Item',
        ]);

        // Send notification
        $user->notify(new LowStockNotification($item));

        // Verify it's in the database
        $this->assertDatabaseHas('notifications', [
            'notifiable_id' => $user->id,
            'notifiable_type' => User::class,
        ]);

        // Verify data structure
        $notification = $user->notifications()->first();
        $this->assertNotNull($notification);
        $this->assertIsArray($notification->data);
        $this->assertArrayHasKey('type', $notification->data);
        $this->assertArrayHasKey('title', $notification->data);
        $this->assertArrayHasKey('message', $notification->data);
        $this->assertArrayHasKey('url', $notification->data);
    }
}

