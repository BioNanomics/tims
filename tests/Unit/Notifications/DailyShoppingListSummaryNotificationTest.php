<?php

namespace Tests\Unit\Notifications;

use App\Models\Location;
use App\Models\NotificationPreference;
use App\Models\ShoppingListItem;
use App\Models\User;
use App\Models\Vendor;
use App\Notifications\DailyShoppingListSummaryNotification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class DailyShoppingListSummaryNotificationTest extends TestCase
{
    use RefreshDatabase;

    private User $user;
    private Location $location;

    protected function setUp(): void
    {
        parent::setUp();

        $this->user = User::factory()->create();
        $this->location = Location::factory()->create(['name' => 'Main Lab']);
    }

    // ─── via() ─────────────────────────────────────────────────────────

    public function test_via_returns_both_channels_by_default(): void
    {
        $item = ShoppingListItem::factory()->create([
            'location_id' => $this->location->id,
            'needed_by' => now()->addDays(3),
        ]);

        $notification = new DailyShoppingListSummaryNotification($this->location->id, [$item->id]);
        $channels = $notification->via($this->user);

        $this->assertContains('database', $channels);
        $this->assertContains('mail', $channels);
    }

    public function test_via_respects_disabled_preference(): void
    {
        NotificationPreference::create([
            'user_id' => $this->user->id,
            'location_id' => $this->location->id,
            'notification_type' => 'shopping_list_summary',
            'in_app_enabled' => false,
            'email_enabled' => false,
        ]);

        $item = ShoppingListItem::factory()->create([
            'location_id' => $this->location->id,
        ]);

        $notification = new DailyShoppingListSummaryNotification($this->location->id, [$item->id]);
        $channels = $notification->via($this->user);

        $this->assertEmpty($channels);
    }

    public function test_via_respects_partial_preference(): void
    {
        NotificationPreference::create([
            'user_id' => $this->user->id,
            'location_id' => $this->location->id,
            'notification_type' => 'shopping_list_summary',
            'in_app_enabled' => true,
            'email_enabled' => false,
        ]);

        $item = ShoppingListItem::factory()->create([
            'location_id' => $this->location->id,
        ]);

        $notification = new DailyShoppingListSummaryNotification($this->location->id, [$item->id]);
        $channels = $notification->via($this->user);

        $this->assertContains('database', $channels);
        $this->assertNotContains('mail', $channels);
    }

    // ─── toMail() ──────────────────────────────────────────────────────

    public function test_to_mail_contains_correct_subject(): void
    {
        $item = ShoppingListItem::factory()->create([
            'location_id' => $this->location->id,
            'item_name' => 'Reagent A',
            'needed_by' => now()->addDays(3),
        ]);

        $notification = new DailyShoppingListSummaryNotification($this->location->id, [$item->id]);
        $mail = $notification->toMail($this->user);

        $this->assertStringContainsString('Daily Shopping List Summary', $mail->subject);
        $this->assertStringContainsString('Main Lab', $mail->subject);
    }

    public function test_to_mail_contains_item_names(): void
    {
        $item1 = ShoppingListItem::factory()->create([
            'location_id' => $this->location->id,
            'item_name' => 'Petri Dishes',
            'quantity' => 50,
            'needed_by' => now()->addDays(2),
        ]);
        $item2 = ShoppingListItem::factory()->create([
            'location_id' => $this->location->id,
            'item_name' => 'Pipette Tips',
            'quantity' => 200,
            'needed_by' => now()->addDays(5),
        ]);

        $notification = new DailyShoppingListSummaryNotification($this->location->id, [$item1->id, $item2->id]);
        $mail = $notification->toMail($this->user);
        $rendered = $mail->render();

        $this->assertStringContainsString('Petri Dishes', $rendered);
        $this->assertStringContainsString('Pipette Tips', $rendered);
    }

    public function test_to_mail_contains_action_url(): void
    {
        $item = ShoppingListItem::factory()->create([
            'location_id' => $this->location->id,
        ]);

        $notification = new DailyShoppingListSummaryNotification($this->location->id, [$item->id]);
        $mail = $notification->toMail($this->user);
        $rendered = $mail->render();

        $this->assertStringContainsString('/locations/' . $this->location->id . '/shopping-list', $rendered);
    }

    public function test_to_mail_shows_vendor_name_when_present(): void
    {
        $vendor = Vendor::factory()->create([
            'name' => 'Fisher Scientific',
            'location_id' => $this->location->id,
        ]);
        $item = ShoppingListItem::factory()->create([
            'location_id' => $this->location->id,
            'vendor_id' => $vendor->id,
            'needed_by' => now()->addDays(3),
        ]);

        $notification = new DailyShoppingListSummaryNotification($this->location->id, [$item->id]);
        $mail = $notification->toMail($this->user);
        $rendered = $mail->render();

        $this->assertStringContainsString('Fisher Scientific', $rendered);
    }

    // ─── toArray() ─────────────────────────────────────────────────────

    public function test_to_array_returns_correct_structure(): void
    {
        $item = ShoppingListItem::factory()->create([
            'location_id' => $this->location->id,
            'item_name' => 'Test Item',
            'quantity' => 10,
            'needed_by' => now()->addDays(3),
        ]);

        $notification = new DailyShoppingListSummaryNotification($this->location->id, [$item->id]);
        $data = $notification->toArray($this->user);

        $this->assertEquals('shopping_list_summary', $data['type']);
        $this->assertEquals('Daily Shopping List Summary', $data['title']);
        $this->assertEquals($this->location->id, $data['location_id']);
        $this->assertEquals('Main Lab', $data['location_name']);
        $this->assertEquals(1, $data['items_count']);
        $this->assertCount(1, $data['items']);
        $this->assertEquals('Test Item', $data['items'][0]['item_name']);
        $this->assertEquals(10, $data['items'][0]['quantity']);
        $this->assertStringContainsString('1 items at Main Lab', $data['message']);
        $this->assertStringContainsString('/locations/' . $this->location->id . '/shopping-list', $data['url']);
    }

    public function test_to_array_includes_item_status(): void
    {
        $item = ShoppingListItem::factory()->create([
            'location_id' => $this->location->id,
            'item_name' => 'Overdue Item',
            'needed_by' => now()->subDays(2),
        ]);

        $notification = new DailyShoppingListSummaryNotification($this->location->id, [$item->id]);
        $data = $notification->toArray($this->user);

        $this->assertStringContainsString('overdue', $data['items'][0]['status']);
    }

    public function test_to_array_handles_multiple_items(): void
    {
        $item1 = ShoppingListItem::factory()->create([
            'location_id' => $this->location->id,
            'item_name' => 'Item One',
        ]);
        $item2 = ShoppingListItem::factory()->create([
            'location_id' => $this->location->id,
            'item_name' => 'Item Two',
        ]);

        $notification = new DailyShoppingListSummaryNotification($this->location->id, [$item1->id, $item2->id]);
        $data = $notification->toArray($this->user);

        $this->assertEquals(2, $data['items_count']);
        $this->assertCount(2, $data['items']);
        $this->assertStringContainsString('2 items at Main Lab', $data['message']);
    }
}
