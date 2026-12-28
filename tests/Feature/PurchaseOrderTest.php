<?php

namespace Tests\Feature;

use App\Models\Item;
use App\Models\ItemHistory;
use App\Models\Location;
use App\Models\PurchaseOrder;
use App\Models\PurchaseOrderItem;
use App\Models\ShoppingListItem;
use App\Models\User;
use App\Models\Vendor;
use App\Notifications\PurchaseOrderItemsUnreceivedNotification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class PurchaseOrderTest extends TestCase
{
    use RefreshDatabase;

    // ========== Authorization Tests ==========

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

    public function test_inventory_manager_can_create_purchase_order(): void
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
                        'item_name' => 'Test Item',
                        'quantity_ordered' => 10,
                        'unit_cost' => 5.99,
                    ],
                ],
            ]);

        $response->assertRedirect(route('locations.purchase-orders.index', $location));
        $this->assertDatabaseHas('purchase_orders', [
            'location_id' => $location->id,
            'vendor_id' => $vendor->id,
        ]);
    }

    public function test_inventory_manager_can_receive_purchase_order(): void
    {
        $user = User::factory()->create();
        $location = Location::factory()->create();
        $location->addUser($user, 'inventory_manager');

        $purchaseOrder = PurchaseOrder::factory()->create([
            'location_id' => $location->id,
            'status' => PurchaseOrder::STATUS_ORDERED,
        ]);

        $response = $this->actingAs($user)
            ->get(route('locations.purchase-orders.receive', [$location, $purchaseOrder]));

        $response->assertOk();
    }

    public function test_member_can_view_purchase_orders(): void
    {
        $user = User::factory()->create();
        $location = Location::factory()->create();
        $location->addUser($user, 'member');

        $response = $this->actingAs($user)
            ->get(route('locations.purchase-orders.index', $location));

        $response->assertOk();
        $response->assertInertia(fn ($page) => $page
            ->component('Locations/PurchaseOrders/Index')
            ->has('location')
            ->has('orders')
        );
    }

    public function test_member_can_view_purchase_order_details(): void
    {
        $user = User::factory()->create();
        $location = Location::factory()->create();
        $location->addUser($user, 'member');

        $purchaseOrder = PurchaseOrder::factory()->create([
            'location_id' => $location->id,
        ]);

        $response = $this->actingAs($user)
            ->get(route('locations.purchase-orders.show', [$location, $purchaseOrder]));

        $response->assertOk();
    }

    public function test_member_cannot_create_purchase_order(): void
    {
        $user = User::factory()->create();
        $location = Location::factory()->create();
        $location->addUser($user, 'member');
        $vendor = Vendor::factory()->create(['location_id' => $location->id]);

        $response = $this->actingAs($user)
            ->post(route('locations.purchase-orders.store', $location), [
                'vendor_id' => $vendor->id,
                'order_date' => now()->format('Y-m-d'),
                'items' => [
                    ['item_name' => 'Test', 'quantity_ordered' => 1],
                ],
            ]);

        $response->assertForbidden();
    }

    public function test_member_cannot_edit_purchase_order(): void
    {
        $user = User::factory()->create();
        $location = Location::factory()->create();
        $location->addUser($user, 'member');

        $purchaseOrder = PurchaseOrder::factory()->create([
            'location_id' => $location->id,
            'status' => PurchaseOrder::STATUS_DRAFT,
        ]);

        $response = $this->actingAs($user)
            ->get(route('locations.purchase-orders.edit', [$location, $purchaseOrder]));

        $response->assertForbidden();
    }

    public function test_member_cannot_receive_purchase_order(): void
    {
        $user = User::factory()->create();
        $location = Location::factory()->create();
        $location->addUser($user, 'member');

        $purchaseOrder = PurchaseOrder::factory()->create([
            'location_id' => $location->id,
            'status' => PurchaseOrder::STATUS_ORDERED,
        ]);

        $response = $this->actingAs($user)
            ->get(route('locations.purchase-orders.receive', [$location, $purchaseOrder]));

        $response->assertForbidden();
    }

    public function test_member_cannot_cancel_purchase_order(): void
    {
        $user = User::factory()->create();
        $location = Location::factory()->create();
        $location->addUser($user, 'member');

        $purchaseOrder = PurchaseOrder::factory()->create([
            'location_id' => $location->id,
            'status' => PurchaseOrder::STATUS_ORDERED,
        ]);

        $response = $this->actingAs($user)
            ->post(route('locations.purchase-orders.cancel', [$location, $purchaseOrder]));

        $response->assertForbidden();
    }

    public function test_non_member_cannot_view_purchase_orders(): void
    {
        $user = User::factory()->create();
        $location = Location::factory()->create();
        // User is not a member of the location

        $response = $this->actingAs($user)
            ->get(route('locations.purchase-orders.index', $location));

        $response->assertForbidden();
    }

    public function test_global_admin_can_manage_purchase_orders(): void
    {
        $admin = User::factory()->create(['is_admin' => true]);
        $location = Location::factory()->create();
        $vendor = Vendor::factory()->create(['location_id' => $location->id]);

        $response = $this->actingAs($admin)
            ->get(route('locations.purchase-orders.index', $location));

        $response->assertOk();

        $response = $this->actingAs($admin)
            ->post(route('locations.purchase-orders.store', $location), [
                'vendor_id' => $vendor->id,
                'order_date' => now()->format('Y-m-d'),
                'items' => [
                    [
                        'item_name' => 'Test Item',
                        'quantity_ordered' => 10,
                        'unit_cost' => 5.99,
                    ],
                ],
            ]);

        $response->assertRedirect(route('locations.purchase-orders.index', $location));
    }

    public function test_suspended_inventory_manager_cannot_manage_purchase_orders(): void
    {
        $user = User::factory()->create();
        $admin = User::factory()->create();
        $location = Location::factory()->create();
        $location->addUser($user, 'inventory_manager');
        $location->suspendUser($user, $admin);

        $response = $this->actingAs($user)
            ->get(route('locations.purchase-orders.index', $location));

        $response->assertRedirect(route('dashboard'));
        $response->assertSessionHas('error');
    }

    // ========== Basic CRUD Tests ==========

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

    public function test_unit_cost_prepopulated_from_linked_inventory_item(): void
    {
        $user = User::factory()->create();
        $location = Location::factory()->create();
        $location->addUser($user, 'inventory_manager');

        // Create an inventory item with a cost
        $item = Item::factory()->create([
            'location_id' => $location->id,
            'name' => 'Test Item with Cost',
            'cost' => 15.99,
        ]);

        // Create a shopping list item linked to the inventory item
        $shoppingListItem = ShoppingListItem::factory()->create([
            'location_id' => $location->id,
            'item_id' => $item->id,
            'item_name' => $item->name,
            'quantity' => 5,
            'added_by' => $user->id,
        ]);

        // Visit the create purchase order page with the shopping list item
        $response = $this->actingAs($user)
            ->get(route('locations.purchase-orders.create', [
                'location' => $location->id,
                'shopping_list_items' => $shoppingListItem->id,
            ]));

        // Verify the unit_cost is included in the selected items
        $response->assertOk();
        $response->assertInertia(fn ($page) => $page
            ->component('Locations/PurchaseOrders/Create')
            ->has('selectedItems', 1)
            ->where('selectedItems.0.item_id', $item->id)
            ->where('selectedItems.0.item_name', $item->name)
            ->where('selectedItems.0.quantity', 5)
            ->where('selectedItems.0.unit_cost', '15.9900')
        );
    }

    public function test_unit_cost_null_when_shopping_list_item_not_linked_to_inventory(): void
    {
        $user = User::factory()->create();
        $location = Location::factory()->create();
        $location->addUser($user, 'inventory_manager');

        // Create a shopping list item NOT linked to an inventory item (free-text entry)
        $shoppingListItem = ShoppingListItem::factory()->create([
            'location_id' => $location->id,
            'item_id' => null, // Not linked to inventory
            'item_name' => 'Free Text Item',
            'quantity' => 3,
            'added_by' => $user->id,
        ]);

        // Visit the create purchase order page with the shopping list item
        $response = $this->actingAs($user)
            ->get(route('locations.purchase-orders.create', [
                'location' => $location->id,
                'shopping_list_items' => $shoppingListItem->id,
            ]));

        // Verify the unit_cost is null for non-linked items
        $response->assertOk();
        $response->assertInertia(fn ($page) => $page
            ->component('Locations/PurchaseOrders/Create')
            ->has('selectedItems', 1)
            ->where('selectedItems.0.item_id', null)
            ->where('selectedItems.0.item_name', 'Free Text Item')
            ->where('selectedItems.0.quantity', 3)
            ->where('selectedItems.0.unit_cost', null)
        );
    }

    public function test_unit_cost_null_when_inventory_item_has_no_cost(): void
    {
        $user = User::factory()->create();
        $location = Location::factory()->create();
        $location->addUser($user, 'inventory_manager');

        // Create an inventory item WITHOUT a cost
        $item = Item::factory()->create([
            'location_id' => $location->id,
            'name' => 'Item Without Cost',
            'cost' => null,
        ]);

        // Create a shopping list item linked to the inventory item
        $shoppingListItem = ShoppingListItem::factory()->create([
            'location_id' => $location->id,
            'item_id' => $item->id,
            'item_name' => $item->name,
            'quantity' => 2,
            'added_by' => $user->id,
        ]);

        // Visit the create purchase order page with the shopping list item
        $response = $this->actingAs($user)
            ->get(route('locations.purchase-orders.create', [
                'location' => $location->id,
                'shopping_list_items' => $shoppingListItem->id,
            ]));

        // Verify the unit_cost is null when the inventory item has no cost
        $response->assertOk();
        $response->assertInertia(fn ($page) => $page
            ->component('Locations/PurchaseOrders/Create')
            ->has('selectedItems', 1)
            ->where('selectedItems.0.item_id', $item->id)
            ->where('selectedItems.0.item_name', $item->name)
            ->where('selectedItems.0.quantity', 2)
            ->where('selectedItems.0.unit_cost', null)
        );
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

    // ========== Validation Tests ==========

    public function test_vendor_id_is_required(): void
    {
        $user = User::factory()->create();
        $location = Location::factory()->create();
        $location->addUser($user, 'inventory_manager');

        $response = $this->actingAs($user)
            ->post(route('locations.purchase-orders.store', $location), [
                'order_date' => now()->format('Y-m-d'),
                'items' => [
                    ['item_name' => 'Test', 'quantity_ordered' => 1],
                ],
            ]);

        $response->assertSessionHasErrors('vendor_id');
    }

    public function test_vendor_id_must_exist(): void
    {
        $user = User::factory()->create();
        $location = Location::factory()->create();
        $location->addUser($user, 'inventory_manager');

        $response = $this->actingAs($user)
            ->post(route('locations.purchase-orders.store', $location), [
                'vendor_id' => 99999,
                'order_date' => now()->format('Y-m-d'),
                'items' => [
                    ['item_name' => 'Test', 'quantity_ordered' => 1],
                ],
            ]);

        $response->assertSessionHasErrors('vendor_id');
    }

    public function test_order_date_is_required(): void
    {
        $user = User::factory()->create();
        $location = Location::factory()->create();
        $location->addUser($user, 'inventory_manager');
        $vendor = Vendor::factory()->create(['location_id' => $location->id]);

        $response = $this->actingAs($user)
            ->post(route('locations.purchase-orders.store', $location), [
                'vendor_id' => $vendor->id,
                'items' => [
                    ['item_name' => 'Test', 'quantity_ordered' => 1],
                ],
            ]);

        $response->assertSessionHasErrors('order_date');
    }

    public function test_items_array_is_required(): void
    {
        $user = User::factory()->create();
        $location = Location::factory()->create();
        $location->addUser($user, 'inventory_manager');
        $vendor = Vendor::factory()->create(['location_id' => $location->id]);

        $response = $this->actingAs($user)
            ->post(route('locations.purchase-orders.store', $location), [
                'vendor_id' => $vendor->id,
                'order_date' => now()->format('Y-m-d'),
            ]);

        $response->assertSessionHasErrors('items');
    }

    public function test_items_array_must_have_at_least_one_item(): void
    {
        $user = User::factory()->create();
        $location = Location::factory()->create();
        $location->addUser($user, 'inventory_manager');
        $vendor = Vendor::factory()->create(['location_id' => $location->id]);

        $response = $this->actingAs($user)
            ->post(route('locations.purchase-orders.store', $location), [
                'vendor_id' => $vendor->id,
                'order_date' => now()->format('Y-m-d'),
                'items' => [],
            ]);

        $response->assertSessionHasErrors('items');
    }

    public function test_item_name_is_required_for_each_item(): void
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
                    ['quantity_ordered' => 1],
                ],
            ]);

        $response->assertSessionHasErrors('items.0.item_name');
    }

    public function test_quantity_ordered_is_required_for_each_item(): void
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
                    ['item_name' => 'Test'],
                ],
            ]);

        $response->assertSessionHasErrors('items.0.quantity_ordered');
    }

    public function test_quantity_ordered_must_be_positive(): void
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
                    ['item_name' => 'Test', 'quantity_ordered' => 0],
                ],
            ]);

        $response->assertSessionHasErrors('items.0.quantity_ordered');
    }

    public function test_unit_cost_must_be_non_negative(): void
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
                    ['item_name' => 'Test', 'quantity_ordered' => 1, 'unit_cost' => -5],
                ],
            ]);

        $response->assertSessionHasErrors('items.0.unit_cost');
    }

    public function test_expected_delivery_date_must_be_after_or_equal_order_date(): void
    {
        $user = User::factory()->create();
        $location = Location::factory()->create();
        $location->addUser($user, 'inventory_manager');
        $vendor = Vendor::factory()->create(['location_id' => $location->id]);

        $orderDate = now()->format('Y-m-d');
        $earlierDate = now()->subDays(1)->format('Y-m-d');

        $response = $this->actingAs($user)
            ->post(route('locations.purchase-orders.store', $location), [
                'vendor_id' => $vendor->id,
                'order_date' => $orderDate,
                'expected_delivery_date' => $earlierDate,
                'items' => [
                    ['item_name' => 'Test', 'quantity_ordered' => 1],
                ],
            ]);

        $response->assertSessionHasErrors('expected_delivery_date');
    }

    // ========== File Upload Tests ==========

    public function test_can_upload_confirmation_file(): void
    {
        Storage::fake('local');

        $user = User::factory()->create();
        $location = Location::factory()->create();
        $location->addUser($user, 'inventory_manager');
        $vendor = Vendor::factory()->create(['location_id' => $location->id]);

        $file = UploadedFile::fake()->create('confirmation.pdf', 100);

        $response = $this->actingAs($user)
            ->post(route('locations.purchase-orders.store', $location), [
                'vendor_id' => $vendor->id,
                'order_date' => now()->format('Y-m-d'),
                'confirmation_file' => $file,
                'items' => [
                    ['item_name' => 'Test', 'quantity_ordered' => 1],
                ],
            ]);

        $response->assertRedirect();

        $order = PurchaseOrder::where('location_id', $location->id)->first();
        $this->assertNotNull($order->confirmation_file_path);
        Storage::assertExists($order->confirmation_file_path);
    }

    public function test_confirmation_file_must_be_valid_type(): void
    {
        Storage::fake('local');

        $user = User::factory()->create();
        $location = Location::factory()->create();
        $location->addUser($user, 'inventory_manager');
        $vendor = Vendor::factory()->create(['location_id' => $location->id]);

        $file = UploadedFile::fake()->create('document.txt', 100);

        $response = $this->actingAs($user)
            ->post(route('locations.purchase-orders.store', $location), [
                'vendor_id' => $vendor->id,
                'order_date' => now()->format('Y-m-d'),
                'confirmation_file' => $file,
                'items' => [
                    ['item_name' => 'Test', 'quantity_ordered' => 1],
                ],
            ]);

        $response->assertSessionHasErrors('confirmation_file');
    }

    public function test_confirmation_file_cannot_exceed_max_size(): void
    {
        Storage::fake('local');

        $user = User::factory()->create();
        $location = Location::factory()->create();
        $location->addUser($user, 'inventory_manager');
        $vendor = Vendor::factory()->create(['location_id' => $location->id]);

        // Create file larger than 10MB
        $file = UploadedFile::fake()->create('confirmation.pdf', 11000);

        $response = $this->actingAs($user)
            ->post(route('locations.purchase-orders.store', $location), [
                'vendor_id' => $vendor->id,
                'order_date' => now()->format('Y-m-d'),
                'confirmation_file' => $file,
                'items' => [
                    ['item_name' => 'Test', 'quantity_ordered' => 1],
                ],
            ]);

        $response->assertSessionHasErrors('confirmation_file');
    }

    // ========== Edit Functionality Tests ==========

    public function test_can_edit_draft_purchase_order(): void
    {
        $user = User::factory()->create();
        $location = Location::factory()->create();
        $location->addUser($user, 'inventory_manager');
        $vendor = Vendor::factory()->create(['location_id' => $location->id]);

        $order = PurchaseOrder::factory()->create([
            'location_id' => $location->id,
            'vendor_id' => $vendor->id,
            'status' => PurchaseOrder::STATUS_DRAFT,
            'ordered_by' => $user->id,
        ]);

        $response = $this->actingAs($user)
            ->get(route('locations.purchase-orders.edit', [$location, $order]));

        $response->assertOk();
    }

    public function test_can_edit_ordered_purchase_order(): void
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
            ->get(route('locations.purchase-orders.edit', [$location, $order]));

        $response->assertOk();
    }

    public function test_cannot_edit_received_purchase_order(): void
    {
        $user = User::factory()->create();
        $location = Location::factory()->create();
        $location->addUser($user, 'inventory_manager');
        $vendor = Vendor::factory()->create(['location_id' => $location->id]);

        $order = PurchaseOrder::factory()->create([
            'location_id' => $location->id,
            'vendor_id' => $vendor->id,
            'status' => PurchaseOrder::STATUS_RECEIVED,
            'ordered_by' => $user->id,
        ]);

        $response = $this->actingAs($user)
            ->get(route('locations.purchase-orders.edit', [$location, $order]));

        $response->assertForbidden();
    }

    public function test_cannot_edit_cancelled_purchase_order(): void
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
            ->get(route('locations.purchase-orders.edit', [$location, $order]));

        $response->assertForbidden();
    }

    public function test_cannot_edit_partially_received_purchase_order(): void
    {
        $user = User::factory()->create();
        $location = Location::factory()->create();
        $location->addUser($user, 'inventory_manager');
        $vendor = Vendor::factory()->create(['location_id' => $location->id]);

        $order = PurchaseOrder::factory()->create([
            'location_id' => $location->id,
            'vendor_id' => $vendor->id,
            'status' => PurchaseOrder::STATUS_PARTIALLY_RECEIVED,
            'ordered_by' => $user->id,
        ]);

        $response = $this->actingAs($user)
            ->get(route('locations.purchase-orders.edit', [$location, $order]));

        $response->assertForbidden();
    }

    // ========== Status Transition Tests ==========

    public function test_can_update_status_from_draft_to_ordered(): void
    {
        $user = User::factory()->create();
        $location = Location::factory()->create();
        $location->addUser($user, 'inventory_manager');
        $vendor = Vendor::factory()->create(['location_id' => $location->id]);

        $order = PurchaseOrder::factory()->create([
            'location_id' => $location->id,
            'vendor_id' => $vendor->id,
            'status' => PurchaseOrder::STATUS_DRAFT,
            'ordered_by' => $user->id,
        ]);

        $response = $this->actingAs($user)
            ->patch(route('locations.purchase-orders.update-status', [$location, $order]), [
                'status' => PurchaseOrder::STATUS_ORDERED,
            ]);

        $response->assertRedirect();
        $order->refresh();
        $this->assertEquals(PurchaseOrder::STATUS_ORDERED, $order->status);
    }

    public function test_cannot_manually_set_status_to_partially_received(): void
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
            ->patch(route('locations.purchase-orders.update-status', [$location, $order]), [
                'status' => PurchaseOrder::STATUS_PARTIALLY_RECEIVED,
            ]);

        $response->assertSessionHasErrors('status');
    }

    public function test_cannot_manually_set_status_to_received(): void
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
            ->patch(route('locations.purchase-orders.update-status', [$location, $order]), [
                'status' => PurchaseOrder::STATUS_RECEIVED,
            ]);

        $response->assertSessionHasErrors('status');
    }

    public function test_cannot_change_status_of_fully_received_order(): void
    {
        $user = User::factory()->create();
        $location = Location::factory()->create();
        $location->addUser($user, 'inventory_manager');
        $vendor = Vendor::factory()->create(['location_id' => $location->id]);

        $order = PurchaseOrder::factory()->create([
            'location_id' => $location->id,
            'vendor_id' => $vendor->id,
            'status' => PurchaseOrder::STATUS_RECEIVED,
            'ordered_by' => $user->id,
        ]);

        $response = $this->actingAs($user)
            ->patch(route('locations.purchase-orders.update-status', [$location, $order]), [
                'status' => PurchaseOrder::STATUS_DRAFT,
            ]);

        $response->assertSessionHasErrors('status');
    }

    public function test_cannot_change_status_of_cancelled_order(): void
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
            ->patch(route('locations.purchase-orders.update-status', [$location, $order]), [
                'status' => PurchaseOrder::STATUS_DRAFT,
            ]);

        $response->assertSessionHasErrors('status');
    }

    // ========== Receiving Edge Cases ==========

    public function test_cannot_receive_more_than_ordered(): void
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
            'quantity_ordered' => 10,
            'quantity_received' => 0,
        ]);

        // Disable exception handling so the exception bubbles up to the test
        $this->withoutExceptionHandling();
        $this->expectException(\Illuminate\Validation\ValidationException::class);

        $this->actingAs($user)
            ->post(route('locations.purchase-orders.process-receive', [$location, $order]), [
                'items' => [
                    [
                        'id' => $orderItem->id,
                        'quantity_to_receive' => 15, // More than ordered
                    ],
                ],
            ]);
    }

    public function test_receiving_zero_quantity_is_skipped(): void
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
            'quantity_ordered' => 10,
            'quantity_received' => 0,
        ]);

        $response = $this->actingAs($user)
            ->post(route('locations.purchase-orders.process-receive', [$location, $order]), [
                'items' => [
                    [
                        'id' => $orderItem->id,
                        'quantity_to_receive' => 0,
                    ],
                ],
            ]);

        $response->assertRedirect();
        $orderItem->refresh();
        $this->assertEquals(0, $orderItem->quantity_received);
    }

    public function test_receiving_updates_inventory_for_linked_items(): void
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

        $this->actingAs($user)
            ->post(route('locations.purchase-orders.process-receive', [$location, $order]), [
                'items' => [
                    [
                        'id' => $orderItem->id,
                        'quantity_to_receive' => 20,
                    ],
                ],
            ]);

        $item->refresh();
        $this->assertEquals(30, $item->quantity_on_hand);
    }

    public function test_receiving_does_not_update_inventory_for_free_text_items(): void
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
            'item_id' => null, // Free-text item
            'item_name' => 'Free Text Item',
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

        $response->assertRedirect();
        $orderItem->refresh();
        $this->assertEquals(20, $orderItem->quantity_received);

        // No item history should be created for free-text items
        $this->assertEquals(0, ItemHistory::count());
    }

    public function test_receiving_creates_item_history(): void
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
            'vendor_order_number' => 'VENDOR-123',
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

        $this->actingAs($user)
            ->post(route('locations.purchase-orders.process-receive', [$location, $order]), [
                'items' => [
                    [
                        'id' => $orderItem->id,
                        'quantity_to_receive' => 20,
                    ],
                ],
            ]);

        // Check item history was created
        $this->assertDatabaseHas('item_history', [
            'item_id' => $item->id,
            'event_type' => 'purchase_order_received',
            'quantity_change' => 20,
            'user_id' => $user->id,
        ]);

        // Verify the metadata contains purchase order information
        $history = \App\Models\ItemHistory::where('item_id', $item->id)
            ->where('event_type', 'purchase_order_received')
            ->first();
        $this->assertNotNull($history);
        $this->assertEquals($order->id, $history->metadata['purchase_order_id']);
        $this->assertEquals($order->order_number, $history->metadata['purchase_order_number']);
    }

    // ========== Order Number Tests ==========

    public function test_order_number_is_unique(): void
    {
        $user = User::factory()->create();
        $location = Location::factory()->create();
        $location->addUser($user, 'inventory_manager');
        $vendor = Vendor::factory()->create(['location_id' => $location->id]);

        // Create first order
        $this->actingAs($user)
            ->post(route('locations.purchase-orders.store', $location), [
                'vendor_id' => $vendor->id,
                'order_date' => now()->format('Y-m-d'),
                'items' => [
                    ['item_name' => 'Test 1', 'quantity_ordered' => 1],
                ],
            ]);

        // Create second order
        $this->actingAs($user)
            ->post(route('locations.purchase-orders.store', $location), [
                'vendor_id' => $vendor->id,
                'order_date' => now()->format('Y-m-d'),
                'items' => [
                    ['item_name' => 'Test 2', 'quantity_ordered' => 1],
                ],
            ]);

        $orders = PurchaseOrder::where('location_id', $location->id)->get();
        $this->assertCount(2, $orders);
        $this->assertNotEquals($orders[0]->order_number, $orders[1]->order_number);
    }

    public function test_order_number_format_is_correct(): void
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
        $expectedPrefix = 'PO-' . $location->id . '-' . now()->format('Ymd');
        $this->assertStringStartsWith($expectedPrefix, $order->order_number);
    }

    // ========== Cancellation Tests ==========

    public function test_cannot_cancel_fully_received_order(): void
    {
        $user = User::factory()->create();
        $location = Location::factory()->create();
        $location->addUser($user, 'inventory_manager');
        $vendor = Vendor::factory()->create(['location_id' => $location->id]);

        $order = PurchaseOrder::factory()->create([
            'location_id' => $location->id,
            'vendor_id' => $vendor->id,
            'status' => PurchaseOrder::STATUS_RECEIVED,
            'ordered_by' => $user->id,
        ]);

        $response = $this->actingAs($user)
            ->post(route('locations.purchase-orders.cancel', [$location, $order]));

        $response->assertForbidden();
    }

    public function test_can_cancel_partially_received_order(): void
    {
        $user = User::factory()->create();
        $location = Location::factory()->create();
        $location->addUser($user, 'inventory_manager');
        $vendor = Vendor::factory()->create(['location_id' => $location->id]);

        $order = PurchaseOrder::factory()->create([
            'location_id' => $location->id,
            'vendor_id' => $vendor->id,
            'status' => PurchaseOrder::STATUS_PARTIALLY_RECEIVED,
            'ordered_by' => $user->id,
        ]);

        $response = $this->actingAs($user)
            ->post(route('locations.purchase-orders.cancel', [$location, $order]));

        $response->assertRedirect();
        $order->refresh();
        $this->assertEquals(PurchaseOrder::STATUS_CANCELLED, $order->status);
    }

    // ========== Un-receive Tests ==========

    public function test_inventory_manager_can_unreceive_purchase_order_items(): void
    {
        $user = User::factory()->create();
        $location = Location::factory()->create();
        $location->addUser($user, 'inventory_manager');

        $item = $location->items()->create([
            'name' => 'Test Item',
            'quantity_on_hand' => 20,
        ]);

        $order = PurchaseOrder::factory()->create([
            'location_id' => $location->id,
            'status' => PurchaseOrder::STATUS_PARTIALLY_RECEIVED,
        ]);

        $orderItem = PurchaseOrderItem::factory()->create([
            'purchase_order_id' => $order->id,
            'item_id' => $item->id,
            'item_name' => $item->name,
            'quantity_ordered' => 20,
            'quantity_received' => 10,
        ]);

        $response = $this->actingAs($user)
            ->post(route('locations.purchase-orders.process-unreceive', [$location, $order]), [
                'items' => [
                    [
                        'id' => $orderItem->id,
                        'quantity_to_unreceive' => 5,
                    ],
                ],
            ]);

        $response->assertRedirect(route('locations.purchase-orders.show', [$location, $order]));

        // Check order item was updated
        $this->assertDatabaseHas('purchase_order_items', [
            'id' => $orderItem->id,
            'quantity_received' => 5,
        ]);

        // Check inventory was updated
        $this->assertDatabaseHas('items', [
            'id' => $item->id,
            'quantity_on_hand' => 15,
        ]);
    }

    public function test_unreceive_creates_item_history(): void
    {
        $user = User::factory()->create();
        $location = Location::factory()->create();
        $location->addUser($user, 'inventory_manager');

        $item = $location->items()->create([
            'name' => 'Test Item',
            'quantity_on_hand' => 20,
        ]);

        $order = PurchaseOrder::factory()->create([
            'location_id' => $location->id,
            'status' => PurchaseOrder::STATUS_RECEIVED,
        ]);

        $orderItem = PurchaseOrderItem::factory()->create([
            'purchase_order_id' => $order->id,
            'item_id' => $item->id,
            'item_name' => $item->name,
            'quantity_ordered' => 20,
            'quantity_received' => 20,
        ]);

        $this->actingAs($user)
            ->post(route('locations.purchase-orders.process-unreceive', [$location, $order]), [
                'items' => [
                    [
                        'id' => $orderItem->id,
                        'quantity_to_unreceive' => 10,
                    ],
                ],
            ]);

        // Check item history was created
        $this->assertDatabaseHas('item_history', [
            'item_id' => $item->id,
            'event_type' => 'purchase_order_unreceived',
            'quantity_change' => -10,
            'user_id' => $user->id,
        ]);
    }

    public function test_unreceive_updates_purchase_order_status(): void
    {
        $user = User::factory()->create();
        $location = Location::factory()->create();
        $location->addUser($user, 'inventory_manager');

        $item = $location->items()->create([
            'name' => 'Test Item',
            'quantity_on_hand' => 20,
        ]);

        $order = PurchaseOrder::factory()->create([
            'location_id' => $location->id,
            'status' => PurchaseOrder::STATUS_RECEIVED,
        ]);

        $orderItem = PurchaseOrderItem::factory()->create([
            'purchase_order_id' => $order->id,
            'item_id' => $item->id,
            'item_name' => $item->name,
            'quantity_ordered' => 20,
            'quantity_received' => 20,
        ]);

        $this->actingAs($user)
            ->post(route('locations.purchase-orders.process-unreceive', [$location, $order]), [
                'items' => [
                    [
                        'id' => $orderItem->id,
                        'quantity_to_unreceive' => 10,
                    ],
                ],
            ]);

        // Status should change from received to partially_received
        $this->assertDatabaseHas('purchase_orders', [
            'id' => $order->id,
            'status' => PurchaseOrder::STATUS_PARTIALLY_RECEIVED,
        ]);
    }

    public function test_cannot_unreceive_more_than_received(): void
    {
        $user = User::factory()->create();
        $location = Location::factory()->create();
        $location->addUser($user, 'inventory_manager');

        $item = $location->items()->create([
            'name' => 'Test Item',
            'quantity_on_hand' => 20,
        ]);

        $order = PurchaseOrder::factory()->create([
            'location_id' => $location->id,
            'status' => PurchaseOrder::STATUS_PARTIALLY_RECEIVED,
        ]);

        $orderItem = PurchaseOrderItem::factory()->create([
            'purchase_order_id' => $order->id,
            'item_id' => $item->id,
            'item_name' => $item->name,
            'quantity_ordered' => 20,
            'quantity_received' => 10,
        ]);

        // Disable exception handling so the exception bubbles up to the test
        $this->withoutExceptionHandling();
        $this->expectException(\Illuminate\Validation\ValidationException::class);

        $this->actingAs($user)
            ->post(route('locations.purchase-orders.process-unreceive', [$location, $order]), [
                'items' => [
                    [
                        'id' => $orderItem->id,
                        'quantity_to_unreceive' => 15, // More than received
                    ],
                ],
            ]);
    }

    public function test_cannot_unreceive_if_insufficient_inventory(): void
    {
        $user = User::factory()->create();
        $location = Location::factory()->create();
        $location->addUser($user, 'inventory_manager');

        $item = $location->items()->create([
            'name' => 'Test Item',
            'quantity_on_hand' => 5, // Only 5 in stock
        ]);

        $order = PurchaseOrder::factory()->create([
            'location_id' => $location->id,
            'status' => PurchaseOrder::STATUS_RECEIVED,
        ]);

        $orderItem = PurchaseOrderItem::factory()->create([
            'purchase_order_id' => $order->id,
            'item_id' => $item->id,
            'item_name' => $item->name,
            'quantity_ordered' => 20,
            'quantity_received' => 20,
        ]);

        // Disable exception handling so the exception bubbles up to the test
        $this->withoutExceptionHandling();
        $this->expectException(\Exception::class);
        $this->expectExceptionMessage('Only 5 units available in inventory');

        $this->actingAs($user)
            ->post(route('locations.purchase-orders.process-unreceive', [$location, $order]), [
                'items' => [
                    [
                        'id' => $orderItem->id,
                        'quantity_to_unreceive' => 10, // More than available
                    ],
                ],
            ]);
    }

    public function test_member_cannot_unreceive_items(): void
    {
        $user = User::factory()->create();
        $location = Location::factory()->create();
        $location->addUser($user, 'member');

        $order = PurchaseOrder::factory()->create([
            'location_id' => $location->id,
            'status' => PurchaseOrder::STATUS_RECEIVED,
        ]);

        $response = $this->actingAs($user)
            ->get(route('locations.purchase-orders.unreceive', [$location, $order]));

        $response->assertForbidden();
    }

    public function test_cannot_unreceive_cancelled_order(): void
    {
        $user = User::factory()->create();
        $location = Location::factory()->create();
        $location->addUser($user, 'inventory_manager');

        $order = PurchaseOrder::factory()->create([
            'location_id' => $location->id,
            'status' => PurchaseOrder::STATUS_CANCELLED,
        ]);

        $response = $this->actingAs($user)
            ->get(route('locations.purchase-orders.unreceive', [$location, $order]));

        $response->assertForbidden();
    }

    public function test_unreceive_sends_notifications_to_subscribers(): void
    {
        Notification::fake();

        $user = User::factory()->create();
        $subscriber = User::factory()->create();
        $location = Location::factory()->create();
        $location->addUser($user, 'inventory_manager');
        $location->addUser($subscriber, 'member');

        $item = $location->items()->create([
            'name' => 'Test Item',
            'quantity_on_hand' => 20,
        ]);

        $order = PurchaseOrder::factory()->create([
            'location_id' => $location->id,
            'status' => PurchaseOrder::STATUS_RECEIVED,
        ]);

        $orderItem = PurchaseOrderItem::factory()->create([
            'purchase_order_id' => $order->id,
            'item_id' => $item->id,
            'item_name' => $item->name,
            'quantity_ordered' => 20,
            'quantity_received' => 20,
        ]);

        // Subscribe user
        $order->subscribers()->attach($subscriber->id);

        $this->actingAs($user)
            ->post(route('locations.purchase-orders.process-unreceive', [$location, $order]), [
                'items' => [
                    [
                        'id' => $orderItem->id,
                        'quantity_to_unreceive' => 10,
                    ],
                ],
            ]);

        // Verify notification was sent
        Notification::assertSentTo($subscriber, PurchaseOrderItemsUnreceivedNotification::class);
    }

    public function test_unreceiving_all_items_reverts_status_to_ordered_from_received(): void
    {
        $user = User::factory()->create();
        $location = Location::factory()->create();
        $location->addUser($user, 'inventory_manager');

        $item = $location->items()->create([
            'name' => 'Test Item',
            'quantity_on_hand' => 20,
        ]);

        $order = PurchaseOrder::factory()->create([
            'location_id' => $location->id,
            'status' => PurchaseOrder::STATUS_RECEIVED,
        ]);

        $orderItem = PurchaseOrderItem::factory()->create([
            'purchase_order_id' => $order->id,
            'item_id' => $item->id,
            'item_name' => $item->name,
            'quantity_ordered' => 20,
            'quantity_received' => 20,
        ]);

        // Un-receive all items
        $this->actingAs($user)
            ->post(route('locations.purchase-orders.process-unreceive', [$location, $order]), [
                'items' => [
                    [
                        'id' => $orderItem->id,
                        'quantity_to_unreceive' => 20,
                    ],
                ],
            ]);

        // Status should revert to ordered when all items are un-received
        $this->assertDatabaseHas('purchase_orders', [
            'id' => $order->id,
            'status' => PurchaseOrder::STATUS_ORDERED,
        ]);

        // Verify quantity_received is 0
        $this->assertDatabaseHas('purchase_order_items', [
            'id' => $orderItem->id,
            'quantity_received' => 0,
        ]);
    }

    public function test_unreceiving_all_items_reverts_status_to_ordered_from_partially_received(): void
    {
        $user = User::factory()->create();
        $location = Location::factory()->create();
        $location->addUser($user, 'inventory_manager');

        $item1 = $location->items()->create([
            'name' => 'Test Item 1',
            'quantity_on_hand' => 10,
        ]);

        $item2 = $location->items()->create([
            'name' => 'Test Item 2',
            'quantity_on_hand' => 5,
        ]);

        $order = PurchaseOrder::factory()->create([
            'location_id' => $location->id,
            'status' => PurchaseOrder::STATUS_PARTIALLY_RECEIVED,
        ]);

        $orderItem1 = PurchaseOrderItem::factory()->create([
            'purchase_order_id' => $order->id,
            'item_id' => $item1->id,
            'item_name' => $item1->name,
            'quantity_ordered' => 20,
            'quantity_received' => 10,
        ]);

        $orderItem2 = PurchaseOrderItem::factory()->create([
            'purchase_order_id' => $order->id,
            'item_id' => $item2->id,
            'item_name' => $item2->name,
            'quantity_ordered' => 10,
            'quantity_received' => 5,
        ]);

        // Un-receive all items from both order items
        $this->actingAs($user)
            ->post(route('locations.purchase-orders.process-unreceive', [$location, $order]), [
                'items' => [
                    [
                        'id' => $orderItem1->id,
                        'quantity_to_unreceive' => 10,
                    ],
                    [
                        'id' => $orderItem2->id,
                        'quantity_to_unreceive' => 5,
                    ],
                ],
            ]);

        // Status should revert to ordered when all items are un-received
        $this->assertDatabaseHas('purchase_orders', [
            'id' => $order->id,
            'status' => PurchaseOrder::STATUS_ORDERED,
        ]);

        // Verify both items have quantity_received = 0
        $this->assertDatabaseHas('purchase_order_items', [
            'id' => $orderItem1->id,
            'quantity_received' => 0,
        ]);

        $this->assertDatabaseHas('purchase_order_items', [
            'id' => $orderItem2->id,
            'quantity_received' => 0,
        ]);
    }

    // ========== Download Confirmation Tests ==========

    public function test_download_confirmation_returns_pdf(): void
    {
        Storage::fake('local');

        $user = User::factory()->create();
        $location = Location::factory()->create();
        $location->addUser($user, 'inventory_manager');

        $filePath = 'purchase-orders/confirmation.pdf';
        Storage::put($filePath, 'fake-pdf-content');

        $purchaseOrder = PurchaseOrder::factory()->create([
            'location_id' => $location->id,
            'confirmation_file_path' => $filePath,
        ]);

        $response = $this->actingAs($user)
            ->get(route('locations.purchase-orders.download-confirmation', [$location, $purchaseOrder]));

        $response->assertOk();
        $response->assertHeader('Content-Disposition', 'inline; filename="confirmation.pdf"');
        $this->assertEquals('fake-pdf-content', $response->getContent());
    }

    public function test_download_confirmation_requires_authorization(): void
    {
        Storage::fake('local');

        $user = User::factory()->create();
        $location = Location::factory()->create();
        // User is NOT added to location

        $filePath = 'purchase-orders/confirmation.pdf';
        Storage::put($filePath, 'fake-pdf-content');

        $purchaseOrder = PurchaseOrder::factory()->create([
            'location_id' => $location->id,
            'confirmation_file_path' => $filePath,
        ]);

        $response = $this->actingAs($user)
            ->get(route('locations.purchase-orders.download-confirmation', [$location, $purchaseOrder]));

        $response->assertForbidden();
    }

    public function test_download_confirmation_returns_404_when_no_file(): void
    {
        $user = User::factory()->create();
        $location = Location::factory()->create();
        $location->addUser($user, 'member');

        $purchaseOrder = PurchaseOrder::factory()->create([
            'location_id' => $location->id,
            'confirmation_file_path' => null,
        ]);

        $response = $this->actingAs($user)
            ->get(route('locations.purchase-orders.download-confirmation', [$location, $purchaseOrder]));

        $response->assertNotFound();
    }
}





