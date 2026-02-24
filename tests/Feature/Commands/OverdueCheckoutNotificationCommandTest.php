<?php

namespace Tests\Feature\Commands;

use App\Models\Item;
use App\Models\ItemCheckout;
use App\Models\Location;
use App\Models\User;
use App\Notifications\CheckoutOverdueNotification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

class OverdueCheckoutNotificationCommandTest extends TestCase
{
    use RefreshDatabase;

    /**
     * Test that overdue checkout triggers notification and marks checkout as notified.
     */
    public function test_overdue_checkout_sends_notification_and_marks_as_notified(): void
    {
        Notification::fake();

        $location = Location::factory()->create();
        $user = User::factory()->create();
        $admin = User::factory()->create();

        $location->users()->attach($admin->id, ['role' => 'admin']);

        $item = Item::factory()->create([
            'location_id' => $location->id,
        ]);

        $checkout = ItemCheckout::create([
            'item_id' => $item->id,
            'user_id' => $user->id,
            'quantity' => 1,
            'checked_out_at' => now()->subDays(10),
            'expected_return_at' => now()->subDays(5),
        ]);

        $exitCode = Artisan::call('notifications:generate-overdue-checkouts');

        $this->assertEquals(0, $exitCode);

        // Notification sent to borrower + admin
        Notification::assertSentTimes(CheckoutOverdueNotification::class, 2);

        // Checkout should be marked as notified
        $checkout->refresh();
        $this->assertNotNull($checkout->overdue_notification_sent_at);
    }

    /**
     * Test that already-notified overdue checkout does not receive duplicate notification.
     */
    public function test_already_notified_overdue_checkout_is_skipped(): void
    {
        Notification::fake();

        $location = Location::factory()->create();
        $user = User::factory()->create();
        $admin = User::factory()->create();

        $location->users()->attach($admin->id, ['role' => 'admin']);

        $item = Item::factory()->create([
            'location_id' => $location->id,
        ]);

        ItemCheckout::create([
            'item_id' => $item->id,
            'user_id' => $user->id,
            'quantity' => 1,
            'checked_out_at' => now()->subDays(10),
            'expected_return_at' => now()->subDays(5),
            'overdue_notification_sent_at' => now()->subDays(1),
        ]);

        $exitCode = Artisan::call('notifications:generate-overdue-checkouts');

        $this->assertEquals(0, $exitCode);
        Notification::assertNothingSent();
    }

    /**
     * Test that no notifications are sent when there are no overdue checkouts.
     */
    public function test_no_overdue_checkouts_sends_no_notifications(): void
    {
        Notification::fake();

        $exitCode = Artisan::call('notifications:generate-overdue-checkouts');

        $this->assertEquals(0, $exitCode);
        Notification::assertNothingSent();
    }
}
