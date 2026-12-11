<?php

namespace Tests\Feature;

use App\Models\Item;
use App\Models\Location;
use App\Models\PurchaseOrder;
use App\Models\PurchaseOrderItem;
use App\Models\ShoppingListItem;
use App\Models\User;
use App\Models\Vendor;
use App\Notifications\PurchaseOrderItemsReceivedNotification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

class PurchaseOrderSubscriptionTest extends TestCase
{
    use RefreshDatabase;

    // ========== Auto-Subscription Tests ==========

    public function test_users_auto_subscribed_when_shopping_list_items_added_to_po(): void
    {
        $user1 = User::factory()->create();
        $user2 = User::factory()->create();
        $location = Location::factory()->create();
        $location->addUser($user1, 'member');
        $location->addUser($user2, 'member');

        $inventoryManager = User::factory()->create();
        $location->addUser($inventoryManager, 'inventory_manager');

        $vendor = Vendor::factory()->create(['location_id' => $location->id]);

        // Create shopping list items from different users
        $item1 = ShoppingListItem::factory()->create([
            'location_id' => $location->id,
            'added_by' => $user1->id,
            'item_name' => 'Item 1',
            'quantity' => 5,
        ]);

        $item2 = ShoppingListItem::factory()->create([
            'location_id' => $location->id,
            'added_by' => $user2->id,
            'item_name' => 'Item 2',
            'quantity' => 3,
        ]);

        // Create purchase order from shopping list items
        $response = $this->actingAs($inventoryManager)
            ->post(route('locations.purchase-orders.store', $location), [
                'vendor_id' => $vendor->id,
                'order_date' => now()->format('Y-m-d'),
                'items' => [
                    [
                        'item_name' => 'Item 1',
                        'quantity_ordered' => 5,
                        'unit_cost' => 10.00,
                    ],
                    [
                        'item_name' => 'Item 2',
                        'quantity_ordered' => 3,
                        'unit_cost' => 15.00,
                    ],
                ],
                'shopping_list_item_ids' => [$item1->id, $item2->id],
            ]);

        $response->assertRedirect();

        $purchaseOrder = PurchaseOrder::latest()->first();

        // Verify both users are subscribed
        $this->assertTrue($purchaseOrder->subscribers->contains($user1));
        $this->assertTrue($purchaseOrder->subscribers->contains($user2));
    }

    public function test_no_auto_subscription_when_no_shopping_list_items(): void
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

        $response->assertRedirect();

        $purchaseOrder = PurchaseOrder::latest()->first();

        // Verify no subscriptions
        $this->assertCount(0, $purchaseOrder->subscribers);
    }

    // ========== Manual Subscription Tests ==========

    public function test_member_can_subscribe_to_purchase_order(): void
    {
        $user = User::factory()->create();
        $location = Location::factory()->create();
        $location->addUser($user, 'member');

        $purchaseOrder = PurchaseOrder::factory()->create([
            'location_id' => $location->id,
        ]);

        $response = $this->actingAs($user)
            ->post(route('locations.purchase-orders.subscribe', [$location, $purchaseOrder]));

        $response->assertRedirect(route('locations.purchase-orders.show', [$location, $purchaseOrder]));
        $response->assertSessionHas('success', 'You are now subscribed to this purchase order.');

        $this->assertTrue($purchaseOrder->fresh()->subscribers->contains($user));
    }

    public function test_member_can_unsubscribe_from_purchase_order(): void
    {
        $user = User::factory()->create();
        $location = Location::factory()->create();
        $location->addUser($user, 'member');

        $purchaseOrder = PurchaseOrder::factory()->create([
            'location_id' => $location->id,
        ]);

        // Subscribe first
        $purchaseOrder->subscribers()->attach($user->id);

        $response = $this->actingAs($user)
            ->delete(route('locations.purchase-orders.unsubscribe', [$location, $purchaseOrder]));

        $response->assertRedirect(route('locations.purchase-orders.show', [$location, $purchaseOrder]));
        $response->assertSessionHas('success', 'You have been unsubscribed from this purchase order.');

        $this->assertFalse($purchaseOrder->fresh()->subscribers->contains($user));
    }

    public function test_multiple_users_with_items_in_same_po_are_all_subscribed(): void
    {
        $user1 = User::factory()->create();
        $user2 = User::factory()->create();
        $user3 = User::factory()->create();
        $location = Location::factory()->create();
        $location->addUser($user1, 'member');
        $location->addUser($user2, 'member');
        $location->addUser($user3, 'member');

        $inventoryManager = User::factory()->create();
        $location->addUser($inventoryManager, 'inventory_manager');

        $vendor = Vendor::factory()->create(['location_id' => $location->id]);

        // Create shopping list items from three different users
        $item1 = ShoppingListItem::factory()->create([
            'location_id' => $location->id,
            'added_by' => $user1->id,
        ]);

        $item2 = ShoppingListItem::factory()->create([
            'location_id' => $location->id,
            'added_by' => $user2->id,
        ]);

        $item3 = ShoppingListItem::factory()->create([
            'location_id' => $location->id,
            'added_by' => $user3->id,
        ]);

        // Create purchase order from all shopping list items
        $this->actingAs($inventoryManager)
            ->post(route('locations.purchase-orders.store', $location), [
                'vendor_id' => $vendor->id,
                'order_date' => now()->format('Y-m-d'),
                'items' => [
                    ['item_name' => 'Item 1', 'quantity_ordered' => 5, 'unit_cost' => 10.00],
                    ['item_name' => 'Item 2', 'quantity_ordered' => 3, 'unit_cost' => 15.00],
                    ['item_name' => 'Item 3', 'quantity_ordered' => 2, 'unit_cost' => 20.00],
                ],
                'shopping_list_item_ids' => [$item1->id, $item2->id, $item3->id],
            ]);

        $purchaseOrder = PurchaseOrder::latest()->first();

        // Verify all three users are subscribed
        $this->assertCount(3, $purchaseOrder->subscribers);
        $this->assertTrue($purchaseOrder->subscribers->contains($user1));
        $this->assertTrue($purchaseOrder->subscribers->contains($user2));
        $this->assertTrue($purchaseOrder->subscribers->contains($user3));
    }

    public function test_user_with_multiple_items_in_po_is_subscribed_only_once(): void
    {
        $user = User::factory()->create();
        $location = Location::factory()->create();
        $location->addUser($user, 'member');

        $inventoryManager = User::factory()->create();
        $location->addUser($inventoryManager, 'inventory_manager');

        $vendor = Vendor::factory()->create(['location_id' => $location->id]);

        // Create multiple shopping list items from the same user
        $item1 = ShoppingListItem::factory()->create([
            'location_id' => $location->id,
            'added_by' => $user->id,
        ]);

        $item2 = ShoppingListItem::factory()->create([
            'location_id' => $location->id,
            'added_by' => $user->id,
        ]);

        $item3 = ShoppingListItem::factory()->create([
            'location_id' => $location->id,
            'added_by' => $user->id,
        ]);

        // Create purchase order from all shopping list items
        $this->actingAs($inventoryManager)
            ->post(route('locations.purchase-orders.store', $location), [
                'vendor_id' => $vendor->id,
                'order_date' => now()->format('Y-m-d'),
                'items' => [
                    ['item_name' => 'Item 1', 'quantity_ordered' => 5, 'unit_cost' => 10.00],
                    ['item_name' => 'Item 2', 'quantity_ordered' => 3, 'unit_cost' => 15.00],
                    ['item_name' => 'Item 3', 'quantity_ordered' => 2, 'unit_cost' => 20.00],
                ],
                'shopping_list_item_ids' => [$item1->id, $item2->id, $item3->id],
            ]);

        $purchaseOrder = PurchaseOrder::latest()->first();

        // Verify user is subscribed only once
        $this->assertCount(1, $purchaseOrder->subscribers);
        $this->assertTrue($purchaseOrder->subscribers->contains($user));
    }

    public function test_duplicate_subscription_attempts_handled_gracefully(): void
    {
        $user = User::factory()->create();
        $location = Location::factory()->create();
        $location->addUser($user, 'member');

        $purchaseOrder = PurchaseOrder::factory()->create([
            'location_id' => $location->id,
        ]);

        // Subscribe first time
        $this->actingAs($user)
            ->post(route('locations.purchase-orders.subscribe', [$location, $purchaseOrder]));

        // Subscribe second time (should not error)
        $response = $this->actingAs($user)
            ->post(route('locations.purchase-orders.subscribe', [$location, $purchaseOrder]));

        $response->assertRedirect();
        $response->assertSessionHas('success');

        // Verify user is subscribed only once
        $this->assertCount(1, $purchaseOrder->fresh()->subscribers);
    }

    public function test_non_member_cannot_subscribe_to_purchase_order(): void
    {
        $user = User::factory()->create();
        $location = Location::factory()->create();
        // User is NOT added to location

        $purchaseOrder = PurchaseOrder::factory()->create([
            'location_id' => $location->id,
        ]);

        $response = $this->actingAs($user)
            ->post(route('locations.purchase-orders.subscribe', [$location, $purchaseOrder]));

        $response->assertForbidden();
    }

    public function test_cannot_subscribe_to_purchase_order_from_different_location(): void
    {
        $user = User::factory()->create();
        $location1 = Location::factory()->create();
        $location2 = Location::factory()->create();
        $location1->addUser($user, 'member');

        $purchaseOrder = PurchaseOrder::factory()->create([
            'location_id' => $location2->id,
        ]);

        $response = $this->actingAs($user)
            ->post(route('locations.purchase-orders.subscribe', [$location2, $purchaseOrder]));

        $response->assertForbidden();
    }

    // ========== Notification Tests ==========

    public function test_subscribers_receive_notification_when_items_received(): void
    {
        Notification::fake();

        $user1 = User::factory()->create();
        $user2 = User::factory()->create();
        $location = Location::factory()->create();
        $location->addUser($user1, 'member');
        $location->addUser($user2, 'member');

        $inventoryManager = User::factory()->create();
        $location->addUser($inventoryManager, 'inventory_manager');

        $item = Item::factory()->create(['location_id' => $location->id]);

        $purchaseOrder = PurchaseOrder::factory()->create([
            'location_id' => $location->id,
            'status' => PurchaseOrder::STATUS_ORDERED,
        ]);

        $poItem = PurchaseOrderItem::factory()->create([
            'purchase_order_id' => $purchaseOrder->id,
            'item_id' => $item->id,
            'quantity_ordered' => 10,
            'quantity_received' => 0,
        ]);

        // Subscribe both users
        $purchaseOrder->subscribers()->attach([$user1->id, $user2->id]);

        // Receive items
        $this->actingAs($inventoryManager)
            ->post(route('locations.purchase-orders.process-receive', [$location, $purchaseOrder]), [
                'items' => [
                    [
                        'id' => $poItem->id,
                        'quantity_to_receive' => 10,
                    ],
                ],
            ]);

        // Verify both subscribers received notification
        Notification::assertSentTo($user1, PurchaseOrderItemsReceivedNotification::class);
        Notification::assertSentTo($user2, PurchaseOrderItemsReceivedNotification::class);
    }

    public function test_notification_includes_correct_received_items(): void
    {
        Notification::fake();

        $user = User::factory()->create();
        $location = Location::factory()->create();
        $location->addUser($user, 'member');

        $inventoryManager = User::factory()->create();
        $location->addUser($inventoryManager, 'inventory_manager');

        $item1 = Item::factory()->create(['location_id' => $location->id, 'name' => 'Item 1']);
        $item2 = Item::factory()->create(['location_id' => $location->id, 'name' => 'Item 2']);

        $purchaseOrder = PurchaseOrder::factory()->create([
            'location_id' => $location->id,
            'status' => PurchaseOrder::STATUS_ORDERED,
        ]);

        $poItem1 = PurchaseOrderItem::factory()->create([
            'purchase_order_id' => $purchaseOrder->id,
            'item_id' => $item1->id,
            'item_name' => 'Item 1',
            'quantity_ordered' => 10,
            'quantity_received' => 0,
        ]);

        $poItem2 = PurchaseOrderItem::factory()->create([
            'purchase_order_id' => $purchaseOrder->id,
            'item_id' => $item2->id,
            'item_name' => 'Item 2',
            'quantity_ordered' => 5,
            'quantity_received' => 0,
        ]);

        // Subscribe user
        $purchaseOrder->subscribers()->attach($user->id);

        // Receive items
        $this->actingAs($inventoryManager)
            ->post(route('locations.purchase-orders.process-receive', [$location, $purchaseOrder]), [
                'items' => [
                    ['id' => $poItem1->id, 'quantity_to_receive' => 10],
                    ['id' => $poItem2->id, 'quantity_to_receive' => 5],
                ],
            ]);

        // Verify notification includes correct items
        Notification::assertSentTo($user, PurchaseOrderItemsReceivedNotification::class, function ($notification) {
            $receivedItems = $notification->receivedItems;
            $this->assertCount(2, $receivedItems);
            $this->assertEquals('Item 1', $receivedItems[0]['name']);
            $this->assertEquals(10, $receivedItems[0]['quantity_received']);
            $this->assertEquals('Item 2', $receivedItems[1]['name']);
            $this->assertEquals(5, $receivedItems[1]['quantity_received']);
            return true;
        });
    }

    public function test_notification_indicates_fully_partially_received_status(): void
    {
        Notification::fake();

        $user = User::factory()->create();
        $location = Location::factory()->create();
        $location->addUser($user, 'member');

        $inventoryManager = User::factory()->create();
        $location->addUser($inventoryManager, 'inventory_manager');

        $item = Item::factory()->create(['location_id' => $location->id]);

        $purchaseOrder = PurchaseOrder::factory()->create([
            'location_id' => $location->id,
            'status' => PurchaseOrder::STATUS_ORDERED,
        ]);

        $poItem = PurchaseOrderItem::factory()->create([
            'purchase_order_id' => $purchaseOrder->id,
            'item_id' => $item->id,
            'quantity_ordered' => 10,
            'quantity_received' => 0,
        ]);

        // Subscribe user
        $purchaseOrder->subscribers()->attach($user->id);

        // Partially receive items
        $this->actingAs($inventoryManager)
            ->post(route('locations.purchase-orders.process-receive', [$location, $purchaseOrder]), [
                'items' => [
                    ['id' => $poItem->id, 'quantity_to_receive' => 5],
                ],
            ]);

        // Verify notification indicates partially received
        Notification::assertSentTo($user, PurchaseOrderItemsReceivedNotification::class, function ($notification) {
            $this->assertFalse($notification->isFullyReceived);
            return true;
        });
    }

    public function test_notification_respects_user_preferences(): void
    {
        $user = User::factory()->create();
        $location = Location::factory()->create();
        $location->addUser($user, 'member');

        $inventoryManager = User::factory()->create();
        $location->addUser($inventoryManager, 'inventory_manager');

        // Disable notifications for this user
        $user->notificationPreferences()->create([
            'notification_type' => 'purchase_order_items_received',
            'email_enabled' => false,
            'in_app_enabled' => false,
        ]);

        $item = Item::factory()->create(['location_id' => $location->id]);

        $purchaseOrder = PurchaseOrder::factory()->create([
            'location_id' => $location->id,
            'status' => PurchaseOrder::STATUS_ORDERED,
        ]);

        $poItem = PurchaseOrderItem::factory()->create([
            'purchase_order_id' => $purchaseOrder->id,
            'item_id' => $item->id,
            'quantity_ordered' => 10,
            'quantity_received' => 0,
        ]);

        // Subscribe user
        $purchaseOrder->subscribers()->attach($user->id);

        // Receive items
        $this->actingAs($inventoryManager)
            ->post(route('locations.purchase-orders.process-receive', [$location, $purchaseOrder]), [
                'items' => [
                    ['id' => $poItem->id, 'quantity_to_receive' => 10],
                ],
            ]);

        // Verify notification respects preferences by checking via() method returns empty array
        $notification = new PurchaseOrderItemsReceivedNotification($purchaseOrder, [
            ['name' => 'Test Item', 'quantity_received' => 10],
        ], true);

        $channels = $notification->via($user);
        $this->assertEmpty($channels, 'Notification channels should be empty when preferences are disabled');

        // Also verify that a user WITH preferences enabled would get channels
        $user2 = User::factory()->create();
        $location->addUser($user2, 'member');
        $channels2 = $notification->via($user2);
        $this->assertNotEmpty($channels2, 'Notification channels should not be empty when preferences are enabled');
    }

    public function test_no_notification_sent_if_no_items_received(): void
    {
        Notification::fake();

        $user = User::factory()->create();
        $location = Location::factory()->create();
        $location->addUser($user, 'member');

        $inventoryManager = User::factory()->create();
        $location->addUser($inventoryManager, 'inventory_manager');

        $item = Item::factory()->create(['location_id' => $location->id]);

        $purchaseOrder = PurchaseOrder::factory()->create([
            'location_id' => $location->id,
            'status' => PurchaseOrder::STATUS_ORDERED,
        ]);

        $poItem = PurchaseOrderItem::factory()->create([
            'purchase_order_id' => $purchaseOrder->id,
            'item_id' => $item->id,
            'quantity_ordered' => 10,
            'quantity_received' => 0,
        ]);

        // Subscribe user
        $purchaseOrder->subscribers()->attach($user->id);

        // Receive 0 items
        $this->actingAs($inventoryManager)
            ->post(route('locations.purchase-orders.process-receive', [$location, $purchaseOrder]), [
                'items' => [
                    ['id' => $poItem->id, 'quantity_to_receive' => 0],
                ],
            ]);

        // Verify no notification was sent
        Notification::assertNothingSent();
    }

    public function test_unsubscribed_users_do_not_receive_notifications(): void
    {
        Notification::fake();

        $subscribedUser = User::factory()->create();
        $unsubscribedUser = User::factory()->create();
        $location = Location::factory()->create();
        $location->addUser($subscribedUser, 'member');
        $location->addUser($unsubscribedUser, 'member');

        $inventoryManager = User::factory()->create();
        $location->addUser($inventoryManager, 'inventory_manager');

        $item = Item::factory()->create(['location_id' => $location->id]);

        $purchaseOrder = PurchaseOrder::factory()->create([
            'location_id' => $location->id,
            'status' => PurchaseOrder::STATUS_ORDERED,
        ]);

        $poItem = PurchaseOrderItem::factory()->create([
            'purchase_order_id' => $purchaseOrder->id,
            'item_id' => $item->id,
            'quantity_ordered' => 10,
            'quantity_received' => 0,
        ]);

        // Subscribe only one user
        $purchaseOrder->subscribers()->attach($subscribedUser->id);

        // Receive items
        $this->actingAs($inventoryManager)
            ->post(route('locations.purchase-orders.process-receive', [$location, $purchaseOrder]), [
                'items' => [
                    ['id' => $poItem->id, 'quantity_to_receive' => 10],
                ],
            ]);

        // Verify only subscribed user received notification
        Notification::assertSentTo($subscribedUser, PurchaseOrderItemsReceivedNotification::class);
        Notification::assertNotSentTo($unsubscribedUser, PurchaseOrderItemsReceivedNotification::class);
    }

    // ========== Authorization Tests ==========

    public function test_any_location_member_can_subscribe_unsubscribe(): void
    {
        $member = User::factory()->create();
        $location = Location::factory()->create();
        $location->addUser($member, 'member');

        $purchaseOrder = PurchaseOrder::factory()->create([
            'location_id' => $location->id,
        ]);

        // Member can subscribe
        $response = $this->actingAs($member)
            ->post(route('locations.purchase-orders.subscribe', [$location, $purchaseOrder]));

        $response->assertRedirect();
        $this->assertTrue($purchaseOrder->fresh()->subscribers->contains($member));

        // Member can unsubscribe
        $response = $this->actingAs($member)
            ->delete(route('locations.purchase-orders.unsubscribe', [$location, $purchaseOrder]));

        $response->assertRedirect();
        $this->assertFalse($purchaseOrder->fresh()->subscribers->contains($member));
    }

    public function test_non_members_cannot_subscribe_unsubscribe(): void
    {
        $user = User::factory()->create();
        $location = Location::factory()->create();
        // User is NOT added to location

        $purchaseOrder = PurchaseOrder::factory()->create([
            'location_id' => $location->id,
        ]);

        // Cannot subscribe
        $response = $this->actingAs($user)
            ->post(route('locations.purchase-orders.subscribe', [$location, $purchaseOrder]));

        $response->assertForbidden();

        // Manually add subscription to test unsubscribe
        $purchaseOrder->subscribers()->attach($user->id);

        // Cannot unsubscribe
        $response = $this->actingAs($user)
            ->delete(route('locations.purchase-orders.unsubscribe', [$location, $purchaseOrder]));

        $response->assertForbidden();
    }

    public function test_cannot_subscribe_to_po_from_different_location_auth(): void
    {
        $user = User::factory()->create();
        $location1 = Location::factory()->create();
        $location2 = Location::factory()->create();
        $location1->addUser($user, 'member');

        $purchaseOrder = PurchaseOrder::factory()->create([
            'location_id' => $location2->id,
        ]);

        // Cannot subscribe to PO from different location
        $response = $this->actingAs($user)
            ->post(route('locations.purchase-orders.subscribe', [$location2, $purchaseOrder]));

        $response->assertForbidden();
    }

    public function test_suspended_users_cannot_subscribe(): void
    {
        $user = User::factory()->create();
        $location = Location::factory()->create();
        $location->addUser($user, 'member');

        // Suspend the user in this location
        DB::table('location_user')
            ->where('location_id', $location->id)
            ->where('user_id', $user->id)
            ->update(['suspended_at' => now()]);

        $purchaseOrder = PurchaseOrder::factory()->create([
            'location_id' => $location->id,
        ]);

        $response = $this->actingAs($user)
            ->post(route('locations.purchase-orders.subscribe', [$location, $purchaseOrder]));

        $response->assertRedirect(route('dashboard'));
        $response->assertSessionHas('error');
    }

    // ========== Edge Cases ==========

    public function test_deleting_purchase_order_removes_subscriptions(): void
    {
        $user = User::factory()->create();
        $location = Location::factory()->create();
        $location->addUser($user, 'member');

        $purchaseOrder = PurchaseOrder::factory()->create([
            'location_id' => $location->id,
        ]);

        // Subscribe user
        $purchaseOrder->subscribers()->attach($user->id);

        $purchaseOrderId = $purchaseOrder->id;
        $userId = $user->id;

        $this->assertDatabaseHas('purchase_order_subscriptions', [
            'purchase_order_id' => $purchaseOrderId,
            'user_id' => $userId,
        ]);

        // Delete purchase order (use forceDelete to ensure cascade works in SQLite)
        $purchaseOrder->forceDelete();

        // Verify subscription was deleted (cascade)
        $this->assertDatabaseMissing('purchase_order_subscriptions', [
            'purchase_order_id' => $purchaseOrderId,
            'user_id' => $userId,
        ]);
    }

    public function test_deleting_user_removes_subscriptions(): void
    {
        $user = User::factory()->create();
        $location = Location::factory()->create();
        $location->addUser($user, 'member');

        $purchaseOrder = PurchaseOrder::factory()->create([
            'location_id' => $location->id,
        ]);

        // Subscribe user
        $purchaseOrder->subscribers()->attach($user->id);

        $purchaseOrderId = $purchaseOrder->id;
        $userId = $user->id;

        $this->assertDatabaseHas('purchase_order_subscriptions', [
            'purchase_order_id' => $purchaseOrderId,
            'user_id' => $userId,
        ]);

        // Delete user (use forceDelete to ensure cascade works in SQLite)
        $user->forceDelete();

        // Verify subscription was deleted (cascade)
        $this->assertDatabaseMissing('purchase_order_subscriptions', [
            'purchase_order_id' => $purchaseOrderId,
            'user_id' => $userId,
        ]);
    }

    public function test_show_page_includes_subscription_status(): void
    {
        $user = User::factory()->create();
        $location = Location::factory()->create();
        $location->addUser($user, 'member');

        $purchaseOrder = PurchaseOrder::factory()->create([
            'location_id' => $location->id,
        ]);

        // Not subscribed initially
        $response = $this->actingAs($user)
            ->get(route('locations.purchase-orders.show', [$location, $purchaseOrder]));

        $response->assertOk();
        $response->assertInertia(fn ($page) => $page
            ->where('order.is_subscribed', false)
        );

        // Subscribe user
        $purchaseOrder->subscribers()->attach($user->id);

        // Now subscribed
        $response = $this->actingAs($user)
            ->get(route('locations.purchase-orders.show', [$location, $purchaseOrder]));

        $response->assertOk();
        $response->assertInertia(fn ($page) => $page
            ->where('order.is_subscribed', true)
        );
    }

    public function test_subscription_status_is_user_specific(): void
    {
        $user1 = User::factory()->create();
        $user2 = User::factory()->create();
        $location = Location::factory()->create();
        $location->addUser($user1, 'member');
        $location->addUser($user2, 'member');

        $purchaseOrder = PurchaseOrder::factory()->create([
            'location_id' => $location->id,
        ]);

        // Subscribe only user1
        $purchaseOrder->subscribers()->attach($user1->id);

        // User1 sees subscribed
        $response = $this->actingAs($user1)
            ->get(route('locations.purchase-orders.show', [$location, $purchaseOrder]));

        $response->assertOk();
        $response->assertInertia(fn ($page) => $page
            ->where('order.is_subscribed', true)
        );

        // User2 sees not subscribed
        $response = $this->actingAs($user2)
            ->get(route('locations.purchase-orders.show', [$location, $purchaseOrder]));

        $response->assertOk();
        $response->assertInertia(fn ($page) => $page
            ->where('order.is_subscribed', false)
        );
    }

    public function test_unsubscribe_nonexistent_subscription_handled_gracefully(): void
    {
        $user = User::factory()->create();
        $location = Location::factory()->create();
        $location->addUser($user, 'member');

        $purchaseOrder = PurchaseOrder::factory()->create([
            'location_id' => $location->id,
        ]);

        // User is NOT subscribed, but tries to unsubscribe
        $response = $this->actingAs($user)
            ->delete(route('locations.purchase-orders.unsubscribe', [$location, $purchaseOrder]));

        $response->assertRedirect(route('locations.purchase-orders.show', [$location, $purchaseOrder]));
        $response->assertSessionHas('success', 'You have been unsubscribed from this purchase order.');

        // Verify no subscriptions exist
        $this->assertCount(0, $purchaseOrder->fresh()->subscribers);
    }
}

