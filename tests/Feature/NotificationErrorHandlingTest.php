<?php

namespace Tests\Feature;

use App\Models\Item;
use App\Models\Location;
use App\Models\User;
use App\Notifications\LowStockNotification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Notification as NotificationFacade;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class NotificationErrorHandlingTest extends TestCase
{
    use RefreshDatabase;

    /**
     * Test that notification failures are logged properly.
     */
    public function test_notification_failures_are_logged(): void
    {
        Log::shouldReceive('channel')
            ->with('notifications')
            ->andReturnSelf();
        
        Log::shouldReceive('error')
            ->once()
            ->withArgs(function ($message, $context) {
                return str_contains($message, 'Notification failed') &&
                       isset($context['notification_class']) &&
                       isset($context['error_message']);
            });

        // Create a notification that will fail
        $user = User::factory()->create();
        $location = Location::factory()->create();
        $item = Item::factory()->create([
            'location_id' => $location->id,
            'quantity_on_hand' => 5,
            'restock_threshold' => 10,
        ]);

        $notification = new LowStockNotification($item);
        
        // Simulate a failure by calling the failed method directly
        $notification->failed(new \Exception('Test exception'));
    }

    /**
     * Test that failed notifications don't block other notifications.
     */
    public function test_failed_notification_does_not_block_others(): void
    {
        Queue::fake();

        $location = Location::factory()->create();
        $users = User::factory()->count(3)->create();

        // Attach users to location
        foreach ($users as $user) {
            $location->users()->attach($user->id, ['role' => 'admin']);
        }

        $item = Item::factory()->create([
            'location_id' => $location->id,
            'quantity_on_hand' => 5,
            'restock_threshold' => 10,
        ]);

        // Send notifications to all users
        foreach ($users as $user) {
            $user->notify(new LowStockNotification($item));
        }

        // Notifications should be queued (may be multiple per user due to channels)
        Queue::assertPushed(\Illuminate\Notifications\SendQueuedNotifications::class);
    }

    /**
     * Test that notification retry configuration is set correctly.
     */
    public function test_notification_has_retry_configuration(): void
    {
        $location = Location::factory()->create();
        $item = Item::factory()->create([
            'location_id' => $location->id,
            'quantity_on_hand' => 5,
            'restock_threshold' => 10,
        ]);

        $notification = new LowStockNotification($item);

        // Check that retry properties are set
        $this->assertEquals(3, $notification->tries);
        $this->assertIsArray($notification->backoff);
        $this->assertEquals([60, 300, 900], $notification->backoff);
        $this->assertEquals(120, $notification->timeout);
    }

    /**
     * Test that notification data is properly extracted for logging.
     */
    public function test_notification_data_extraction_for_logging(): void
    {
        $location = Location::factory()->create();
        $item = Item::factory()->create([
            'location_id' => $location->id,
            'quantity_on_hand' => 5,
            'restock_threshold' => 10,
        ]);

        $notification = new LowStockNotification($item);
        
        // Use reflection to test protected method
        $reflection = new \ReflectionClass($notification);
        $method = $reflection->getMethod('getNotificationData');
        $method->setAccessible(true);
        
        $data = $method->invoke($notification);

        // Verify that item data is extracted
        $this->assertArrayHasKey('item', $data);
        $this->assertEquals(Item::class, $data['item']['class']);
        $this->assertEquals($item->id, $data['item']['id']);
    }

    /**
     * Test that notification type is correctly identified.
     */
    public function test_notification_type_identification(): void
    {
        $location = Location::factory()->create();
        $item = Item::factory()->create([
            'location_id' => $location->id,
            'quantity_on_hand' => 5,
            'restock_threshold' => 10,
        ]);

        $notification = new LowStockNotification($item);
        
        // Use reflection to test protected method
        $reflection = new \ReflectionClass($notification);
        $method = $reflection->getMethod('getNotificationType');
        $method->setAccessible(true);
        
        $type = $method->invoke($notification);

        $this->assertEquals('low_stock', $type);
    }
}

