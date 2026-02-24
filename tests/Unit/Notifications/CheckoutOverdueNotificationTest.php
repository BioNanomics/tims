<?php

namespace Tests\Unit\Notifications;

use App\Models\Item;
use App\Models\ItemCheckout;
use App\Models\Location;
use App\Models\NotificationPreference;
use App\Models\User;
use App\Notifications\CheckoutOverdueNotification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class CheckoutOverdueNotificationTest extends TestCase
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
        $item = Item::factory()->create(['location_id' => $this->location->id]);
        $checkout = ItemCheckout::factory()->create([
            'item_id' => $item->id,
            'user_id' => $this->user->id,
            'expected_return_at' => now()->subDays(3),
        ]);

        $notification = new CheckoutOverdueNotification($checkout);
        $channels = $notification->via($this->user);

        $this->assertContains('database', $channels);
        $this->assertContains('mail', $channels);
    }

    public function test_via_respects_disabled_preference(): void
    {
        NotificationPreference::create([
            'user_id' => $this->user->id,
            'location_id' => $this->location->id,
            'notification_type' => 'checkout_overdue',
            'in_app_enabled' => false,
            'email_enabled' => false,
        ]);

        $item = Item::factory()->create(['location_id' => $this->location->id]);
        $checkout = ItemCheckout::factory()->create([
            'item_id' => $item->id,
            'user_id' => $this->user->id,
            'expected_return_at' => now()->subDays(3),
        ]);

        $notification = new CheckoutOverdueNotification($checkout);
        $channels = $notification->via($this->user);

        $this->assertEmpty($channels);
    }

    public function test_via_respects_partial_preference(): void
    {
        NotificationPreference::create([
            'user_id' => $this->user->id,
            'location_id' => $this->location->id,
            'notification_type' => 'checkout_overdue',
            'in_app_enabled' => false,
            'email_enabled' => true,
        ]);

        $item = Item::factory()->create(['location_id' => $this->location->id]);
        $checkout = ItemCheckout::factory()->create([
            'item_id' => $item->id,
            'user_id' => $this->user->id,
            'expected_return_at' => now()->subDays(3),
        ]);

        $notification = new CheckoutOverdueNotification($checkout);
        $channels = $notification->via($this->user);

        $this->assertNotContains('database', $channels);
        $this->assertContains('mail', $channels);
    }

    // ─── toMail() ──────────────────────────────────────────────────────

    public function test_to_mail_contains_correct_subject(): void
    {
        $item = Item::factory()->create([
            'location_id' => $this->location->id,
            'name' => 'Oscilloscope',
        ]);
        $checkout = ItemCheckout::factory()->create([
            'item_id' => $item->id,
            'user_id' => $this->user->id,
            'expected_return_at' => now()->subDays(5),
        ]);

        $notification = new CheckoutOverdueNotification($checkout);
        $mail = $notification->toMail($this->user);

        $this->assertStringContainsString('Overdue', $mail->subject);
        $this->assertStringContainsString('Oscilloscope', $mail->subject);
    }

    public function test_to_mail_contains_item_details_and_days_overdue(): void
    {
        $item = Item::factory()->create([
            'location_id' => $this->location->id,
            'name' => 'Microscope',
        ]);
        $checkout = ItemCheckout::factory()->create([
            'item_id' => $item->id,
            'user_id' => $this->user->id,
            'quantity' => 2,
            'expected_return_at' => now()->subDays(3),
        ]);

        $notification = new CheckoutOverdueNotification($checkout);
        $mail = $notification->toMail($this->user);
        $rendered = $mail->render();

        $this->assertStringContainsString('Microscope', $rendered);
        $this->assertStringContainsString('2', $rendered);
        $this->assertStringContainsString('3', $rendered); // days overdue
    }

    public function test_to_mail_contains_action_url(): void
    {
        $item = Item::factory()->create(['location_id' => $this->location->id]);
        $checkout = ItemCheckout::factory()->create([
            'item_id' => $item->id,
            'user_id' => $this->user->id,
            'expected_return_at' => now()->subDays(1),
        ]);

        $notification = new CheckoutOverdueNotification($checkout);
        $mail = $notification->toMail($this->user);
        $rendered = $mail->render();

        $this->assertStringContainsString('/locations/' . $this->location->id . '/items/' . $item->id, $rendered);
    }

    // ─── toArray() ─────────────────────────────────────────────────────

    public function test_to_array_returns_correct_structure(): void
    {
        $item = Item::factory()->create([
            'location_id' => $this->location->id,
            'name' => 'Centrifuge',
        ]);
        $checkout = ItemCheckout::factory()->create([
            'item_id' => $item->id,
            'user_id' => $this->user->id,
            'quantity' => 1,
            'expected_return_at' => now()->subDays(5),
        ]);

        $notification = new CheckoutOverdueNotification($checkout);
        $data = $notification->toArray($this->user);

        $this->assertEquals('checkout_overdue', $data['type']);
        $this->assertEquals('Overdue Checkout', $data['title']);
        $this->assertEquals($checkout->id, $data['checkout_id']);
        $this->assertEquals($item->id, $data['item_id']);
        $this->assertEquals('Centrifuge', $data['item_name']);
        $this->assertEquals($this->location->id, $data['location_id']);
        $this->assertEquals(1, $data['quantity']);
        $this->assertEquals(5, $data['days_overdue']);
        $this->assertStringContainsString('Centrifuge', $data['message']);
        $this->assertStringContainsString('/locations/' . $this->location->id . '/items/' . $item->id, $data['url']);
    }
}
