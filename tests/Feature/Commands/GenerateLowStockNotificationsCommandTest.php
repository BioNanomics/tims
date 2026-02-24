<?php

namespace Tests\Feature\Commands;

use App\Models\Item;
use App\Models\Location;
use App\Models\NotificationPreference;
use App\Models\User;
use App\Notifications\LowStockNotification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

class GenerateLowStockNotificationsCommandTest extends TestCase
{
    use RefreshDatabase;

    /**
     * Test that notifications are sent for items below the restock threshold.
     */
    public function test_command_sends_notifications_for_items_below_threshold(): void
    {
        Notification::fake();

        $location = Location::factory()->create();
        $admin = User::factory()->create();
        $manager = User::factory()->create();

        $location->users()->attach($admin->id, ['role' => 'admin']);
        $location->users()->attach($manager->id, ['role' => 'inventory_manager']);

        Item::factory()->create([
            'location_id' => $location->id,
            'quantity_on_hand' => 3,
            'restock_threshold' => 10,
        ]);

        $exitCode = Artisan::call('notifications:generate-low-stock');

        $this->assertEquals(0, $exitCode);
        Notification::assertSentTo($admin, LowStockNotification::class);
        Notification::assertSentTo($manager, LowStockNotification::class);
    }

    /**
     * Test that no notifications are sent for items above the restock threshold.
     */
    public function test_command_does_not_notify_for_items_above_threshold(): void
    {
        Notification::fake();

        $location = Location::factory()->create();
        $admin = User::factory()->create();

        $location->users()->attach($admin->id, ['role' => 'admin']);

        Item::factory()->create([
            'location_id' => $location->id,
            'quantity_on_hand' => 50,
            'restock_threshold' => 10,
        ]);

        $exitCode = Artisan::call('notifications:generate-low-stock');

        $this->assertEquals(0, $exitCode);
        Notification::assertNothingSent();
    }

    /**
     * Test that the command respects user notification preferences.
     */
    public function test_command_respects_notification_preferences(): void
    {
        Notification::fake();

        $location = Location::factory()->create();
        $admin = User::factory()->create();

        $location->users()->attach($admin->id, ['role' => 'admin']);

        // Disable both channels for the admin
        NotificationPreference::create([
            'user_id' => $admin->id,
            'location_id' => $location->id,
            'notification_type' => 'low_stock_immediate',
            'email_enabled' => false,
            'in_app_enabled' => false,
        ]);

        Item::factory()->create([
            'location_id' => $location->id,
            'quantity_on_hand' => 3,
            'restock_threshold' => 10,
        ]);

        $exitCode = Artisan::call('notifications:generate-low-stock');

        $this->assertEquals(0, $exitCode);
        // via() returns no channels, so the notification is effectively not sent
        Notification::assertNotSentTo($admin, LowStockNotification::class);
    }

    /**
     * Test that the command handles locations with no items gracefully.
     */
    public function test_command_handles_locations_with_no_items(): void
    {
        Notification::fake();

        $location = Location::factory()->create();
        $admin = User::factory()->create();

        $location->users()->attach($admin->id, ['role' => 'admin']);

        // No items created for this location

        $exitCode = Artisan::call('notifications:generate-low-stock');

        $this->assertEquals(0, $exitCode);
        Notification::assertNothingSent();
    }

    /**
     * Test that items without a restock threshold set are skipped.
     */
    public function test_command_skips_items_without_low_stock_threshold_set(): void
    {
        Notification::fake();

        $location = Location::factory()->create();
        $admin = User::factory()->create();

        $location->users()->attach($admin->id, ['role' => 'admin']);

        Item::factory()->create([
            'location_id' => $location->id,
            'quantity_on_hand' => 0,
            'restock_threshold' => null,
        ]);

        $exitCode = Artisan::call('notifications:generate-low-stock');

        $this->assertEquals(0, $exitCode);
        Notification::assertNothingSent();
    }
}
