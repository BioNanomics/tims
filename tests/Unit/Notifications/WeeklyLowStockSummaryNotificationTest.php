<?php

namespace Tests\Unit\Notifications;

use App\Models\Item;
use App\Models\Location;
use App\Models\NotificationPreference;
use App\Models\User;
use App\Notifications\WeeklyLowStockSummaryNotification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class WeeklyLowStockSummaryNotificationTest extends TestCase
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
        $item = Item::factory()->create([
            'location_id' => $this->location->id,
            'quantity_on_hand' => 2,
            'restock_threshold' => 10,
        ]);

        $notification = new WeeklyLowStockSummaryNotification($this->location->id, [$item->id]);
        $channels = $notification->via($this->user);

        $this->assertContains('database', $channels);
        $this->assertContains('mail', $channels);
    }

    public function test_via_respects_disabled_preference(): void
    {
        NotificationPreference::create([
            'user_id' => $this->user->id,
            'location_id' => $this->location->id,
            'notification_type' => 'low_stock_summary',
            'in_app_enabled' => false,
            'email_enabled' => false,
        ]);

        $item = Item::factory()->create([
            'location_id' => $this->location->id,
            'quantity_on_hand' => 2,
            'restock_threshold' => 10,
        ]);

        $notification = new WeeklyLowStockSummaryNotification($this->location->id, [$item->id]);
        $channels = $notification->via($this->user);

        $this->assertEmpty($channels);
    }

    public function test_via_respects_partial_preference(): void
    {
        NotificationPreference::create([
            'user_id' => $this->user->id,
            'location_id' => $this->location->id,
            'notification_type' => 'low_stock_summary',
            'in_app_enabled' => false,
            'email_enabled' => true,
        ]);

        $item = Item::factory()->create([
            'location_id' => $this->location->id,
            'quantity_on_hand' => 2,
            'restock_threshold' => 10,
        ]);

        $notification = new WeeklyLowStockSummaryNotification($this->location->id, [$item->id]);
        $channels = $notification->via($this->user);

        $this->assertNotContains('database', $channels);
        $this->assertContains('mail', $channels);
    }

    // ─── toMail() ──────────────────────────────────────────────────────

    public function test_to_mail_contains_correct_subject(): void
    {
        $item = Item::factory()->create([
            'location_id' => $this->location->id,
            'name' => 'Reagent A',
            'quantity_on_hand' => 3,
            'restock_threshold' => 10,
        ]);

        $notification = new WeeklyLowStockSummaryNotification($this->location->id, [$item->id]);
        $mail = $notification->toMail($this->user);

        $this->assertStringContainsString('Weekly Low Stock Summary', $mail->subject);
        $this->assertStringContainsString('Main Lab', $mail->subject);
    }

    public function test_to_mail_contains_item_details(): void
    {
        $item = Item::factory()->create([
            'location_id' => $this->location->id,
            'name' => 'Beakers',
            'sku' => 'SKU-1234',
            'quantity_on_hand' => 2,
            'restock_threshold' => 15,
        ]);

        $notification = new WeeklyLowStockSummaryNotification($this->location->id, [$item->id]);
        $mail = $notification->toMail($this->user);
        $rendered = $mail->render();

        $this->assertStringContainsString('Beakers', $rendered);
        $this->assertStringContainsString('SKU-1234', $rendered);
        $this->assertStringContainsString('2', $rendered);
        $this->assertStringContainsString('15', $rendered);
    }

    public function test_to_mail_contains_action_url(): void
    {
        $item = Item::factory()->create([
            'location_id' => $this->location->id,
        ]);

        $notification = new WeeklyLowStockSummaryNotification($this->location->id, [$item->id]);
        $mail = $notification->toMail($this->user);
        $rendered = $mail->render();

        $this->assertStringContainsString('/locations/' . $this->location->id . '/items', $rendered);
    }

    // ─── toArray() ─────────────────────────────────────────────────────

    public function test_to_array_returns_correct_structure(): void
    {
        $item = Item::factory()->create([
            'location_id' => $this->location->id,
            'name' => 'Pipettes',
            'sku' => 'SKU-5678',
            'quantity_on_hand' => 1,
            'restock_threshold' => 10,
        ]);

        $notification = new WeeklyLowStockSummaryNotification($this->location->id, [$item->id]);
        $data = $notification->toArray($this->user);

        $this->assertEquals('low_stock_summary', $data['type']);
        $this->assertEquals('Weekly Low Stock Summary', $data['title']);
        $this->assertEquals($this->location->id, $data['location_id']);
        $this->assertEquals('Main Lab', $data['location_name']);
        $this->assertEquals(1, $data['items_count']);
        $this->assertCount(1, $data['items']);
        $this->assertEquals('Pipettes', $data['items'][0]['name']);
        $this->assertEquals('SKU-5678', $data['items'][0]['sku']);
        $this->assertEquals(1, $data['items'][0]['quantity_on_hand']);
        $this->assertEquals(10, $data['items'][0]['restock_threshold']);
        $this->assertStringContainsString('1 items at Main Lab', $data['message']);
        $this->assertStringContainsString('/locations/' . $this->location->id . '/items', $data['url']);
    }

    public function test_to_array_includes_days_low_when_notification_history_exists(): void
    {
        $item = Item::factory()->create([
            'location_id' => $this->location->id,
            'name' => 'Item With History',
            'quantity_on_hand' => 1,
            'restock_threshold' => 10,
            'last_low_stock_notification_sent_at' => now(),
        ]);

        $notification = new WeeklyLowStockSummaryNotification($this->location->id, [$item->id]);
        $data = $notification->toArray($this->user);

        $this->assertEquals('<1d', $data['items'][0]['days_low']);
    }

    public function test_to_array_shows_unknown_days_low_without_history(): void
    {
        $item = Item::factory()->create([
            'location_id' => $this->location->id,
            'name' => 'New Low Item',
            'quantity_on_hand' => 1,
            'restock_threshold' => 10,
            'last_low_stock_notification_sent_at' => null,
        ]);

        $notification = new WeeklyLowStockSummaryNotification($this->location->id, [$item->id]);
        $data = $notification->toArray($this->user);

        $this->assertEquals('Unknown', $data['items'][0]['days_low']);
    }

    public function test_to_array_handles_multiple_items(): void
    {
        $item1 = Item::factory()->create([
            'location_id' => $this->location->id,
            'name' => 'Item A',
            'quantity_on_hand' => 1,
            'restock_threshold' => 10,
        ]);
        $item2 = Item::factory()->create([
            'location_id' => $this->location->id,
            'name' => 'Item B',
            'quantity_on_hand' => 3,
            'restock_threshold' => 20,
        ]);

        $notification = new WeeklyLowStockSummaryNotification($this->location->id, [$item1->id, $item2->id]);
        $data = $notification->toArray($this->user);

        $this->assertEquals(2, $data['items_count']);
        $this->assertCount(2, $data['items']);
        $this->assertStringContainsString('2 items at Main Lab', $data['message']);
    }
}
