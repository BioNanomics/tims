<?php

namespace Tests\Unit\Notifications;

use App\Models\Location;
use App\Models\NotificationPreference;
use App\Models\PurchaseOrder;
use App\Models\User;
use App\Models\Vendor;
use App\Notifications\ShoppingListItemOrderedNotification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ShoppingListItemOrderedNotificationTest extends TestCase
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
        $purchaseOrder = PurchaseOrder::factory()->create([
            'location_id' => $this->location->id,
        ]);

        $items = [['name' => 'Gloves', 'quantity' => 5]];

        $notification = new ShoppingListItemOrderedNotification($purchaseOrder, $items);
        $channels = $notification->via($this->user);

        $this->assertContains('database', $channels);
        $this->assertContains('mail', $channels);
    }

    public function test_via_respects_disabled_preference(): void
    {
        NotificationPreference::create([
            'user_id' => $this->user->id,
            'location_id' => $this->location->id,
            'notification_type' => 'shopping_list_item_ordered',
            'in_app_enabled' => false,
            'email_enabled' => false,
        ]);

        $purchaseOrder = PurchaseOrder::factory()->create([
            'location_id' => $this->location->id,
        ]);

        $items = [['name' => 'Gloves', 'quantity' => 5]];

        $notification = new ShoppingListItemOrderedNotification($purchaseOrder, $items);
        $channels = $notification->via($this->user);

        $this->assertEmpty($channels);
    }

    // ─── toMail() ──────────────────────────────────────────────────────

    public function test_to_mail_singular_subject_for_single_item(): void
    {
        $vendor = Vendor::factory()->create([
            'name' => 'Lab Supplies Co',
            'location_id' => $this->location->id,
        ]);
        $purchaseOrder = PurchaseOrder::factory()->create([
            'location_id' => $this->location->id,
            'vendor_id' => $vendor->id,
            'order_number' => 'PO-001',
        ]);

        $items = [['name' => 'Gloves', 'quantity' => 5]];

        $notification = new ShoppingListItemOrderedNotification($purchaseOrder, $items);
        $mail = $notification->toMail($this->user);

        $this->assertEquals('Shopping List Item Ordered', $mail->subject);
    }

    public function test_to_mail_plural_subject_for_multiple_items(): void
    {
        $vendor = Vendor::factory()->create([
            'name' => 'Lab Supplies Co',
            'location_id' => $this->location->id,
        ]);
        $purchaseOrder = PurchaseOrder::factory()->create([
            'location_id' => $this->location->id,
            'vendor_id' => $vendor->id,
            'order_number' => 'PO-002',
        ]);

        $items = [
            ['name' => 'Gloves', 'quantity' => 5],
            ['name' => 'Masks', 'quantity' => 10],
        ];

        $notification = new ShoppingListItemOrderedNotification($purchaseOrder, $items);
        $mail = $notification->toMail($this->user);

        $this->assertEquals('Shopping List Items Ordered', $mail->subject);
    }

    public function test_to_mail_contains_item_details_and_po_number(): void
    {
        $vendor = Vendor::factory()->create([
            'name' => 'Lab Supplies Co',
            'location_id' => $this->location->id,
        ]);
        $purchaseOrder = PurchaseOrder::factory()->create([
            'location_id' => $this->location->id,
            'vendor_id' => $vendor->id,
            'order_number' => 'PO-123',
        ]);

        $items = [
            ['name' => 'Pipettes', 'quantity' => 3],
            ['name' => 'Test Tubes', 'quantity' => 100],
        ];

        $notification = new ShoppingListItemOrderedNotification($purchaseOrder, $items);
        $mail = $notification->toMail($this->user);
        $rendered = $mail->render();

        $this->assertStringContainsString('Pipettes', $rendered);
        $this->assertStringContainsString('Qty: 3', $rendered);
        $this->assertStringContainsString('Test Tubes', $rendered);
        $this->assertStringContainsString('Qty: 100', $rendered);
        $this->assertStringContainsString('PO-123', $rendered);
        $this->assertStringContainsString('Lab Supplies Co', $rendered);
    }

    public function test_to_mail_includes_expected_delivery_date_when_present(): void
    {
        $vendor = Vendor::factory()->create([
            'name' => 'Vendor X',
            'location_id' => $this->location->id,
        ]);
        $purchaseOrder = PurchaseOrder::factory()->create([
            'location_id' => $this->location->id,
            'vendor_id' => $vendor->id,
            'expected_delivery_date' => '2026-03-15',
        ]);

        $items = [['name' => 'Gloves', 'quantity' => 5]];

        $notification = new ShoppingListItemOrderedNotification($purchaseOrder, $items);
        $mail = $notification->toMail($this->user);
        $rendered = $mail->render();

        $this->assertStringContainsString('Mar 15, 2026', $rendered);
    }

    public function test_to_mail_contains_action_url(): void
    {
        $purchaseOrder = PurchaseOrder::factory()->create([
            'location_id' => $this->location->id,
        ]);

        $items = [['name' => 'Gloves', 'quantity' => 5]];

        $notification = new ShoppingListItemOrderedNotification($purchaseOrder, $items);
        $mail = $notification->toMail($this->user);
        $rendered = $mail->render();

        $this->assertStringContainsString('/locations/' . $this->location->id . '/purchase-orders/' . $purchaseOrder->id, $rendered);
    }

    // ─── toArray() ─────────────────────────────────────────────────────

    public function test_to_array_returns_correct_structure_for_single_item(): void
    {
        $vendor = Vendor::factory()->create([
            'name' => 'Lab Supplies Co',
            'location_id' => $this->location->id,
        ]);
        $purchaseOrder = PurchaseOrder::factory()->create([
            'location_id' => $this->location->id,
            'vendor_id' => $vendor->id,
            'order_number' => 'PO-456',
            'expected_delivery_date' => '2026-04-01',
        ]);

        $items = [['name' => 'Beakers', 'quantity' => 10]];

        $notification = new ShoppingListItemOrderedNotification($purchaseOrder, $items);
        $data = $notification->toArray($this->user);

        $this->assertEquals('shopping_list_item_ordered', $data['type']);
        $this->assertEquals('Shopping List Item Ordered', $data['title']);
        $this->assertEquals($purchaseOrder->id, $data['purchase_order_id']);
        $this->assertEquals('PO-456', $data['purchase_order_number']);
        $this->assertEquals('Lab Supplies Co', $data['vendor_name']);
        $this->assertEquals($this->location->id, $data['location_id']);
        $this->assertEquals('Main Lab', $data['location_name']);
        $this->assertEquals($items, $data['items']);
        $this->assertEquals(1, $data['item_count']);
        $this->assertEquals('2026-04-01', $data['expected_delivery_date']);
        $this->assertStringContainsString('Beakers', $data['message']);
        $this->assertStringContainsString('/locations/' . $this->location->id . '/purchase-orders/' . $purchaseOrder->id, $data['url']);
    }

    public function test_to_array_truncates_item_names_beyond_three(): void
    {
        $vendor = Vendor::factory()->create([
            'name' => 'Vendor Z',
            'location_id' => $this->location->id,
        ]);
        $purchaseOrder = PurchaseOrder::factory()->create([
            'location_id' => $this->location->id,
            'vendor_id' => $vendor->id,
        ]);

        $items = [
            ['name' => 'Item A', 'quantity' => 1],
            ['name' => 'Item B', 'quantity' => 2],
            ['name' => 'Item C', 'quantity' => 3],
            ['name' => 'Item D', 'quantity' => 4],
            ['name' => 'Item E', 'quantity' => 5],
        ];

        $notification = new ShoppingListItemOrderedNotification($purchaseOrder, $items);
        $data = $notification->toArray($this->user);

        $this->assertEquals(5, $data['item_count']);
        $this->assertStringContainsString('2 more', $data['message']);
    }

    public function test_to_array_handles_null_expected_delivery_date(): void
    {
        $vendor = Vendor::factory()->create([
            'name' => 'Vendor Y',
            'location_id' => $this->location->id,
        ]);
        $purchaseOrder = PurchaseOrder::factory()->create([
            'location_id' => $this->location->id,
            'vendor_id' => $vendor->id,
            'expected_delivery_date' => null,
        ]);

        $items = [['name' => 'Gloves', 'quantity' => 5]];

        $notification = new ShoppingListItemOrderedNotification($purchaseOrder, $items);
        $data = $notification->toArray($this->user);

        $this->assertNull($data['expected_delivery_date']);
    }
}
