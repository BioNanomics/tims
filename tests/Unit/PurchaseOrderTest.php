<?php

namespace Tests\Unit;

use App\Models\Location;
use App\Models\PurchaseOrder;
use App\Models\PurchaseOrderItem;
use App\Models\User;
use App\Models\Vendor;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class PurchaseOrderTest extends TestCase
{
    use RefreshDatabase;

    // ========== Relationship Tests ==========

    public function test_belongs_to_location(): void
    {
        $location = Location::factory()->create();
        $order = PurchaseOrder::factory()->create([
            'location_id' => $location->id,
        ]);

        $this->assertInstanceOf(Location::class, $order->location);
        $this->assertEquals($location->id, $order->location->id);
    }

    public function test_belongs_to_vendor(): void
    {
        $vendor = Vendor::factory()->create();
        $order = PurchaseOrder::factory()->create([
            'vendor_id' => $vendor->id,
        ]);

        $this->assertInstanceOf(Vendor::class, $order->vendor);
        $this->assertEquals($vendor->id, $order->vendor->id);
    }

    public function test_belongs_to_ordered_by_user(): void
    {
        $user = User::factory()->create();
        $order = PurchaseOrder::factory()->create([
            'ordered_by' => $user->id,
        ]);

        $this->assertInstanceOf(User::class, $order->orderedBy);
        $this->assertEquals($user->id, $order->orderedBy->id);
    }

    public function test_has_many_items(): void
    {
        $order = PurchaseOrder::factory()->create();
        $items = PurchaseOrderItem::factory()->count(3)->create([
            'purchase_order_id' => $order->id,
        ]);

        $this->assertCount(3, $order->items);
        $this->assertInstanceOf(PurchaseOrderItem::class, $order->items->first());
    }

    // ========== Status Constant Tests ==========

    public function test_status_constants_are_defined(): void
    {
        $this->assertEquals('draft', PurchaseOrder::STATUS_DRAFT);
        $this->assertEquals('ordered', PurchaseOrder::STATUS_ORDERED);
        $this->assertEquals('partially_received', PurchaseOrder::STATUS_PARTIALLY_RECEIVED);
        $this->assertEquals('received', PurchaseOrder::STATUS_RECEIVED);
        $this->assertEquals('cancelled', PurchaseOrder::STATUS_CANCELLED);
    }

    // ========== Order Number Generation Tests ==========

    public function test_order_number_is_auto_generated_on_creation(): void
    {
        $location = Location::factory()->create();
        $order = PurchaseOrder::factory()->create([
            'location_id' => $location->id,
        ]);

        $this->assertNotNull($order->order_number);
        $this->assertStringStartsWith('PO-' . $location->id . '-', $order->order_number);
    }

    public function test_generate_order_number_creates_correct_format(): void
    {
        $location = Location::factory()->create();
        $orderNumber = PurchaseOrder::generateOrderNumber($location->id);

        $expectedPrefix = 'PO-' . $location->id . '-' . now()->format('Ymd');
        $this->assertStringStartsWith($expectedPrefix, $orderNumber);
        $this->assertStringEndsWith('-0001', $orderNumber);
    }

    public function test_generate_order_number_increments_sequence(): void
    {
        $location = Location::factory()->create();

        // Create first order
        $order1 = PurchaseOrder::factory()->create([
            'location_id' => $location->id,
        ]);

        // Create second order
        $order2 = PurchaseOrder::factory()->create([
            'location_id' => $location->id,
        ]);

        $this->assertStringEndsWith('-0001', $order1->order_number);
        $this->assertStringEndsWith('-0002', $order2->order_number);
    }

    // ========== Status Check Methods Tests ==========

    public function test_is_fully_received_returns_true_when_all_items_received(): void
    {
        $order = PurchaseOrder::factory()->create();
        PurchaseOrderItem::factory()->create([
            'purchase_order_id' => $order->id,
            'quantity_ordered' => 10,
            'quantity_received' => 10,
        ]);
        PurchaseOrderItem::factory()->create([
            'purchase_order_id' => $order->id,
            'quantity_ordered' => 5,
            'quantity_received' => 5,
        ]);

        $this->assertTrue($order->isFullyReceived());
    }

    public function test_is_fully_received_returns_false_when_some_items_not_received(): void
    {
        $order = PurchaseOrder::factory()->create();
        PurchaseOrderItem::factory()->create([
            'purchase_order_id' => $order->id,
            'quantity_ordered' => 10,
            'quantity_received' => 10,
        ]);
        PurchaseOrderItem::factory()->create([
            'purchase_order_id' => $order->id,
            'quantity_ordered' => 5,
            'quantity_received' => 3,
        ]);

        $this->assertFalse($order->isFullyReceived());
    }

    public function test_is_partially_received_returns_true_when_some_items_received(): void
    {
        $order = PurchaseOrder::factory()->create();
        PurchaseOrderItem::factory()->create([
            'purchase_order_id' => $order->id,
            'quantity_ordered' => 10,
            'quantity_received' => 5,
        ]);

        $this->assertTrue($order->isPartiallyReceived());
    }

    public function test_is_partially_received_returns_false_when_no_items_received(): void
    {
        $order = PurchaseOrder::factory()->create();
        PurchaseOrderItem::factory()->create([
            'purchase_order_id' => $order->id,
            'quantity_ordered' => 10,
            'quantity_received' => 0,
        ]);

        $this->assertFalse($order->isPartiallyReceived());
    }

    // ========== Update Status Method Tests ==========

    public function test_update_status_sets_to_received_when_fully_received(): void
    {
        $order = PurchaseOrder::factory()->create([
            'status' => PurchaseOrder::STATUS_ORDERED,
        ]);
        PurchaseOrderItem::factory()->create([
            'purchase_order_id' => $order->id,
            'quantity_ordered' => 10,
            'quantity_received' => 10,
        ]);

        $order->updateStatus();

        $this->assertEquals(PurchaseOrder::STATUS_RECEIVED, $order->status);
    }

    public function test_update_status_sets_to_partially_received_when_some_received(): void
    {
        $order = PurchaseOrder::factory()->create([
            'status' => PurchaseOrder::STATUS_ORDERED,
        ]);
        PurchaseOrderItem::factory()->create([
            'purchase_order_id' => $order->id,
            'quantity_ordered' => 10,
            'quantity_received' => 5,
        ]);

        $order->updateStatus();

        $this->assertEquals(PurchaseOrder::STATUS_PARTIALLY_RECEIVED, $order->status);
    }

    public function test_update_status_does_not_change_cancelled_orders(): void
    {
        $order = PurchaseOrder::factory()->create([
            'status' => PurchaseOrder::STATUS_CANCELLED,
        ]);
        PurchaseOrderItem::factory()->create([
            'purchase_order_id' => $order->id,
            'quantity_ordered' => 10,
            'quantity_received' => 10,
        ]);

        $order->updateStatus();

        $this->assertEquals(PurchaseOrder::STATUS_CANCELLED, $order->status);
    }

    // ========== Computed Attribute Tests ==========

    public function test_total_items_attribute_sums_quantity_ordered(): void
    {
        $order = PurchaseOrder::factory()->create();
        PurchaseOrderItem::factory()->create([
            'purchase_order_id' => $order->id,
            'quantity_ordered' => 10,
        ]);
        PurchaseOrderItem::factory()->create([
            'purchase_order_id' => $order->id,
            'quantity_ordered' => 5,
        ]);
        PurchaseOrderItem::factory()->create([
            'purchase_order_id' => $order->id,
            'quantity_ordered' => 3,
        ]);

        $this->assertEquals(18, $order->total_items);
    }

    public function test_total_cost_attribute_calculates_correctly(): void
    {
        $order = PurchaseOrder::factory()->create();
        PurchaseOrderItem::factory()->create([
            'purchase_order_id' => $order->id,
            'quantity_ordered' => 10,
            'unit_cost' => 5.50,
        ]);
        PurchaseOrderItem::factory()->create([
            'purchase_order_id' => $order->id,
            'quantity_ordered' => 5,
            'unit_cost' => 12.00,
        ]);

        // 10 * 5.50 + 5 * 12.00 = 55.00 + 60.00 = 115.00
        $this->assertEquals(115.00, $order->total_cost);
    }

    public function test_total_cost_handles_null_unit_costs(): void
    {
        $order = PurchaseOrder::factory()->create();
        PurchaseOrderItem::factory()->create([
            'purchase_order_id' => $order->id,
            'quantity_ordered' => 10,
            'unit_cost' => null,
        ]);
        PurchaseOrderItem::factory()->create([
            'purchase_order_id' => $order->id,
            'quantity_ordered' => 5,
            'unit_cost' => 12.00,
        ]);

        // 10 * 0 + 5 * 12.00 = 60.00
        $this->assertEquals(60.00, $order->total_cost);
    }

    // ========== Attribute Casting Tests ==========

    public function test_order_date_is_cast_to_date(): void
    {
        $date = now();
        $order = PurchaseOrder::factory()->create([
            'order_date' => $date->format('Y-m-d'),
        ]);

        $this->assertInstanceOf(\Illuminate\Support\Carbon::class, $order->order_date);
        $this->assertEquals($date->format('Y-m-d'), $order->order_date->format('Y-m-d'));
    }

    public function test_expected_delivery_date_is_cast_to_date(): void
    {
        $date = now()->addDays(7);
        $order = PurchaseOrder::factory()->create([
            'expected_delivery_date' => $date->format('Y-m-d'),
        ]);

        $this->assertInstanceOf(\Illuminate\Support\Carbon::class, $order->expected_delivery_date);
        $this->assertEquals($date->format('Y-m-d'), $order->expected_delivery_date->format('Y-m-d'));
    }

    public function test_expected_delivery_date_can_be_null(): void
    {
        $order = PurchaseOrder::factory()->create([
            'expected_delivery_date' => null,
        ]);

        $this->assertNull($order->expected_delivery_date);
    }

    // ========== Soft Delete Tests ==========

    public function test_purchase_order_can_be_soft_deleted(): void
    {
        $order = PurchaseOrder::factory()->create();
        $orderId = $order->id;

        $order->delete();

        $this->assertSoftDeleted('purchase_orders', ['id' => $orderId]);
        $this->assertNotNull($order->fresh()->deleted_at);
    }

    public function test_soft_deleted_orders_can_be_restored(): void
    {
        $order = PurchaseOrder::factory()->create();
        $order->delete();

        $order->restore();

        $this->assertNull($order->fresh()->deleted_at);
        $this->assertDatabaseHas('purchase_orders', [
            'id' => $order->id,
            'deleted_at' => null,
        ]);
    }

    // ========== Factory Tests ==========

    public function test_factory_creates_valid_purchase_order(): void
    {
        $order = PurchaseOrder::factory()->create();

        $this->assertNotNull($order->id);
        $this->assertNotNull($order->location_id);
        $this->assertNotNull($order->vendor_id);
        $this->assertNotNull($order->order_number);
        $this->assertNotNull($order->status);
        $this->assertNotNull($order->order_date);
        $this->assertNotNull($order->ordered_by);
    }
}


