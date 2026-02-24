<?php

namespace Tests\Unit\Notifications;

use App\Models\Location;
use App\Models\NotificationPreference;
use App\Models\PurchaseOrder;
use App\Models\User;
use App\Models\Vendor;
use App\Notifications\PurchaseOrderItemsReceivedNotification;
use App\Notifications\PurchaseOrderItemsUnreceivedNotification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class PurchaseOrderNotificationsTest extends TestCase
{
    use RefreshDatabase;

    private User $user;
    private Location $location;
    private Vendor $vendor;
    private PurchaseOrder $purchaseOrder;

    protected function setUp(): void
    {
        parent::setUp();

        $this->user = User::factory()->create();
        $this->location = Location::factory()->create(['name' => 'Test Lab']);
        $this->vendor = Vendor::factory()->create([
            'name' => 'Test Vendor',
            'location_id' => $this->location->id,
        ]);
        $this->purchaseOrder = PurchaseOrder::factory()->create([
            'location_id' => $this->location->id,
            'vendor_id' => $this->vendor->id,
            'status' => PurchaseOrder::STATUS_ORDERED,
        ]);
    }

    // ─── PurchaseOrderItemsReceivedNotification — via() ─────────────────

    public function test_received_via_returns_both_channels_by_default(): void
    {
        $notification = new PurchaseOrderItemsReceivedNotification(
            $this->purchaseOrder,
            [['name' => 'Item A', 'quantity_received' => 5]],
            false
        );

        $channels = $notification->via($this->user);

        $this->assertContains('database', $channels);
        $this->assertContains('mail', $channels);
    }

    public function test_received_via_respects_disabled_in_app_preference(): void
    {
        NotificationPreference::create([
            'user_id' => $this->user->id,
            'location_id' => $this->location->id,
            'notification_type' => 'purchase_order_items_received',
            'in_app_enabled' => false,
            'email_enabled' => true,
        ]);

        $notification = new PurchaseOrderItemsReceivedNotification(
            $this->purchaseOrder,
            [['name' => 'Item A', 'quantity_received' => 5]],
            false
        );

        $channels = $notification->via($this->user);

        $this->assertNotContains('database', $channels);
        $this->assertContains('mail', $channels);
    }

    public function test_received_via_respects_disabled_email_preference(): void
    {
        NotificationPreference::create([
            'user_id' => $this->user->id,
            'location_id' => $this->location->id,
            'notification_type' => 'purchase_order_items_received',
            'in_app_enabled' => true,
            'email_enabled' => false,
        ]);

        $notification = new PurchaseOrderItemsReceivedNotification(
            $this->purchaseOrder,
            [['name' => 'Item A', 'quantity_received' => 5]],
            false
        );

        $channels = $notification->via($this->user);

        $this->assertContains('database', $channels);
        $this->assertNotContains('mail', $channels);
    }

    public function test_received_via_explicitly_loads_location_for_queue_safety(): void
    {
        // Create a PO without the location relation loaded
        $po = PurchaseOrder::factory()->create([
            'location_id' => $this->location->id,
            'vendor_id' => $this->vendor->id,
        ]);
        $freshPo = PurchaseOrder::find($po->id);
        // Unset the loaded relation to simulate queue deserialization
        $freshPo->unsetRelation('location');

        $notification = new PurchaseOrderItemsReceivedNotification(
            $freshPo,
            [['name' => 'Item A', 'quantity_received' => 1]],
            false
        );

        $channels = $notification->via($this->user);

        // Should still work (channels returned) even without pre-loaded relation
        $this->assertContains('database', $channels);
        $this->assertContains('mail', $channels);
    }

    // ─── PurchaseOrderItemsReceivedNotification — toMail() ──────────────

    public function test_received_to_mail_lists_items_with_quantities(): void
    {
        $items = [
            ['name' => 'Widget A', 'quantity_received' => 10],
            ['name' => 'Widget B', 'quantity_received' => 5],
        ];

        $notification = new PurchaseOrderItemsReceivedNotification(
            $this->purchaseOrder, $items, false
        );

        $mail = $notification->toMail($this->user);
        $rendered = $mail->render();

        $this->assertStringContainsString('Widget A', $rendered);
        $this->assertStringContainsString('Qty: 10', $rendered);
        $this->assertStringContainsString('Widget B', $rendered);
        $this->assertStringContainsString('Qty: 5', $rendered);
    }

    public function test_received_to_mail_includes_vendor_name(): void
    {
        $notification = new PurchaseOrderItemsReceivedNotification(
            $this->purchaseOrder,
            [['name' => 'Item A', 'quantity_received' => 1]],
            false
        );

        $mail = $notification->toMail($this->user);
        $rendered = $mail->render();

        $this->assertStringContainsString('Test Vendor', $rendered);
    }

    public function test_received_to_mail_shows_fully_received_status(): void
    {
        $notification = new PurchaseOrderItemsReceivedNotification(
            $this->purchaseOrder,
            [['name' => 'Item A', 'quantity_received' => 1]],
            true
        );

        $mail = $notification->toMail($this->user);
        $rendered = $mail->render();

        $this->assertStringContainsString('Fully Received', $rendered);
    }

    public function test_received_to_mail_shows_partially_received_status(): void
    {
        $notification = new PurchaseOrderItemsReceivedNotification(
            $this->purchaseOrder,
            [['name' => 'Item A', 'quantity_received' => 1]],
            false
        );

        $mail = $notification->toMail($this->user);
        $rendered = $mail->render();

        $this->assertStringContainsString('Partially Received', $rendered);
    }

    public function test_received_to_mail_includes_order_number(): void
    {
        $notification = new PurchaseOrderItemsReceivedNotification(
            $this->purchaseOrder,
            [['name' => 'Item A', 'quantity_received' => 1]],
            false
        );

        $mail = $notification->toMail($this->user);

        $this->assertStringContainsString($this->purchaseOrder->order_number, $mail->subject);
    }

    // ─── PurchaseOrderItemsReceivedNotification — toArray() ─────────────

    public function test_received_to_array_returns_correct_structure(): void
    {
        $items = [['name' => 'Item A', 'quantity_received' => 5]];

        $notification = new PurchaseOrderItemsReceivedNotification(
            $this->purchaseOrder, $items, false
        );

        $data = $notification->toArray($this->user);

        $this->assertEquals('purchase_order_items_received', $data['type']);
        $this->assertEquals('Items Received', $data['title']);
        $this->assertEquals($this->purchaseOrder->id, $data['purchase_order_id']);
        $this->assertEquals($this->purchaseOrder->order_number, $data['purchase_order_number']);
        $this->assertEquals('Test Vendor', $data['vendor_name']);
        $this->assertEquals($this->location->id, $data['location_id']);
        $this->assertEquals('Test Lab', $data['location_name']);
        $this->assertEquals($items, $data['received_items']);
        $this->assertEquals(1, $data['item_count']);
        $this->assertFalse($data['is_fully_received']);
        $this->assertEquals('Partially Received', $data['status']);
        $this->assertStringContainsString('/purchase-orders/' . $this->purchaseOrder->id, $data['url']);
    }

    public function test_received_to_array_truncates_items_at_3_with_and_more_pattern(): void
    {
        $items = [
            ['name' => 'Alpha', 'quantity_received' => 1],
            ['name' => 'Beta', 'quantity_received' => 2],
            ['name' => 'Gamma', 'quantity_received' => 3],
            ['name' => 'Delta', 'quantity_received' => 4],
            ['name' => 'Epsilon', 'quantity_received' => 5],
        ];

        $notification = new PurchaseOrderItemsReceivedNotification(
            $this->purchaseOrder, $items, true
        );

        $data = $notification->toArray($this->user);

        $this->assertStringContainsString('Alpha', $data['message']);
        $this->assertStringContainsString('Beta', $data['message']);
        $this->assertStringContainsString('Gamma', $data['message']);
        $this->assertStringNotContainsString('Delta', $data['message']);
        $this->assertStringContainsString('and 2 more', $data['message']);
        $this->assertEquals(5, $data['item_count']);
    }

    public function test_received_to_array_single_item_uses_singular_message(): void
    {
        $items = [['name' => 'Widget', 'quantity_received' => 3]];

        $notification = new PurchaseOrderItemsReceivedNotification(
            $this->purchaseOrder, $items, false
        );

        $data = $notification->toArray($this->user);

        $this->assertStringStartsWith('Item received:', $data['message']);
    }

    public function test_received_to_array_multiple_items_uses_plural_message(): void
    {
        $items = [
            ['name' => 'Widget A', 'quantity_received' => 1],
            ['name' => 'Widget B', 'quantity_received' => 2],
        ];

        $notification = new PurchaseOrderItemsReceivedNotification(
            $this->purchaseOrder, $items, false
        );

        $data = $notification->toArray($this->user);

        $this->assertStringStartsWith('Items received:', $data['message']);
    }

    public function test_received_to_array_is_fully_received_flag(): void
    {
        $items = [['name' => 'Item A', 'quantity_received' => 1]];

        $fullyReceived = new PurchaseOrderItemsReceivedNotification(
            $this->purchaseOrder, $items, true
        );
        $partiallyReceived = new PurchaseOrderItemsReceivedNotification(
            $this->purchaseOrder, $items, false
        );

        $this->assertTrue($fullyReceived->toArray($this->user)['is_fully_received']);
        $this->assertEquals('Fully Received', $fullyReceived->toArray($this->user)['status']);

        $this->assertFalse($partiallyReceived->toArray($this->user)['is_fully_received']);
        $this->assertEquals('Partially Received', $partiallyReceived->toArray($this->user)['status']);
    }

    // ─── PurchaseOrderItemsUnreceivedNotification — via() ───────────────

    public function test_unreceived_via_returns_both_channels_by_default(): void
    {
        $notification = new PurchaseOrderItemsUnreceivedNotification(
            $this->purchaseOrder,
            [['name' => 'Item A', 'quantity_unreceived' => 5]]
        );

        $channels = $notification->via($this->user);

        $this->assertContains('database', $channels);
        $this->assertContains('mail', $channels);
    }

    public function test_unreceived_via_respects_disabled_preference(): void
    {
        NotificationPreference::create([
            'user_id' => $this->user->id,
            'location_id' => $this->location->id,
            'notification_type' => 'purchase_order_items_unreceived',
            'in_app_enabled' => false,
            'email_enabled' => false,
        ]);

        $notification = new PurchaseOrderItemsUnreceivedNotification(
            $this->purchaseOrder,
            [['name' => 'Item A', 'quantity_unreceived' => 5]]
        );

        $channels = $notification->via($this->user);

        $this->assertEmpty($channels);
    }

    // ─── PurchaseOrderItemsUnreceivedNotification — toMail() ────────────

    public function test_unreceived_to_mail_lists_items_with_quantities(): void
    {
        $items = [
            ['name' => 'Widget X', 'quantity_unreceived' => 7],
            ['name' => 'Widget Y', 'quantity_unreceived' => 3],
        ];

        $notification = new PurchaseOrderItemsUnreceivedNotification(
            $this->purchaseOrder, $items
        );

        $mail = $notification->toMail($this->user);
        $rendered = $mail->render();

        $this->assertStringContainsString('Widget X', $rendered);
        $this->assertStringContainsString('Qty: 7', $rendered);
        $this->assertStringContainsString('Widget Y', $rendered);
        $this->assertStringContainsString('Qty: 3', $rendered);
    }

    public function test_unreceived_to_mail_includes_vendor_and_order_info(): void
    {
        $notification = new PurchaseOrderItemsUnreceivedNotification(
            $this->purchaseOrder,
            [['name' => 'Item A', 'quantity_unreceived' => 1]]
        );

        $mail = $notification->toMail($this->user);
        $rendered = $mail->render();

        $this->assertStringContainsString('Test Vendor', $rendered);
        $this->assertStringContainsString($this->purchaseOrder->order_number, $rendered);
        $this->assertStringContainsString('Un-received', $mail->subject);
    }

    public function test_unreceived_to_mail_shows_purchase_order_status(): void
    {
        $this->purchaseOrder->update(['status' => PurchaseOrder::STATUS_PARTIALLY_RECEIVED]);

        $notification = new PurchaseOrderItemsUnreceivedNotification(
            $this->purchaseOrder,
            [['name' => 'Item A', 'quantity_unreceived' => 1]]
        );

        $mail = $notification->toMail($this->user);
        $rendered = $mail->render();

        $this->assertStringContainsString('Partially received', $rendered);
    }

    // ─── PurchaseOrderItemsUnreceivedNotification — toArray() ───────────

    public function test_unreceived_to_array_returns_correct_structure(): void
    {
        $items = [['name' => 'Item A', 'quantity_unreceived' => 5]];

        $notification = new PurchaseOrderItemsUnreceivedNotification(
            $this->purchaseOrder, $items
        );

        $data = $notification->toArray($this->user);

        $this->assertEquals('purchase_order_items_unreceived', $data['type']);
        $this->assertEquals('Items Un-received', $data['title']);
        $this->assertEquals($this->purchaseOrder->id, $data['purchase_order_id']);
        $this->assertEquals($this->purchaseOrder->order_number, $data['purchase_order_number']);
        $this->assertEquals('Test Vendor', $data['vendor_name']);
        $this->assertEquals($this->location->id, $data['location_id']);
        $this->assertEquals('Test Lab', $data['location_name']);
        $this->assertEquals($items, $data['unreceived_items']);
        $this->assertEquals(1, $data['item_count']);
        $this->assertStringContainsString('/purchase-orders/' . $this->purchaseOrder->id, $data['url']);
    }

    public function test_unreceived_to_array_truncates_items_at_3_with_and_more_pattern(): void
    {
        $items = [
            ['name' => 'Alpha', 'quantity_unreceived' => 1],
            ['name' => 'Beta', 'quantity_unreceived' => 2],
            ['name' => 'Gamma', 'quantity_unreceived' => 3],
            ['name' => 'Delta', 'quantity_unreceived' => 4],
        ];

        $notification = new PurchaseOrderItemsUnreceivedNotification(
            $this->purchaseOrder, $items
        );

        $data = $notification->toArray($this->user);

        $this->assertStringContainsString('Alpha', $data['message']);
        $this->assertStringContainsString('Beta', $data['message']);
        $this->assertStringContainsString('Gamma', $data['message']);
        $this->assertStringNotContainsString('Delta', $data['message']);
        $this->assertStringContainsString('and 1 more', $data['message']);
    }

    public function test_unreceived_to_array_single_item_uses_singular_message(): void
    {
        $items = [['name' => 'Widget', 'quantity_unreceived' => 3]];

        $notification = new PurchaseOrderItemsUnreceivedNotification(
            $this->purchaseOrder, $items
        );

        $data = $notification->toArray($this->user);

        $this->assertStringStartsWith('Item un-received:', $data['message']);
    }

    public function test_unreceived_to_array_multiple_items_uses_plural_message(): void
    {
        $items = [
            ['name' => 'Widget A', 'quantity_unreceived' => 1],
            ['name' => 'Widget B', 'quantity_unreceived' => 2],
        ];

        $notification = new PurchaseOrderItemsUnreceivedNotification(
            $this->purchaseOrder, $items
        );

        $data = $notification->toArray($this->user);

        $this->assertStringStartsWith('Items un-received:', $data['message']);
    }
}
