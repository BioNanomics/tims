# Purchase Order Un-Receive Functionality - Implementation Plan

**Version:** 1.0  
**Date:** 2026-02-20  
**Status:** Ready for Implementation

---

## Table of Contents

1. [Overview](#overview)
2. [Core Un-Receive Functionality](#core-un-receive-functionality)
3. [Quick Toggle Feature on Receive Page](#quick-toggle-feature-on-receive-page)
4. [Testing Requirements](#testing-requirements)
5. [Documentation Updates](#documentation-updates)
6. [Implementation Checklist](#implementation-checklist)

---

## Overview

This document outlines the implementation plan for adding un-receive functionality to the Purchase Order system. This feature allows users to reverse item receipts, decreasing inventory quantities and updating PO status accordingly.

### Goals

- Allow authorized users to un-receive items from purchase orders
- Maintain proper audit trail through item history
- Send notifications to subscribed users
- Provide quick toggle buttons on the receive page for better UX
- Follow existing codebase patterns and conventions

### User Stories

1. As an inventory manager, I want to un-receive items from a PO so that I can correct receiving mistakes
2. As an inventory manager, I want to quickly receive all remaining items with one click
3. As an inventory manager, I want to clear all receive quantities to start fresh

---

## Core Un-Receive Functionality

### 1. Backend Implementation

#### 1.1 Controller Method

**File:** `app/Http/Controllers/PurchaseOrderController.php`

Add two new methods after the `processReceive()` method:

```php
/**
 * Show the form for un-receiving a purchase order.
 */
public function unreceive(Location $location, PurchaseOrder $purchaseOrder): Response
{
    Gate::authorize('managePurchaseOrders', $location);

    abort_if($purchaseOrder->location_id !== $location->id, 404);
    abort_if($purchaseOrder->status === PurchaseOrder::STATUS_CANCELLED, 403, 'Cannot un-receive cancelled order.');
    abort_if($purchaseOrder->status === PurchaseOrder::STATUS_DRAFT, 403, 'Cannot un-receive draft order.');
    abort_if($purchaseOrder->status === PurchaseOrder::STATUS_ORDERED, 403, 'No items have been received yet.');

    $purchaseOrder->load(['vendor', 'items.item']);

    // Filter to only show items that have been received
    $receivedItems = $purchaseOrder->items->filter(fn($item) => $item->quantity_received > 0);

    abort_if($receivedItems->isEmpty(), 403, 'No items have been received yet.');

    return Inertia::render('Locations/PurchaseOrders/Unreceive', [
        'location' => $location,
        'order' => [
            'id' => $purchaseOrder->id,
            'order_number' => $purchaseOrder->order_number,
            'vendor' => [
                'id' => $purchaseOrder->vendor->id,
                'name' => $purchaseOrder->vendor->name,
            ],
            'order_date' => $purchaseOrder->order_date->format('Y-m-d'),
            'tracking_number' => $purchaseOrder->tracking_number,
            'status' => $purchaseOrder->status,
            'items' => $receivedItems->map(fn($item) => [
                'id' => $item->id,
                'item_id' => $item->item_id,
                'item_name' => $item->item_name,
                'quantity_ordered' => $item->quantity_ordered,
                'quantity_received' => $item->quantity_received,
                'unit_cost' => $item->unit_cost,
                'quantity_to_unreceive' => 0, // Default to 0
            ])->values(),
        ],
    ]);
}

/**
 * Process un-receiving items for a purchase order.
 */
public function processUnreceive(Request $request, Location $location, PurchaseOrder $purchaseOrder): RedirectResponse
{
    Gate::authorize('managePurchaseOrders', $location);

    abort_if($purchaseOrder->location_id !== $location->id, 404);
    abort_if($purchaseOrder->status === PurchaseOrder::STATUS_CANCELLED, 403, 'Cannot un-receive cancelled order.');

    $validated = $request->validate([
        'items' => 'required|array',
        'items.*.id' => 'required|exists:purchase_order_items,id',
        'items.*.quantity_to_unreceive' => 'required|integer|min:0',
    ]);

    DB::transaction(function () use ($validated, $purchaseOrder, $location) {
        $unreceivedSummary = [];
        $unreceivedItems = [];

        foreach ($validated['items'] as $itemData) {
            $orderItem = $purchaseOrder->items()->findOrFail($itemData['id']);
            $quantityToUnreceive = $itemData['quantity_to_unreceive'];

            if ($quantityToUnreceive <= 0) {
                continue;
            }

            // Validate we're not un-receiving more than received
            if ($quantityToUnreceive > $orderItem->quantity_received) {
                throw new \Exception("Cannot un-receive more than received for {$orderItem->item_name}");
            }

            // Update order item received quantity
            $orderItem->quantity_received -= $quantityToUnreceive;
            $orderItem->save();

            // Track unreceived items for notifications
            $unreceivedItems[] = [
                'name' => $orderItem->item_name,
                'quantity_unreceived' => $quantityToUnreceive,
            ];

            // If linked to an inventory item, update quantity on hand
            if ($orderItem->item_id) {
                $item = Item::find($orderItem->item_id);
                if ($item && $item->location_id === $location->id) {
                    // Validate we have enough quantity to un-receive
                    if ($item->quantity_on_hand < $quantityToUnreceive) {
                        throw new \Exception("Cannot un-receive {$quantityToUnreceive} units of {$item->name}. Only {$item->quantity_on_hand} units available in inventory.");
                    }

                    $item->quantity_on_hand -= $quantityToUnreceive;
                    $item->save();

                    // Create item history entry
                    // Build notes with vendor order number if available
                    $historyNotes = null;
                    if ($purchaseOrder->vendor && $purchaseOrder->vendor_order_number) {
                        $historyNotes = "{$purchaseOrder->vendor->name} Order: {$purchaseOrder->vendor_order_number}";
                    }

                    ItemHistory::create([
                        'item_id' => $item->id,
                        'location_id' => $location->id,
                        'event_type' => 'purchase_order_unreceived',
                        'user_id' => auth()->id(),
                        'quantity_change' => -$quantityToUnreceive, // Negative for un-receive
                        'notes' => $historyNotes,
                        'metadata' => [
                            'purchase_order_id' => $purchaseOrder->id,
                            'purchase_order_number' => $purchaseOrder->order_number,
                            'quantity_after' => $item->quantity_on_hand,
                            'vendor_name' => $purchaseOrder->vendor->name,
                        ],
                    ]);

                    $unreceivedSummary[] = "{$item->name}: {$quantityToUnreceive} units";
                }
            } else {
                $unreceivedSummary[] = "{$orderItem->item_name}: {$quantityToUnreceive} units";
            }
        }

        // Update order status
        $purchaseOrder->updateStatus();

        // Send notifications to subscribed users if items were unreceived
        if (!empty($unreceivedItems)) {
            // Refresh the purchase order to get updated status
            $purchaseOrder->refresh();

            // Get all subscribers and send notifications
            $subscribers = $purchaseOrder->subscribers;
            foreach ($subscribers as $subscriber) {
                $subscriber->notify(new PurchaseOrderItemsUnreceivedNotification(
                    $purchaseOrder,
                    $unreceivedItems
                ));
            }
        }
    });

    return redirect()
        ->route('locations.purchase-orders.show', [$location, $purchaseOrder])
        ->with('success', 'Items un-received successfully.');
}
```

**Key Implementation Notes:**

1. **Validation:**
   - Only items with `quantity_received > 0` can be un-received
   - Cannot un-receive more than `quantity_received`
   - Cannot un-receive if inventory quantity is insufficient
   - Cannot un-receive from cancelled, draft, or unordered POs

2. **Database Transaction:**
   - All operations wrapped in DB transaction for atomicity
   - Decreases `quantity_received` on purchase_order_items
   - Decreases `quantity_on_hand` on linked inventory items
   - Creates item history with event type `purchase_order_unreceived`
   - Updates PO status (e.g., from `received` to `partially_received`)

3. **Item History:**
   - Event type: `purchase_order_unreceived`
   - Quantity change: negative value (e.g., -5)
   - Metadata includes PO details and quantity_after

4. **Notifications:**
   - Sends to all subscribed users
   - Uses new `PurchaseOrderItemsUnreceivedNotification` class

---

#### 1.2 Routes

**File:** `routes/web.php`

Add these routes after the existing purchase order routes (around line 373):

```php
Route::get('/locations/{location}/purchase-orders/{purchaseOrder}/unreceive', [PurchaseOrderController::class, 'unreceive'])
    ->name('locations.purchase-orders.unreceive');
Route::post('/locations/{location}/purchase-orders/{purchaseOrder}/unreceive', [PurchaseOrderController::class, 'processUnreceive'])
    ->middleware(['throttle:30,1'])
    ->name('locations.purchase-orders.process-unreceive');
```

---

#### 1.3 Notification Class

**File:** `app/Notifications/PurchaseOrderItemsUnreceivedNotification.php`

Create a new notification class (similar to `PurchaseOrderItemsReceivedNotification`):

```php
<?php

namespace App\Notifications;

use App\Models\NotificationPreference;
use App\Models\PurchaseOrder;
use App\Notifications\Concerns\HandlesNotificationFailures;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

class PurchaseOrderItemsUnreceivedNotification extends Notification implements ShouldQueue
{
    use Queueable, HandlesNotificationFailures;

    /**
     * Create a new notification instance.
     *
     * @param PurchaseOrder $purchaseOrder The purchase order that had items unreceived
     * @param array $unreceivedItems Array of items that were unreceived (each item has 'name' and 'quantity_unreceived')
     */
    public function __construct(
        public PurchaseOrder $purchaseOrder,
        public array $unreceivedItems
    ) {
        //
    }

    /**
     * Get the notification's delivery channels.
     *
     * @return array<int, string>
     */
    public function via(object $notifiable): array
    {
        $channels = [];

        // Explicitly load the location to ensure it's available when queued
        $location = $this->purchaseOrder->location ?? \App\Models\Location::find($this->purchaseOrder->location_id);

        if (NotificationPreference::shouldNotify($notifiable, 'purchase_order_items_unreceived', $location, 'in_app')) {
            $channels[] = 'database';
        }

        if (NotificationPreference::shouldNotify($notifiable, 'purchase_order_items_unreceived', $location, 'email')) {
            $channels[] = 'mail';
        }

        return $channels;
    }

    /**
     * Get the mail representation of the notification.
     */
    public function toMail(object $notifiable): MailMessage
    {
        $itemCount = count($this->unreceivedItems);
        $subject = 'Items Un-received for Purchase Order ' . $this->purchaseOrder->order_number;

        $message = (new MailMessage)
            ->subject($subject)
            ->greeting('Items Un-received')
            ->line('Items have been un-received (reversed) for a purchase order you are subscribed to:');

        // Add each unreceived item
        foreach ($this->unreceivedItems as $item) {
            $message->line('• ' . $item['name'] . ' (Qty: ' . $item['quantity_unreceived'] . ')');
        }

        $message->line('')
            ->line('**Purchase Order:** ' . $this->purchaseOrder->order_number)
            ->line('**Vendor:** ' . $this->purchaseOrder->vendor->name)
            ->line('**Status:** ' . ucfirst(str_replace('_', ' ', $this->purchaseOrder->status)));

        $message->action('View Purchase Order', url('/locations/' . $this->purchaseOrder->location_id . '/purchase-orders/' . $this->purchaseOrder->id));

        return $message;
    }

    /**
     * Get the array representation of the notification.
     *
     * @return array<string, mixed>
     */
    public function toArray(object $notifiable): array
    {
        $itemCount = count($this->unreceivedItems);
        $itemNames = collect($this->unreceivedItems)->pluck('name')->take(3)->implode(', ');

        if ($itemCount > 3) {
            $itemNames .= ' and ' . ($itemCount - 3) . ' more';
        }

        $message = $itemCount === 1
            ? "Item un-received: {$itemNames}"
            : "Items un-received: {$itemNames}";

        return [
            'type' => 'purchase_order_items_unreceived',
            'title' => 'Items Un-received',
            'message' => $message,
            'purchase_order_id' => $this->purchaseOrder->id,
            'purchase_order_number' => $this->purchaseOrder->order_number,
            'vendor_name' => $this->purchaseOrder->vendor->name,
            'location_id' => $this->purchaseOrder->location_id,
            'location_name' => $this->purchaseOrder->location->name,
            'unreceived_items' => $this->unreceivedItems,
            'item_count' => $itemCount,
            'status' => ucfirst(str_replace('_', ' ', $this->purchaseOrder->status)),
            'url' => url('/locations/' . $this->purchaseOrder->location_id . '/purchase-orders/' . $this->purchaseOrder->id),
        ];
    }
}
```

---

### 2. Frontend Implementation

#### 2.1 Unreceive Page Component

**File:** `resources/js/Pages/Locations/PurchaseOrders/Unreceive.vue`

Create a new Vue component (similar to `Receive.vue`):

```vue
<script setup lang="ts">
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import { Head, useForm } from '@inertiajs/vue3';
import PrimaryButton from '@/Components/PrimaryButton.vue';
import SecondaryButton from '@/Components/SecondaryButton.vue';
import InputLabel from '@/Components/InputLabel.vue';
import TextInput from '@/Components/TextInput.vue';
import InputError from '@/Components/InputError.vue';

interface Location {
    id: number;
    name: string;
}

interface Vendor {
    id: number;
    name: string;
}

interface OrderItem {
    id: number;
    item_id: number | null;
    item_name: string;
    quantity_ordered: number;
    quantity_received: number;
    unit_cost: number | null;
    quantity_to_unreceive: number;
}

interface PurchaseOrder {
    id: number;
    order_number: string;
    vendor: Vendor;
    order_date: string;
    tracking_number: string | null;
    status: string;
    items: OrderItem[];
}

const props = defineProps<{
    location: Location;
    order: PurchaseOrder;
}>();

const form = useForm({
    items: props.order.items.map(item => ({
        id: item.id,
        quantity_to_unreceive: item.quantity_to_unreceive,
    })),
});

const submit = () => {
    form.post(route('locations.purchase-orders.process-unreceive', [props.location.id, props.order.id]));
};

// Quick action: Set all to max unreceivable
const unreceiveAll = () => {
    props.order.items.forEach((item, index) => {
        form.items[index].quantity_to_unreceive = item.quantity_received;
    });
};

// Quick action: Clear all
const clearAll = () => {
    props.order.items.forEach((item, index) => {
        form.items[index].quantity_to_unreceive = 0;
    });
};
</script>

<template>
    <AuthenticatedLayout>
        <Head :title="`Un-receive Order ${order.order_number} - ${location.name}`" />

        <template #header>
            <h2 class="text-xl font-semibold leading-tight text-gray-800">
                Un-receive Order {{ order.order_number }} - {{ location.name }}
            </h2>
        </template>

        <div class="py-12">
            <div class="mx-auto max-w-7xl sm:px-6 lg:px-8">
                <div class="overflow-hidden bg-white shadow-sm sm:rounded-lg">
                    <div class="p-4 md:p-6">
                        <!-- Warning Banner -->
                        <div class="mb-6 rounded-md bg-yellow-50 border border-yellow-200 p-4">
                            <div class="flex">
                                <div class="flex-shrink-0">
                                    <svg class="h-5 w-5 text-yellow-400" viewBox="0 0 20 20" fill="currentColor">
                                        <path fill-rule="evenodd" d="M8.257 3.099c.765-1.36 2.722-1.36 3.486 0l5.58 9.92c.75 1.334-.213 2.98-1.742 2.98H4.42c-1.53 0-2.493-1.646-1.743-2.98l5.58-9.92zM11 13a1 1 0 11-2 0 1 1 0 012 0zm-1-8a1 1 0 00-1 1v3a1 1 0 002 0V6a1 1 0 00-1-1z" clip-rule="evenodd" />
                                    </svg>
                                </div>
                                <div class="ml-3">
                                    <h3 class="text-sm font-medium text-yellow-800">
                                        Warning: Un-receiving Items
                                    </h3>
                                    <div class="mt-2 text-sm text-yellow-700">
                                        <p>
                                            Un-receiving items will decrease inventory quantities and update the purchase order status.
                                            This action should only be used to correct receiving errors.
                                        </p>
                                    </div>
                                </div>
                            </div>
                        </div>

                        <!-- Order Info -->
                        <div class="mb-6 grid grid-cols-1 md:grid-cols-3 gap-4">
                            <div>
                                <h3 class="text-sm font-medium text-gray-500">Vendor</h3>
                                <p class="mt-1">{{ order.vendor.name }}</p>
                            </div>
                            <div>
                                <h3 class="text-sm font-medium text-gray-500">Order Date</h3>
                                <p class="mt-1">{{ order.order_date }}</p>
                            </div>
                            <div v-if="order.tracking_number">
                                <h3 class="text-sm font-medium text-gray-500">Tracking Number</h3>
                                <p class="mt-1">{{ order.tracking_number }}</p>
                            </div>
                        </div>

                        <!-- Unreceive Form -->
                        <form @submit.prevent="submit">
                            <!-- Quick Action Buttons -->
                            <div class="mb-4 flex flex-col sm:flex-row justify-end gap-2">
                                <SecondaryButton
                                    type="button"
                                    @click="unreceiveAll"
                                    class="w-full sm:w-auto justify-center min-h-[44px]"
                                >
                                    Un-receive All
                                </SecondaryButton>
                                <SecondaryButton
                                    type="button"
                                    @click="clearAll"
                                    class="w-full sm:w-auto justify-center min-h-[44px]"
                                >
                                    Clear All
                                </SecondaryButton>
                            </div>

                            <!-- Desktop Table View (hidden on mobile) -->
                            <div class="hidden md:block overflow-x-auto">
                                <table class="min-w-full divide-y divide-gray-200">
                                    <thead class="bg-gray-50">
                                        <tr>
                                            <th class="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase">
                                                Item Name
                                            </th>
                                            <th class="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase">
                                                Ordered
                                            </th>
                                            <th class="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase">
                                                Currently Received
                                            </th>
                                            <th class="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase">
                                                Quantity to Un-receive
                                            </th>
                                            <th class="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase">
                                                Unit Cost
                                            </th>
                                        </tr>
                                    </thead>
                                    <tbody class="bg-white divide-y divide-gray-200">
                                        <tr v-for="(item, index) in order.items" :key="item.id">
                                            <td class="px-6 py-4 whitespace-nowrap">
                                                {{ item.item_name }}
                                            </td>
                                            <td class="px-6 py-4 whitespace-nowrap">
                                                {{ item.quantity_ordered }}
                                            </td>
                                            <td class="px-6 py-4 whitespace-nowrap">
                                                {{ item.quantity_received }}
                                            </td>
                                            <td class="px-6 py-4">
                                                <TextInput
                                                    v-model="form.items[index].quantity_to_unreceive"
                                                    type="number"
                                                    min="0"
                                                    :max="item.quantity_received"
                                                    class="w-24 min-h-[44px]"
                                                />
                                                <InputError :message="form.errors[`items.${index}.quantity_to_unreceive`]" class="mt-1" />
                                            </td>
                                            <td class="px-6 py-4 whitespace-nowrap">
                                                {{ item.unit_cost ? `$${item.unit_cost}` : '-' }}
                                            </td>
                                        </tr>
                                    </tbody>
                                </table>
                            </div>

                            <!-- Mobile Card View (visible only on mobile) -->
                            <div class="md:hidden space-y-4">
                                <div
                                    v-for="(item, index) in order.items"
                                    :key="item.id"
                                    class="bg-gray-50 border border-gray-200 rounded-lg p-4"
                                >
                                    <div class="space-y-4">
                                        <!-- Item Name -->
                                        <div>
                                            <h4 class="font-medium text-gray-900">{{ item.item_name }}</h4>
                                        </div>

                                        <!-- Quantities Grid -->
                                        <div class="grid grid-cols-2 gap-3">
                                            <div>
                                                <p class="text-xs text-gray-500">Ordered</p>
                                                <p class="text-sm font-medium">{{ item.quantity_ordered }}</p>
                                            </div>
                                            <div>
                                                <p class="text-xs text-gray-500">Received</p>
                                                <p class="text-sm font-medium text-green-600">{{ item.quantity_received }}</p>
                                            </div>
                                        </div>

                                        <!-- Unit Cost -->
                                        <div v-if="item.unit_cost">
                                            <p class="text-xs text-gray-500">Unit Cost</p>
                                            <p class="text-sm font-medium">${{ item.unit_cost }}</p>
                                        </div>

                                        <!-- Quantity to Un-receive -->
                                        <div>
                                            <InputLabel :for="`quantity_to_unreceive_${index}`" value="Quantity to Un-receive *" />
                                            <TextInput
                                                :id="`quantity_to_unreceive_${index}`"
                                                v-model="form.items[index].quantity_to_unreceive"
                                                type="number"
                                                min="0"
                                                :max="item.quantity_received"
                                                class="w-full mt-1 min-h-[44px]"
                                            />
                                            <InputError :message="form.errors[`items.${index}.quantity_to_unreceive`]" class="mt-1" />
                                        </div>
                                    </div>
                                </div>
                            </div>

                            <div class="mt-6 flex flex-col sm:flex-row justify-end gap-3">
                                <SecondaryButton
                                    type="button"
                                    @click="$inertia.visit(route('locations.purchase-orders.show', [location.id, order.id]))"
                                    class="w-full sm:w-auto justify-center min-h-[44px]"
                                >
                                    Cancel
                                </SecondaryButton>
                                <PrimaryButton :disabled="form.processing" class="w-full sm:w-auto justify-center min-h-[44px]">
                                    Process Un-receive
                                </PrimaryButton>
                            </div>
                        </form>
                    </div>
                </div>
            </div>
        </div>
    </AuthenticatedLayout>
</template>
```

**Key Features:**

1. **Warning Banner:** Yellow alert box warning users about the consequences
2. **Quick Actions:** "Un-receive All" and "Clear All" buttons
3. **Responsive Design:** Desktop table view and mobile card view
4. **Validation:** Max value set to `quantity_received`
5. **Consistent Styling:** Matches existing Receive.vue patterns

---

#### 2.2 Update Show Page

**File:** `resources/js/Pages/Locations/PurchaseOrders/Show.vue`

Add the "Un-receive Items" button in the action buttons section. Insert after the "Receive Items" button (around line 157 for desktop, line 208 for mobile):

**Desktop version (after line 157):**

```vue
<Link
    v-if="(order.status === 'partially_received' || order.status === 'received')"
    :href="route('locations.purchase-orders.unreceive', [location.id, order.id])"
>
    <SecondaryButton class="min-h-[44px]">
        Un-receive Items
    </SecondaryButton>
</Link>
```

**Mobile version (after line 208):**

```vue
<Link
    v-if="(order.status === 'partially_received' || order.status === 'received')"
    :href="route('locations.purchase-orders.unreceive', [location.id, order.id])"
>
    <SecondaryButton class="w-full min-h-[44px]">
        Un-receive Items
    </SecondaryButton>
</Link>
```

**Visibility Logic:**
- Only show when status is `partially_received` or `received`
- Only show to users with `managePurchaseOrders` permission
- Positioned after "Receive Items" button

---

### 3. Item History Event Type

**File:** `resources/js/Pages/Locations/Items/Show.vue`

Add the new event type to the `formatEventType` function (around line 307):

```typescript
function formatEventType(eventType: string): string {
    const eventTypeMap: Record<string, string> = {
        'created': 'Created',
        'updated': 'Updated',
        'deleted': 'Deleted',
        'stock_adjustment': 'Stock Adjustment',
        'checkout': 'Checked Out',
        'checkin': 'Checked In',
        'transferred': 'Transferred',
        'merged': 'Merged',
        'loan_returned': 'Loan Returned',
        'imported': 'Imported',
        'transfer_requested': 'Transfer Requested',
        'transfer_rejected': 'Transfer Rejected',
        'transfer_cancelled': 'Transfer Cancelled',
        'transfer_receiver_approved': 'Transfer Approved',
        'transfer_price_override_rejected': 'Price Override Rejected',
        'purchase_order_received': 'PO Received',        // Add this
        'purchase_order_unreceived': 'PO Un-received',   // Add this
        // Legacy event types (for backwards compatibility)
        'transfer_out': 'Transferred Out',
        'transfer_in': 'Transferred In',
        // ... rest of the map
    };
    return eventTypeMap[eventType] || eventType;
}
```

---

## Quick Toggle Feature on Receive Page

### Enhancement to Receive.vue

**File:** `resources/js/Pages/Locations/PurchaseOrders/Receive.vue`

Add quick action buttons to the receive page. Insert after line 86 (after the order info section):

```vue
<!-- Quick Action Buttons -->
<div class="mb-4 flex flex-col sm:flex-row justify-end gap-2">
    <SecondaryButton
        type="button"
        @click="receiveAllRemaining"
        class="w-full sm:w-auto justify-center min-h-[44px]"
    >
        Receive All Remaining
    </SecondaryButton>
    <SecondaryButton
        type="button"
        @click="clearAll"
        class="w-full sm:w-auto justify-center min-h-[44px]"
    >
        Clear All
    </SecondaryButton>
</div>
```

Add the corresponding methods in the script section (after line 54):

```typescript
// Quick action: Set all to remaining quantity
const receiveAllRemaining = () => {
    props.order.items.forEach((item, index) => {
        form.items[index].quantity_to_receive = item.remaining_quantity;
    });
};

// Quick action: Clear all
const clearAll = () => {
    props.order.items.forEach((item, index) => {
        form.items[index].quantity_to_receive = 0;
    });
};
```

**Features:**
- **Receive All Remaining:** Sets all inputs to their maximum remaining quantity
- **Clear All:** Resets all inputs to 0
- **Responsive:** Works on both desktop and mobile
- **Positioned:** Right-aligned above the items table/cards

---

## Testing Requirements

### Feature Tests

**File:** `tests/Feature/PurchaseOrderTest.php`

Add the following test methods:

```php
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

    $this->expectException(\Exception::class);
    $this->expectExceptionMessage('Cannot un-receive more than received');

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
```

**Test Coverage:**

1. ✅ Basic un-receive functionality
2. ✅ Item history creation
3. ✅ PO status updates
4. ✅ Validation: cannot un-receive more than received
5. ✅ Validation: cannot un-receive if insufficient inventory
6. ✅ Authorization: members cannot un-receive
7. ✅ Cannot un-receive cancelled orders
8. ✅ Notifications sent to subscribers

---

## Documentation Updates

### 1. Update Item History Event Types

**File:** `database/migrations/2025_12_01_224103_create_item_history_table.php`

Update the comment on line 22 to include the new event type:

```php
$table->string('event_type'); // created, updated, transferred, merged, adjusted, checked_out, checked_in, purchase_order_received, purchase_order_unreceived
```

### 2. Add to Notification Preferences

If there's a notification preferences seeder or configuration, add:

```php
'purchase_order_items_unreceived' => [
    'name' => 'Purchase Order Items Un-received',
    'description' => 'Notify when items are un-received from a purchase order you are subscribed to',
    'default_in_app' => true,
    'default_email' => false,
],
```

### 3. Update Documentation

**File:** `docs/shopping-list-purchase-order-implementation-plan.md`

Add a new section about un-receive functionality:

```markdown
## Un-receiving Items

### Overview
Users with `managePurchaseOrders` permission can un-receive items from purchase orders to correct receiving errors.

### Process
1. Navigate to a purchase order with status `partially_received` or `received`
2. Click "Un-receive Items" button
3. Specify quantities to un-receive for each item
4. Submit the form

### Business Rules
- Can only un-receive items that have `quantity_received > 0`
- Cannot un-receive more than the current `quantity_received`
- Cannot un-receive if inventory quantity is insufficient
- Cannot un-receive from cancelled, draft, or unordered POs
- Decreases inventory `quantity_on_hand`
- Updates PO status (e.g., from `received` to `partially_received`)
- Creates item history with event type `purchase_order_unreceived`
- Sends notifications to subscribed users

### Item History Event Type
- **Event Type:** `purchase_order_unreceived`
- **Quantity Change:** Negative value (e.g., -5)
- **Metadata:** Includes PO details and quantity_after
```

---

## Implementation Checklist

### Backend Tasks

- [ ] Add `unreceive()` method to `PurchaseOrderController`
- [ ] Add `processUnreceive()` method to `PurchaseOrderController`
- [ ] Add routes for unreceive endpoints in `routes/web.php`
- [ ] Create `PurchaseOrderItemsUnreceivedNotification` class
- [ ] Update item history migration comment (optional)
- [ ] Add notification preference for unreceive (if applicable)

### Frontend Tasks

- [ ] Create `Unreceive.vue` component
- [ ] Add "Un-receive Items" button to `Show.vue` (desktop)
- [ ] Add "Un-receive Items" button to `Show.vue` (mobile)
- [ ] Add quick action buttons to `Receive.vue`
- [ ] Add `receiveAllRemaining()` method to `Receive.vue`
- [ ] Add `clearAll()` method to `Receive.vue`
- [ ] Update `formatEventType()` in `Items/Show.vue`

### Testing Tasks

- [ ] Add test: `test_inventory_manager_can_unreceive_purchase_order_items`
- [ ] Add test: `test_unreceive_creates_item_history`
- [ ] Add test: `test_unreceive_updates_purchase_order_status`
- [ ] Add test: `test_cannot_unreceive_more_than_received`
- [ ] Add test: `test_cannot_unreceive_if_insufficient_inventory`
- [ ] Add test: `test_member_cannot_unreceive_items`
- [ ] Add test: `test_cannot_unreceive_cancelled_order`
- [ ] Add test: `test_unreceive_sends_notifications_to_subscribers`
- [ ] Run full test suite to ensure no regressions

### Documentation Tasks

- [ ] Update `shopping-list-purchase-order-implementation-plan.md`
- [ ] Update item history migration comment
- [ ] Add notification preference documentation (if applicable)

### Verification Tasks

- [ ] Test un-receive flow in browser
- [ ] Test quick action buttons on receive page
- [ ] Verify notifications are sent
- [ ] Verify item history is created correctly
- [ ] Verify PO status updates correctly
- [ ] Test on mobile devices
- [ ] Test authorization (members cannot access)
- [ ] Test validation errors display correctly

---

## Implementation Order

**Recommended implementation sequence:**

### Phase 1: Core Un-receive Backend (30 min)
1. Create notification class
2. Add controller methods
3. Add routes

### Phase 2: Core Un-receive Frontend (45 min)
4. Create Unreceive.vue component
5. Update Show.vue with un-receive button

### Phase 3: Quick Toggle Feature (15 min)
6. Update Receive.vue with quick action buttons

### Phase 4: Supporting Updates (15 min)
7. Update item history event type display
8. Update documentation

### Phase 5: Testing (60 min)
9. Write and run all tests
10. Manual browser testing
11. Mobile testing

**Total Estimated Time:** ~2.5 hours

---

## Code Patterns to Follow

### 1. Authorization
```php
Gate::authorize('managePurchaseOrders', $location);
```

### 2. Validation
```php
abort_if($purchaseOrder->location_id !== $location->id, 404);
```

### 3. Database Transactions
```php
DB::transaction(function () use ($validated, $purchaseOrder, $location) {
    // All database operations here
});
```

### 4. Item History
```php
ItemHistory::create([
    'item_id' => $item->id,
    'location_id' => $location->id,
    'event_type' => 'purchase_order_unreceived',
    'user_id' => auth()->id(),
    'quantity_change' => -$quantityToUnreceive,
    'notes' => $historyNotes,
    'metadata' => [/* ... */],
]);
```

### 5. Notifications
```php
$subscriber->notify(new PurchaseOrderItemsUnreceivedNotification(
    $purchaseOrder,
    $unreceivedItems
));
```

### 6. Vue Form Handling
```typescript
const form = useForm({
    items: props.order.items.map(item => ({
        id: item.id,
        quantity_to_unreceive: item.quantity_to_unreceive,
    })),
});
```

---

## Success Criteria

✅ **Functionality:**
- Users can un-receive items from POs
- Inventory quantities decrease correctly
- PO status updates appropriately
- Item history is created with correct event type
- Notifications are sent to subscribers

✅ **User Experience:**
- Quick action buttons work on receive page
- Warning banner displays on unreceive page
- Responsive design works on mobile
- Error messages are clear and helpful

✅ **Quality:**
- All tests pass
- No regressions in existing functionality
- Code follows existing patterns
- Documentation is updated

---

## Notes

- The un-receive functionality is intentionally similar to the receive functionality for consistency
- The warning banner helps prevent accidental un-receives
- Quick action buttons improve UX for common scenarios
- Validation prevents data integrity issues
- Notifications keep stakeholders informed

---

**End of Implementation Plan**

