<?php

namespace Tests\Feature;

use App\Models\Item;
use App\Models\Location;
use App\Models\PurchaseOrder;
use App\Models\PurchaseOrderItem;
use App\Models\ShoppingListItem;
use App\Models\User;
use App\Models\Vendor;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class PurchaseOrderTest extends TestCase
{
    use RefreshDatabase;

    public function test_inventory_manager_can_view_purchase_orders(): void
    {
        $user = User::factory()->create();
        $location = Location::factory()->create();
        $location->addUser($user, 'inventory_manager');

        $response = $this->actingAs($user)
            ->get(route('locations.purchase-orders.index', $location));

        $response->assertOk();
        $response->assertInertia(fn ($page) => $page
            ->component('Locations/PurchaseOrders/Index')
            ->has('location')
            ->has('orders')
        );
    }

    public function test_can_create_purchase_order(): void
    {
        $user = User::factory()->create();
        $location = Location::factory()->create();
        $location->addUser($user, 'inventory_manager');
        $vendor = Vendor::factory()->create(['location_id' => $location->id]);

        $response = $this->actingAs($user)
            ->post(route('locations.purchase-orders.store', $location), [
                'vendor_id' => $vendor->id,
                'order_date' => now()->format('Y-m-d'),
                'items' => [
                    [
                        'item_name' => 'Test Item 1',
                        'quantity_ordered' => 10,
                        'unit_cost' => 5.99,
                    ],
                    [
                        'item_name' => 'Test Item 2',
                        'quantity_ordered' => 5,
                        'unit_cost' => 12.50,
                    ],
                ],
            ]);

        $response->assertRedirect(route('locations.purchase-orders.index', $location));

        $this->assertDatabaseHas('purchase_orders', [
            'location_id' => $location->id,
            'vendor_id' => $vendor->id,
            'status' => PurchaseOrder::STATUS_DRAFT,
            'ordered_by' => $user->id,
        ]);

        $order = PurchaseOrder::where('location_id', $location->id)->first();
        $this->assertCount(2, $order->items);
    }

    public function test_order_number_is_auto_generated(): void
    {
        $user = User::factory()->create();
        $location = Location::factory()->create();
        $location->addUser($user, 'inventory_manager');
        $vendor = Vendor::factory()->create(['location_id' => $location->id]);

        $this->actingAs($user)
            ->post(route('locations.purchase-orders.store', $location), [
                'vendor_id' => $vendor->id,
                'order_date' => now()->format('Y-m-d'),
                'items' => [
                    ['item_name' => 'Test', 'quantity_ordered' => 1],
                ],
            ]);

        $order = PurchaseOrder::where('location_id', $location->id)->first();
        $this->assertNotEmpty($order->order_number);
        $this->assertStringStartsWith('PO-' . $location->id . '-', $order->order_number);
    }

    public function test_can_receive_purchase_order_items(): void
    {
        $user = User::factory()->create();
        $location = Location::factory()->create();
        $location->addUser($user, 'inventory_manager');
        $vendor = Vendor::factory()->create(['location_id' => $location->id]);

        $item = Item::factory()->create([
            'location_id' => $location->id,
            'quantity_on_hand' => 10,
        ]);

        $order = PurchaseOrder::factory()->create([
            'location_id' => $location->id,
            'vendor_id' => $vendor->id,
            'status' => PurchaseOrder::STATUS_ORDERED,
            'ordered_by' => $user->id,
        ]);

        $orderItem = PurchaseOrderItem::factory()->create([
            'purchase_order_id' => $order->id,
            'item_id' => $item->id,
            'item_name' => $item->name,
            'quantity_ordered' => 20,
            'quantity_received' => 0,
        ]);

        $response = $this->actingAs($user)
            ->post(route('locations.purchase-orders.process-receive', [$location, $order]), [
                'items' => [
                    [
                        'id' => $orderItem->id,
                        'quantity_to_receive' => 20,
                    ],
                ],
            ]);

        $response->assertRedirect(route('locations.purchase-orders.show', [$location, $order]));

        // Check order item updated
        $orderItem->refresh();
        $this->assertEquals(20, $orderItem->quantity_received);

        // Check inventory updated
        $item->refresh();
        $this->assertEquals(30, $item->quantity_on_hand);

        // Check order status updated
        $order->refresh();
        $this->assertEquals(PurchaseOrder::STATUS_RECEIVED, $order->status);

        // Check item history created
        $this->assertDatabaseHas('item_history', [
            'item_id' => $item->id,
            'event_type' => 'purchase_order_received',
            'quantity_change' => 20,
            'user_id' => $user->id,
        ]);
    }

    public function test_partial_receive_updates_status_correctly(): void
    {
        $user = User::factory()->create();
        $location = Location::factory()->create();
        $location->addUser($user, 'inventory_manager');
        $vendor = Vendor::factory()->create(['location_id' => $location->id]);

        $order = PurchaseOrder::factory()->create([
            'location_id' => $location->id,
            'vendor_id' => $vendor->id,
            'status' => PurchaseOrder::STATUS_ORDERED,
            'ordered_by' => $user->id,
        ]);

        $orderItem = PurchaseOrderItem::factory()->create([
            'purchase_order_id' => $order->id,
            'item_name' => 'Test Item',
            'quantity_ordered' => 20,
            'quantity_received' => 0,
        ]);

        // Receive partial quantity
        $this->actingAs($user)
            ->post(route('locations.purchase-orders.process-receive', [$location, $order]), [
                'items' => [
                    [
                        'id' => $orderItem->id,
                        'quantity_to_receive' => 10,
                    ],
                ],
            ]);

        $order->refresh();
        $this->assertEquals(PurchaseOrder::STATUS_PARTIALLY_RECEIVED, $order->status);
    }

    public function test_shopping_list_items_deleted_after_order_creation(): void
    {
        $user = User::factory()->create();
        $location = Location::factory()->create();
        $location->addUser($user, 'inventory_manager');
        $vendor = Vendor::factory()->create(['location_id' => $location->id]);

        $shoppingListItem1 = ShoppingListItem::factory()->create([
            'location_id' => $location->id,
            'added_by' => $user->id,
        ]);
        $shoppingListItem2 = ShoppingListItem::factory()->create([
            'location_id' => $location->id,
            'added_by' => $user->id,
        ]);

        $this->actingAs($user)
            ->post(route('locations.purchase-orders.store', $location), [
                'vendor_id' => $vendor->id,
                'order_date' => now()->format('Y-m-d'),
                'items' => [
                    ['item_name' => 'Test', 'quantity_ordered' => 1],
                ],
                'shopping_list_item_ids' => [$shoppingListItem1->id, $shoppingListItem2->id],
            ]);

        $this->assertDatabaseMissing('shopping_list_items', ['id' => $shoppingListItem1->id]);
        $this->assertDatabaseMissing('shopping_list_items', ['id' => $shoppingListItem2->id]);
    }

    public function test_can_cancel_purchase_order(): void
    {
        $user = User::factory()->create();
        $location = Location::factory()->create();
        $location->addUser($user, 'inventory_manager');
        $vendor = Vendor::factory()->create(['location_id' => $location->id]);

        $order = PurchaseOrder::factory()->create([
            'location_id' => $location->id,
            'vendor_id' => $vendor->id,
            'status' => PurchaseOrder::STATUS_ORDERED,
            'ordered_by' => $user->id,
        ]);

        $response = $this->actingAs($user)
            ->post(route('locations.purchase-orders.cancel', [$location, $order]));

        $response->assertRedirect(route('locations.purchase-orders.index', $location));

        $order->refresh();
        $this->assertEquals(PurchaseOrder::STATUS_CANCELLED, $order->status);
    }

    public function test_cannot_receive_cancelled_order(): void
    {
        $user = User::factory()->create();
        $location = Location::factory()->create();
        $location->addUser($user, 'inventory_manager');
        $vendor = Vendor::factory()->create(['location_id' => $location->id]);

        $order = PurchaseOrder::factory()->create([
            'location_id' => $location->id,
            'vendor_id' => $vendor->id,
            'status' => PurchaseOrder::STATUS_CANCELLED,
            'ordered_by' => $user->id,
        ]);

        $response = $this->actingAs($user)
            ->get(route('locations.purchase-orders.receive', [$location, $order]));

        $response->assertForbidden();
    }
}

