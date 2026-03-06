<?php

namespace Tests\Unit\Notifications;

use App\Models\Location;
use App\Models\NotificationPreference;
use App\Models\ShoppingListItem;
use App\Models\User;
use App\Models\Vendor;
use App\Notifications\UrgentShoppingListItemNotification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class UrgentShoppingListItemNotificationTest extends TestCase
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

        $notification = new UrgentShoppingListItemNotification($item);
        $channels = $notification->via($this->user);

        $this->assertContains('database', $channels);
        $this->assertContains('mail', $channels);
    }

    public function test_via_respects_disabled_preference(): void
    {
        NotificationPreference::create([
            'user_id' => $this->user->id,
            'location_id' => $this->location->id,
            'notification_type' => 'shopping_list_urgent',
            'in_app_enabled' => false,
            'email_enabled' => false,
        ]);

        $item = ShoppingListItem::factory()->create([
            'location_id' => $this->location->id,
            'needed_by' => now()->addDays(3),
        ]);

        $notification = new UrgentShoppingListItemNotification($item);
        $channels = $notification->via($this->user);

        $this->assertEmpty($channels);
    }

    public function test_via_explicitly_loads_location_for_queue_safety(): void
    {
        $item = ShoppingListItem::factory()->create([
            'location_id' => $this->location->id,
            'needed_by' => now()->addDays(3),
        ]);

        // Simulate queue deserialization by unsetting the loaded relation
        $freshItem = ShoppingListItem::find($item->id);
        $freshItem->unsetRelation('location');

        $notification = new UrgentShoppingListItemNotification($freshItem);
        $channels = $notification->via($this->user);

        $this->assertContains('database', $channels);
        $this->assertContains('mail', $channels);
    }

    // ─── toMail() ──────────────────────────────────────────────────────

    public function test_to_mail_subject_indicates_overdue_when_past_due(): void
    {
        $item = ShoppingListItem::factory()->create([
            'location_id' => $this->location->id,
            'item_name' => 'Overdue Reagent',
            'needed_by' => now()->subDays(2),
        ]);

        $notification = new UrgentShoppingListItemNotification($item);
        $mail = $notification->toMail($this->user);

        $this->assertStringContainsString('Overdue', $mail->subject);
    }

    public function test_to_mail_subject_indicates_needed_soon_when_future(): void
    {
        $item = ShoppingListItem::factory()->create([
            'location_id' => $this->location->id,
            'item_name' => 'Future Item',
            'needed_by' => now()->addDays(3),
        ]);

        $notification = new UrgentShoppingListItemNotification($item);
        $mail = $notification->toMail($this->user);

        $this->assertStringContainsString('Needed Soon', $mail->subject);
    }

    public function test_to_mail_subject_includes_location_name(): void
    {
        $item = ShoppingListItem::factory()->create([
            'location_id' => $this->location->id,
            'needed_by' => now()->addDays(3),
        ]);

        $notification = new UrgentShoppingListItemNotification($item);
        $mail = $notification->toMail($this->user);

        $this->assertStringContainsString('Main Lab', $mail->subject);
    }

    public function test_to_mail_includes_vendor_when_present(): void
    {
        $vendor = Vendor::factory()->create([
            'name' => 'Lab Supplies Co',
            'location_id' => $this->location->id,
        ]);

        $item = ShoppingListItem::factory()->create([
            'location_id' => $this->location->id,
            'vendor_id' => $vendor->id,
            'needed_by' => now()->addDays(3),
        ]);

        $notification = new UrgentShoppingListItemNotification($item);
        $mail = $notification->toMail($this->user);
        $rendered = $mail->render();

        $this->assertStringContainsString('Lab Supplies Co', $rendered);
    }

    public function test_to_mail_includes_product_url_when_present(): void
    {
        $item = ShoppingListItem::factory()->create([
            'location_id' => $this->location->id,
            'product_url' => 'https://example.com/product/123',
            'needed_by' => now()->addDays(3),
        ]);

        $notification = new UrgentShoppingListItemNotification($item);
        $mail = $notification->toMail($this->user);
        $rendered = $mail->render();

        $this->assertStringContainsString('https://example.com/product/123', $rendered);
    }

    public function test_to_mail_includes_notes_when_present(): void
    {
        $item = ShoppingListItem::factory()->create([
            'location_id' => $this->location->id,
            'notes' => 'Order from approved vendor only',
            'needed_by' => now()->addDays(3),
        ]);

        $notification = new UrgentShoppingListItemNotification($item);
        $mail = $notification->toMail($this->user);
        $rendered = $mail->render();

        $this->assertStringContainsString('Order from approved vendor only', $rendered);
    }

    public function test_to_mail_includes_item_details(): void
    {
        $item = ShoppingListItem::factory()->create([
            'location_id' => $this->location->id,
            'item_name' => 'Petri Dishes',
            'quantity' => 50,
            'needed_by' => now()->addDays(3),
        ]);

        $notification = new UrgentShoppingListItemNotification($item);
        $mail = $notification->toMail($this->user);
        $rendered = $mail->render();

        $this->assertStringContainsString('Petri Dishes', $rendered);
        $this->assertStringContainsString('50', $rendered);
    }

    // ─── toArray() ─────────────────────────────────────────────────────

    public function test_to_array_returns_correct_structure(): void
    {
        $vendor = Vendor::factory()->create([
            'name' => 'Vendor X',
            'location_id' => $this->location->id,
        ]);

        $item = ShoppingListItem::factory()->create([
            'location_id' => $this->location->id,
            'item_name' => 'Test Tubes',
            'quantity' => 100,
            'needed_by' => now()->addDays(5),
            'vendor_id' => $vendor->id,
            'product_url' => 'https://example.com/tubes',
            'notes' => 'Urgent order',
        ]);

        $notification = new UrgentShoppingListItemNotification($item);
        $data = $notification->toArray($this->user);

        $this->assertEquals('shopping_list_urgent', $data['type']);
        $this->assertEquals('Urgent Shopping List Item', $data['title']);
        $this->assertEquals($item->id, $data['shopping_list_item_id']);
        $this->assertEquals('Test Tubes', $data['item_name']);
        $this->assertEquals(100, $data['quantity']);
        $this->assertEquals('Vendor X', $data['vendor_name']);
        $this->assertEquals('https://example.com/tubes', $data['product_url']);
        $this->assertEquals('Urgent order', $data['notes']);
        $this->assertEquals($this->location->id, $data['location_id']);
        $this->assertEquals('Main Lab', $data['location_name']);
        $this->assertStringContainsString('Test Tubes', $data['message']);
        $this->assertStringContainsString('Main Lab', $data['message']);
        $this->assertStringContainsString('/shopping-list', $data['url']);
    }

    public function test_to_array_handles_no_vendor(): void
    {
        $item = ShoppingListItem::factory()->create([
            'location_id' => $this->location->id,
            'vendor_id' => null,
            'needed_by' => now()->addDays(3),
        ]);

        $notification = new UrgentShoppingListItemNotification($item);
        $data = $notification->toArray($this->user);

        $this->assertNull($data['vendor_name']);
    }

    // ─── getDaysUntilNeeded() (tested indirectly via getItemStatus()) ──

    public function test_item_status_shows_overdue_for_past_date(): void
    {
        $item = ShoppingListItem::factory()->create([
            'location_id' => $this->location->id,
            'needed_by' => now()->subDays(3),
        ]);

        $notification = new UrgentShoppingListItemNotification($item);
        $data = $notification->toArray($this->user);

        $this->assertStringContainsString('3 days overdue', $data['status']);
    }

    public function test_item_status_shows_singular_day_overdue(): void
    {
        $item = ShoppingListItem::factory()->create([
            'location_id' => $this->location->id,
            'needed_by' => now()->subDay(),
        ]);

        $notification = new UrgentShoppingListItemNotification($item);
        $data = $notification->toArray($this->user);

        $this->assertStringContainsString('1 day overdue', $data['status']);
        $this->assertStringNotContainsString('days', $data['status']);
    }

    public function test_item_status_shows_due_today(): void
    {
        $item = ShoppingListItem::factory()->create([
            'location_id' => $this->location->id,
            'needed_by' => now(),
        ]);

        $notification = new UrgentShoppingListItemNotification($item);
        $data = $notification->toArray($this->user);

        $this->assertEquals('Due today', $data['status']);
    }

    public function test_item_status_shows_due_in_future(): void
    {
        $item = ShoppingListItem::factory()->create([
            'location_id' => $this->location->id,
            'needed_by' => today()->addDays(5),
        ]);

        $notification = new UrgentShoppingListItemNotification($item);
        $data = $notification->toArray($this->user);

        $this->assertMatchesRegularExpression('/Due in \d+ days/', $data['status']);
    }

    public function test_item_status_shows_singular_day_in_future(): void
    {
        $item = ShoppingListItem::factory()->create([
            'location_id' => $this->location->id,
            'needed_by' => today()->addDays(2),
        ]);

        $notification = new UrgentShoppingListItemNotification($item);
        $data = $notification->toArray($this->user);

        $this->assertMatchesRegularExpression('/Due in \d+ day/', $data['status']);
    }

    public function test_item_status_shows_no_deadline_when_needed_by_is_null(): void
    {
        $item = ShoppingListItem::factory()->create([
            'location_id' => $this->location->id,
            'needed_by' => null,
        ]);

        $notification = new UrgentShoppingListItemNotification($item);
        $data = $notification->toArray($this->user);

        $this->assertEquals('No deadline', $data['status']);
    }

    public function test_to_array_needed_by_is_null_when_no_deadline(): void
    {
        $item = ShoppingListItem::factory()->create([
            'location_id' => $this->location->id,
            'needed_by' => null,
        ]);

        $notification = new UrgentShoppingListItemNotification($item);
        $data = $notification->toArray($this->user);

        $this->assertNull($data['needed_by']);
    }

    public function test_to_mail_shows_na_for_needed_by_when_null(): void
    {
        $item = ShoppingListItem::factory()->create([
            'location_id' => $this->location->id,
            'needed_by' => null,
        ]);

        $notification = new UrgentShoppingListItemNotification($item);
        $mail = $notification->toMail($this->user);
        $rendered = $mail->render();

        $this->assertStringContainsString('N/A', $rendered);
    }
}
