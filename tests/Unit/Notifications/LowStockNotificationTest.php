<?php

namespace Tests\Unit\Notifications;

use App\Models\Item;
use App\Models\Location;
use App\Models\NotificationPreference;
use App\Models\User;
use App\Notifications\LowStockNotification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class LowStockNotificationTest extends TestCase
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
            'quantity_on_hand' => 3,
            'restock_threshold' => 10,
        ]);

        $notification = new LowStockNotification($item);
        $channels = $notification->via($this->user);

        $this->assertContains('database', $channels);
        $this->assertContains('mail', $channels);
    }

    public function test_via_respects_disabled_preference(): void
    {
        NotificationPreference::create([
            'user_id' => $this->user->id,
            'location_id' => $this->location->id,
            'notification_type' => 'low_stock_immediate',
            'in_app_enabled' => false,
            'email_enabled' => false,
        ]);

        $item = Item::factory()->create([
            'location_id' => $this->location->id,
            'quantity_on_hand' => 3,
            'restock_threshold' => 10,
        ]);

        $notification = new LowStockNotification($item);
        $channels = $notification->via($this->user);

        $this->assertEmpty($channels);
    }

    public function test_via_respects_partial_preference(): void
    {
        NotificationPreference::create([
            'user_id' => $this->user->id,
            'location_id' => $this->location->id,
            'notification_type' => 'low_stock_immediate',
            'in_app_enabled' => true,
            'email_enabled' => false,
        ]);

        $item = Item::factory()->create([
            'location_id' => $this->location->id,
            'quantity_on_hand' => 3,
            'restock_threshold' => 10,
        ]);

        $notification = new LowStockNotification($item);
        $channels = $notification->via($this->user);

        $this->assertContains('database', $channels);
        $this->assertNotContains('mail', $channels);
    }

    // ─── toMail() ──────────────────────────────────────────────────────

    public function test_to_mail_contains_correct_subject(): void
    {
        $item = Item::factory()->create([
            'location_id' => $this->location->id,
            'name' => 'Petri Dishes',
            'quantity_on_hand' => 3,
            'restock_threshold' => 10,
        ]);

        $notification = new LowStockNotification($item);
        $mail = $notification->toMail($this->user);

        $this->assertStringContainsString('Low Stock Alert', $mail->subject);
        $this->assertStringContainsString('Petri Dishes', $mail->subject);
    }

    public function test_to_mail_contains_quantity_and_threshold(): void
    {
        $item = Item::factory()->create([
            'location_id' => $this->location->id,
            'name' => 'Test Tubes',
            'quantity_on_hand' => 5,
            'restock_threshold' => 20,
        ]);

        $notification = new LowStockNotification($item);
        $mail = $notification->toMail($this->user);
        $rendered = $mail->render();

        $this->assertStringContainsString('Test Tubes', $rendered);
        $this->assertStringContainsString('5', $rendered);
        $this->assertStringContainsString('20', $rendered);
    }

    public function test_to_mail_contains_action_url(): void
    {
        $item = Item::factory()->create([
            'location_id' => $this->location->id,
        ]);

        $notification = new LowStockNotification($item);
        $mail = $notification->toMail($this->user);
        $rendered = $mail->render();

        $this->assertStringContainsString('/locations/' . $this->location->id . '/items/' . $item->id, $rendered);
    }

    // ─── toArray() ─────────────────────────────────────────────────────

    public function test_to_array_returns_correct_structure(): void
    {
        $item = Item::factory()->create([
            'location_id' => $this->location->id,
            'name' => 'Reagent A',
            'quantity_on_hand' => 2,
            'restock_threshold' => 15,
        ]);

        $notification = new LowStockNotification($item);
        $data = $notification->toArray($this->user);

        $this->assertEquals('low_stock_immediate', $data['type']);
        $this->assertEquals('Low Stock Alert', $data['title']);
        $this->assertEquals($item->id, $data['item_id']);
        $this->assertEquals('Reagent A', $data['item_name']);
        $this->assertEquals($this->location->id, $data['location_id']);
        $this->assertEquals('Main Lab', $data['location_name']);
        $this->assertEquals(2, $data['quantity_on_hand']);
        $this->assertEquals(15, $data['restock_threshold']);
        $this->assertStringContainsString('Reagent A', $data['message']);
        $this->assertStringContainsString('2', $data['message']);
        $this->assertStringContainsString('/locations/' . $this->location->id . '/items/' . $item->id, $data['url']);
    }
}
