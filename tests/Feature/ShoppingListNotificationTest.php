<?php

namespace Tests\Feature;

use App\Models\Location;
use App\Models\ShoppingListItem;
use App\Models\User;
use App\Notifications\DailyShoppingListSummaryNotification;
use App\Notifications\UrgentShoppingListItemNotification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

class ShoppingListNotificationTest extends TestCase
{
    use RefreshDatabase;

    public function test_urgent_notification_sent_when_item_created_with_needed_by_within_7_days(): void
    {
        Notification::fake();

        $admin = User::factory()->create();
        $manager = User::factory()->create();
        $member = User::factory()->create();
        $location = Location::factory()->create();
        $location->addUser($admin, 'admin');
        $location->addUser($manager, 'inventory_manager');
        $location->addUser($member, 'member');

        // Create shopping list item with needed_by date 5 days from now
        $this->actingAs($admin)->post(route('locations.shopping-list.store', $location), [
            'item_name' => 'Urgent Item',
            'quantity' => 10,
            'needed_by' => now()->addDays(5)->format('Y-m-d'),
        ]);

        // Assert notification was sent to admin and manager, but not member
        Notification::assertSentTo(
            [$admin, $manager],
            UrgentShoppingListItemNotification::class
        );

        Notification::assertNotSentTo(
            $member,
            UrgentShoppingListItemNotification::class
        );
    }

    public function test_urgent_notification_not_sent_when_item_created_with_needed_by_beyond_7_days(): void
    {
        Notification::fake();

        $admin = User::factory()->create();
        $location = Location::factory()->create();
        $location->addUser($admin, 'admin');

        // Create shopping list item with needed_by date 10 days from now
        $this->actingAs($admin)->post(route('locations.shopping-list.store', $location), [
            'item_name' => 'Future Item',
            'quantity' => 5,
            'needed_by' => now()->addDays(10)->format('Y-m-d'),
        ]);

        // Assert no urgent notification was sent
        Notification::assertNothingSent();
    }

    public function test_urgent_notification_sent_when_item_created_with_overdue_needed_by(): void
    {
        Notification::fake();

        $admin = User::factory()->create();
        $location = Location::factory()->create();
        $location->addUser($admin, 'admin');

        // Create shopping list item with needed_by date in the past
        $this->actingAs($admin)->post(route('locations.shopping-list.store', $location), [
            'item_name' => 'Overdue Item',
            'quantity' => 3,
            'needed_by' => now()->subDays(2)->format('Y-m-d'),
        ]);

        // Assert urgent notification was sent
        Notification::assertSentTo(
            $admin,
            UrgentShoppingListItemNotification::class
        );
    }

    public function test_urgent_notification_not_sent_when_item_created_without_needed_by(): void
    {
        Notification::fake();

        $admin = User::factory()->create();
        $location = Location::factory()->create();
        $location->addUser($admin, 'admin');

        // Create shopping list item without needed_by date
        $this->actingAs($admin)->post(route('locations.shopping-list.store', $location), [
            'item_name' => 'No Deadline Item',
            'quantity' => 2,
        ]);

        // Assert no urgent notification was sent
        Notification::assertNothingSent();
    }

    public function test_urgent_notification_contains_correct_data(): void
    {
        $admin = User::factory()->create();
        $location = Location::factory()->create();
        $location->addUser($admin, 'admin');

        $shoppingListItem = ShoppingListItem::factory()->create([
            'location_id' => $location->id,
            'item_name' => 'Test Item',
            'quantity' => 5,
            'needed_by' => now()->addDays(3),
            'notes' => 'Test notes',
            'added_by' => $admin->id,
        ]);

        $notification = new UrgentShoppingListItemNotification($shoppingListItem);
        $data = $notification->toArray($admin);

        $this->assertEquals('shopping_list_urgent', $data['type']);
        $this->assertEquals('Test Item', $data['item_name']);
        $this->assertEquals(5, $data['quantity']);
        $this->assertEquals($location->id, $data['location_id']);
        $this->assertEquals($location->name, $data['location_name']);
        $this->assertStringContainsString('Test Item', $data['message']);
    }

    public function test_urgent_notification_mail_contains_location_name(): void
    {
        $admin = User::factory()->create();
        $location = Location::factory()->create(['name' => 'Test Lab']);
        $location->addUser($admin, 'admin');

        $shoppingListItem = ShoppingListItem::factory()->create([
            'location_id' => $location->id,
            'item_name' => 'Test Item',
            'quantity' => 5,
            'needed_by' => now()->addDays(3),
            'added_by' => $admin->id,
        ]);

        $notification = new UrgentShoppingListItemNotification($shoppingListItem);
        $mailMessage = $notification->toMail($admin);

        $this->assertStringContainsString('Test Lab', $mailMessage->subject);
    }

    public function test_daily_summary_command_sends_notifications_for_items_within_7_days(): void
    {
        Notification::fake();

        $admin = User::factory()->create();
        $location = Location::factory()->create();
        $location->addUser($admin, 'admin');

        // Create items with various needed_by dates
        ShoppingListItem::factory()->create([
            'location_id' => $location->id,
            'item_name' => 'Item Due in 3 Days',
            'quantity' => 5,
            'needed_by' => now()->addDays(3),
            'added_by' => $admin->id,
        ]);

        ShoppingListItem::factory()->create([
            'location_id' => $location->id,
            'item_name' => 'Item Due in 7 Days',
            'quantity' => 2,
            'needed_by' => now()->addDays(7),
            'added_by' => $admin->id,
        ]);

        // Item beyond 7 days should not be included
        ShoppingListItem::factory()->create([
            'location_id' => $location->id,
            'item_name' => 'Item Due in 10 Days',
            'quantity' => 1,
            'needed_by' => now()->addDays(10),
            'added_by' => $admin->id,
        ]);

        // Run the command
        Artisan::call('notifications:generate-daily-shopping-list-summary');

        // Assert notification was sent
        Notification::assertSentTo(
            $admin,
            DailyShoppingListSummaryNotification::class,
            function ($notification) {
                // Should include 2 items (3 days and 7 days)
                return count($notification->itemIds) === 2;
            }
        );
    }

    public function test_daily_summary_command_sends_notifications_for_overdue_items(): void
    {
        Notification::fake();

        $admin = User::factory()->create();
        $location = Location::factory()->create();
        $location->addUser($admin, 'admin');

        // Create overdue item
        ShoppingListItem::factory()->create([
            'location_id' => $location->id,
            'item_name' => 'Overdue Item',
            'quantity' => 3,
            'needed_by' => now()->subDays(5),
            'added_by' => $admin->id,
        ]);

        // Run the command
        Artisan::call('notifications:generate-daily-shopping-list-summary');

        // Assert notification was sent
        Notification::assertSentTo(
            $admin,
            DailyShoppingListSummaryNotification::class
        );
    }

    public function test_daily_summary_command_does_not_send_when_no_items(): void
    {
        Notification::fake();

        $admin = User::factory()->create();
        $location = Location::factory()->create();
        $location->addUser($admin, 'admin');

        // No shopping list items created

        // Run the command
        Artisan::call('notifications:generate-daily-shopping-list-summary');

        // Assert no notification was sent
        Notification::assertNothingSent();
    }

    public function test_daily_summary_notification_contains_correct_data(): void
    {
        $admin = User::factory()->create();
        $location = Location::factory()->create();
        $location->addUser($admin, 'admin');

        $item1 = ShoppingListItem::factory()->create([
            'location_id' => $location->id,
            'item_name' => 'Item 1',
            'quantity' => 5,
            'needed_by' => now()->addDays(3),
            'added_by' => $admin->id,
        ]);

        $item2 = ShoppingListItem::factory()->create([
            'location_id' => $location->id,
            'item_name' => 'Item 2',
            'quantity' => 2,
            'needed_by' => now()->subDays(1),
            'added_by' => $admin->id,
        ]);

        $notification = new DailyShoppingListSummaryNotification(
            $location->id,
            [$item1->id, $item2->id]
        );
        $data = $notification->toArray($admin);

        $this->assertEquals('shopping_list_summary', $data['type']);
        $this->assertEquals($location->id, $data['location_id']);
        $this->assertEquals($location->name, $data['location_name']);
        $this->assertEquals(2, $data['items_count']);
        $this->assertCount(2, $data['items']);
    }

    public function test_daily_summary_notification_mail_contains_location_name(): void
    {
        $admin = User::factory()->create();
        $location = Location::factory()->create(['name' => 'Test Lab']);
        $location->addUser($admin, 'admin');

        $item = ShoppingListItem::factory()->create([
            'location_id' => $location->id,
            'item_name' => 'Test Item',
            'quantity' => 5,
            'needed_by' => now()->addDays(3),
            'added_by' => $admin->id,
        ]);

        $notification = new DailyShoppingListSummaryNotification(
            $location->id,
            [$item->id]
        );
        $mailMessage = $notification->toMail($admin);

        $this->assertStringContainsString('Test Lab', $mailMessage->subject);
    }
}
