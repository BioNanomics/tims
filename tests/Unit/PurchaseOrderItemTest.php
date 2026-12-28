<?php

namespace Tests\Unit;

use App\Models\Item;
use App\Models\PurchaseOrder;
use App\Models\PurchaseOrderItem;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class PurchaseOrderItemTest extends TestCase
{
    use RefreshDatabase;

    // ========== Relationship Tests ==========

    public function test_belongs_to_purchase_order(): void
    {
        $order = PurchaseOrder::factory()->create();
        $orderItem = PurchaseOrderItem::factory()->create([
            'purchase_order_id' => $order->id,
        ]);

        $this->assertInstanceOf(PurchaseOrder::class, $orderItem->purchaseOrder);
        $this->assertEquals($order->id, $orderItem->purchaseOrder->id);
    }

    public function test_belongs_to_item_when_linked(): void
    {
        $item = Item::factory()->create();
        $orderItem = PurchaseOrderItem::factory()->create([
            'item_id' => $item->id,
        ]);

        $this->assertInstanceOf(Item::class, $orderItem->item);
        $this->assertEquals($item->id, $orderItem->item->id);
    }

    public function test_item_relationship_is_null_for_free_text_items(): void
    {
        $orderItem = PurchaseOrderItem::factory()->create([
            'item_id' => null,
        ]);

        $this->assertNull($orderItem->item);
    }

    // ========== Remaining Quantity Attribute Tests ==========

    public function test_remaining_quantity_calculates_correctly(): void
    {
        $orderItem = PurchaseOrderItem::factory()->create([
            'quantity_ordered' => 100,
            'quantity_received' => 40,
        ]);

        $this->assertEquals(60, $orderItem->remaining_quantity);
    }

    public function test_remaining_quantity_is_zero_when_fully_received(): void
    {
        $orderItem = PurchaseOrderItem::factory()->create([
            'quantity_ordered' => 50,
            'quantity_received' => 50,
        ]);

        $this->assertEquals(0, $orderItem->remaining_quantity);
    }

    public function test_remaining_quantity_is_never_negative(): void
    {
        $orderItem = PurchaseOrderItem::factory()->create([
            'quantity_ordered' => 50,
            'quantity_received' => 60, // Over-received (shouldn't happen, but test the logic)
        ]);

        $this->assertEquals(0, $orderItem->remaining_quantity);
        $this->assertGreaterThanOrEqual(0, $orderItem->remaining_quantity);
    }

    public function test_remaining_quantity_when_nothing_received(): void
    {
        $orderItem = PurchaseOrderItem::factory()->create([
            'quantity_ordered' => 100,
            'quantity_received' => 0,
        ]);

        $this->assertEquals(100, $orderItem->remaining_quantity);
    }

    // ========== Attribute Casting Tests ==========

    public function test_quantity_ordered_is_cast_to_integer(): void
    {
        $orderItem = PurchaseOrderItem::factory()->create([
            'quantity_ordered' => '50',
        ]);

        $this->assertIsInt($orderItem->quantity_ordered);
        $this->assertEquals(50, $orderItem->quantity_ordered);
    }

    public function test_quantity_received_is_cast_to_integer(): void
    {
        $orderItem = PurchaseOrderItem::factory()->create([
            'quantity_received' => '25',
        ]);

        $this->assertIsInt($orderItem->quantity_received);
        $this->assertEquals(25, $orderItem->quantity_received);
    }

    public function test_unit_cost_is_cast_to_decimal(): void
    {
        $orderItem = PurchaseOrderItem::factory()->create([
            'unit_cost' => 12.5,
        ]);

        $this->assertEquals('12.5000', $orderItem->unit_cost);
    }

    public function test_unit_cost_can_be_null(): void
    {
        $orderItem = PurchaseOrderItem::factory()->create([
            'unit_cost' => null,
        ]);

        $this->assertNull($orderItem->unit_cost);
    }

    // ========== Fillable Attributes Tests ==========

    public function test_fillable_attributes_can_be_mass_assigned(): void
    {
        $order = PurchaseOrder::factory()->create();
        $item = Item::factory()->create();

        $data = [
            'purchase_order_id' => $order->id,
            'item_id' => $item->id,
            'item_name' => 'Test Item',
            'quantity_ordered' => 100,
            'quantity_received' => 50,
            'unit_cost' => 15.99,
            'notes' => 'Test notes',
        ];

        $orderItem = PurchaseOrderItem::create($data);

        $this->assertEquals($data['purchase_order_id'], $orderItem->purchase_order_id);
        $this->assertEquals($data['item_id'], $orderItem->item_id);
        $this->assertEquals($data['item_name'], $orderItem->item_name);
        $this->assertEquals($data['quantity_ordered'], $orderItem->quantity_ordered);
        $this->assertEquals($data['quantity_received'], $orderItem->quantity_received);
        $this->assertEquals($data['unit_cost'], $orderItem->unit_cost);
        $this->assertEquals($data['notes'], $orderItem->notes);
    }

    // ========== Factory Tests ==========

    public function test_factory_creates_valid_purchase_order_item(): void
    {
        $orderItem = PurchaseOrderItem::factory()->create();

        $this->assertNotNull($orderItem->id);
        $this->assertNotNull($orderItem->purchase_order_id);
        $this->assertNotNull($orderItem->item_name);
        $this->assertNotNull($orderItem->quantity_ordered);
        $this->assertIsInt($orderItem->quantity_received);
    }
}

