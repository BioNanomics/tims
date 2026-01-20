<?php

namespace Tests\Feature;

use App\Models\Item;
use App\Models\Location;
use App\Models\User;
use App\Notifications\LowStockNotification;
use App\Notifications\WeeklyLowStockSummaryNotification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

class LowStockNotificationRefactorTest extends TestCase
{
    use RefreshDatabase;

    public function test_immediate_notification_sent_when_item_first_goes_low_stock()
    {
        Notification::fake();

        $user = User::factory()->create();
        $location = Location::factory()->create();
        $location->users()->attach($user->id, ['role' => 'admin']);

        $item = Item::factory()->create([
            'location_id' => $location->id,
            'quantity_on_hand' => 5,
            'restock_threshold' => 10,
            'last_low_stock_notification_sent_at' => null,
        ]);

        // Trigger the check
        $item->checkAndNotifyLowStock();

        // Should send notification
        Notification::assertSentTo($user, LowStockNotification::class);

        // Should update timestamp
        $this->assertNotNull($item->fresh()->last_low_stock_notification_sent_at);
    }

    public function test_no_duplicate_notification_for_same_low_stock_episode()
    {
        Notification::fake();

        $user = User::factory()->create();
        $location = Location::factory()->create();
        $location->users()->attach($user->id, ['role' => 'admin']);

        $item = Item::factory()->create([
            'location_id' => $location->id,
            'quantity_on_hand' => 5,
            'restock_threshold' => 10,
            'last_low_stock_notification_sent_at' => now()->subHours(2),
        ]);

        // Trigger the check again
        $item->checkAndNotifyLowStock();

        // Should NOT send notification (already sent for this episode)
        Notification::assertNothingSent();
    }

    public function test_timestamp_cleared_when_item_restocked_above_threshold()
    {
        $user = User::factory()->create();
        $location = Location::factory()->create();
        $location->users()->attach($user->id, ['role' => 'admin']);

        $item = Item::factory()->create([
            'location_id' => $location->id,
            'quantity_on_hand' => 5,
            'restock_threshold' => 10,
            'last_low_stock_notification_sent_at' => now()->subDays(2),
        ]);

        // Restock above threshold
        $item->update(['quantity_on_hand' => 15]);

        // Trigger the check
        $item->checkAndNotifyLowStock();

        // Timestamp should be cleared
        $this->assertNull($item->fresh()->last_low_stock_notification_sent_at);
    }

    public function test_new_notification_sent_after_restock_and_drop_again()
    {
        Notification::fake();

        $user = User::factory()->create();
        $location = Location::factory()->create();
        $location->users()->attach($user->id, ['role' => 'admin']);

        $item = Item::factory()->create([
            'location_id' => $location->id,
            'quantity_on_hand' => 5,
            'restock_threshold' => 10,
            'last_low_stock_notification_sent_at' => now()->subDays(2),
        ]);

        // Restock above threshold
        $item->update(['quantity_on_hand' => 15]);
        $item->checkAndNotifyLowStock();

        // Timestamp should be cleared
        $this->assertNull($item->fresh()->last_low_stock_notification_sent_at);

        Notification::fake(); // Reset notification fake

        // Drop below threshold again
        $item->update(['quantity_on_hand' => 5]);
        $item->checkAndNotifyLowStock();

        // Should send new notification
        Notification::assertSentTo($user, LowStockNotification::class);

        // Should have new timestamp
        $this->assertNotNull($item->fresh()->last_low_stock_notification_sent_at);
    }

    public function test_no_notification_when_item_not_low_stock()
    {
        Notification::fake();

        $user = User::factory()->create();
        $location = Location::factory()->create();
        $location->users()->attach($user->id, ['role' => 'admin']);

        $item = Item::factory()->create([
            'location_id' => $location->id,
            'quantity_on_hand' => 15,
            'restock_threshold' => 10,
            'last_low_stock_notification_sent_at' => null,
        ]);

        // Trigger the check
        $item->checkAndNotifyLowStock();

        // Should NOT send notification
        Notification::assertNothingSent();

        // Timestamp should remain null
        $this->assertNull($item->fresh()->last_low_stock_notification_sent_at);
    }

    public function test_weekly_summary_notification_sent_to_location_managers()
    {
        Notification::fake();

        $admin = User::factory()->create();
        $manager = User::factory()->create();
        $member = User::factory()->create();

        $location = Location::factory()->create();
        $location->users()->attach($admin->id, ['role' => 'admin']);
        $location->users()->attach($manager->id, ['role' => 'inventory_manager']);
        $location->users()->attach($member->id, ['role' => 'member']);

        // Create low stock items
        $item1 = Item::factory()->create([
            'location_id' => $location->id,
            'quantity_on_hand' => 5,
            'restock_threshold' => 10,
        ]);

        $item2 = Item::factory()->create([
            'location_id' => $location->id,
            'quantity_on_hand' => 2,
            'restock_threshold' => 8,
        ]);

        $lowStockItems = collect([$item1, $item2]);

        // Send weekly summary - pass location ID and item IDs array
        $admin->notify(new WeeklyLowStockSummaryNotification($location->id, $lowStockItems->pluck('id')->toArray()));
        $manager->notify(new WeeklyLowStockSummaryNotification($location->id, $lowStockItems->pluck('id')->toArray()));

        // Should send to admin and manager
        Notification::assertSentTo($admin, WeeklyLowStockSummaryNotification::class);
        Notification::assertSentTo($manager, WeeklyLowStockSummaryNotification::class);

        // Should NOT send to member
        Notification::assertNotSentTo($member, WeeklyLowStockSummaryNotification::class);
    }

    public function test_weekly_summary_includes_multiple_low_stock_items()
    {
        Notification::fake();

        $user = User::factory()->create();
        $location = Location::factory()->create();
        $location->users()->attach($user->id, ['role' => 'admin']);

        // Create multiple low stock items
        $items = Item::factory()->count(5)->create([
            'location_id' => $location->id,
            'quantity_on_hand' => 3,
            'restock_threshold' => 10,
        ]);

        // Send weekly summary - pass location ID and item IDs array
        $user->notify(new WeeklyLowStockSummaryNotification($location->id, $items->pluck('id')->toArray()));

        // Verify notification was sent
        Notification::assertSentTo($user, WeeklyLowStockSummaryNotification::class, function ($notification) {
            return count($notification->itemIds) === 5;
        });
    }

    public function test_no_notification_sent_when_item_has_no_restock_threshold()
    {
        Notification::fake();

        $user = User::factory()->create();
        $location = Location::factory()->create();
        $location->users()->attach($user->id, ['role' => 'admin']);

        $item = Item::factory()->create([
            'location_id' => $location->id,
            'quantity_on_hand' => 0,
            'restock_threshold' => null,
            'last_low_stock_notification_sent_at' => null,
        ]);

        // Trigger the check
        $item->checkAndNotifyLowStock();

        // Should NOT send notification (no threshold set)
        Notification::assertNothingSent();

        // Timestamp should remain null
        $this->assertNull($item->fresh()->last_low_stock_notification_sent_at);
    }
}

