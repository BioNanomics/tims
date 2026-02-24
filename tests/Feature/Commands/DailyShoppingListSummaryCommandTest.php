<?php

namespace Tests\Feature\Commands;

use App\Models\Location;
use App\Models\ShoppingListItem;
use App\Models\User;
use App\Notifications\DailyShoppingListSummaryNotification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

class DailyShoppingListSummaryCommandTest extends TestCase
{
    use RefreshDatabase;

    /**
     * Test that location with items due within 7 days receives summary notification.
     */
    public function test_location_with_upcoming_items_receives_summary(): void
    {
        Notification::fake();

        $location = Location::factory()->create();
        $admin = User::factory()->create();

        $location->users()->attach($admin->id, ['role' => 'admin']);

        ShoppingListItem::factory()->create([
            'location_id' => $location->id,
            'needed_by' => now()->addDays(3),
        ]);

        $exitCode = Artisan::call('notifications:generate-daily-shopping-list-summary');

        $this->assertEquals(0, $exitCode);
        Notification::assertSentTo($admin, DailyShoppingListSummaryNotification::class);
    }

    /**
     * Test that location with no urgent items is skipped.
     */
    public function test_location_with_no_urgent_items_is_skipped(): void
    {
        Notification::fake();

        $location = Location::factory()->create();
        $admin = User::factory()->create();

        $location->users()->attach($admin->id, ['role' => 'admin']);

        ShoppingListItem::factory()->create([
            'location_id' => $location->id,
            'needed_by' => now()->addDays(30),
        ]);

        $exitCode = Artisan::call('notifications:generate-daily-shopping-list-summary');

        $this->assertEquals(0, $exitCode);
        Notification::assertNothingSent();
    }

    /**
     * Test that no notifications are sent when there are no shopping list items.
     */
    public function test_no_shopping_list_items_sends_no_notifications(): void
    {
        Notification::fake();

        $exitCode = Artisan::call('notifications:generate-daily-shopping-list-summary');

        $this->assertEquals(0, $exitCode);
        Notification::assertNothingSent();
    }
}
