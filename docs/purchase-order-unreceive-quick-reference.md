# Purchase Order Un-Receive - Quick Reference Guide

**Version:** 1.0  
**Date:** 2026-02-20

---

## Quick Links

- **Full Implementation Plan:** [purchase-order-unreceive-implementation-plan.md](./purchase-order-unreceive-implementation-plan.md)
- **Estimated Time:** ~2.5 hours
- **Complexity:** Medium

---

## What's Being Added

### 1. Core Un-Receive Functionality
- New page to un-receive items from POs
- Decreases inventory quantities
- Updates PO status
- Creates item history
- Sends notifications

### 2. Quick Toggle Buttons on Receive Page
- "Receive All Remaining" button
- "Clear All" button
- Improves UX for common scenarios

---

## Files to Create

### New Files (3)

1. **`app/Notifications/PurchaseOrderItemsUnreceivedNotification.php`**
   - Notification sent when items are unreceived
   - Similar to `PurchaseOrderItemsReceivedNotification`

2. **`resources/js/Pages/Locations/PurchaseOrders/Unreceive.vue`**
   - Vue component for unreceive page
   - Similar to `Receive.vue`

3. **`docs/purchase-order-unreceive-implementation-plan.md`**
   - This implementation plan document

---

## Files to Modify

### Backend (2 files)

1. **`app/Http/Controllers/PurchaseOrderController.php`**
   - Add `unreceive()` method
   - Add `processUnreceive()` method

2. **`routes/web.php`**
   - Add 2 new routes for unreceive

### Frontend (3 files)

3. **`resources/js/Pages/Locations/PurchaseOrders/Show.vue`**
   - Add "Un-receive Items" button (2 places: desktop + mobile)

4. **`resources/js/Pages/Locations/PurchaseOrders/Receive.vue`**
   - Add quick action buttons
   - Add `receiveAllRemaining()` method
   - Add `clearAll()` method

5. **`resources/js/Pages/Locations/Items/Show.vue`**
   - Add event type mapping for `purchase_order_unreceived`

### Testing (1 file)

6. **`tests/Feature/PurchaseOrderTest.php`**
   - Add 8 new test methods

---

## Key Code Snippets

### 1. Controller Method Signature

```php
// In PurchaseOrderController.php
public function unreceive(Location $location, PurchaseOrder $purchaseOrder): Response
public function processUnreceive(Request $request, Location $location, PurchaseOrder $purchaseOrder): RedirectResponse
```

### 2. Routes

```php
// In routes/web.php (after line 373)
Route::get('/locations/{location}/purchase-orders/{purchaseOrder}/unreceive', [PurchaseOrderController::class, 'unreceive'])
    ->name('locations.purchase-orders.unreceive');
Route::post('/locations/{location}/purchase-orders/{purchaseOrder}/unreceive', [PurchaseOrderController::class, 'processUnreceive'])
    ->middleware(['throttle:30,1'])
    ->name('locations.purchase-orders.process-unreceive');
```

### 3. Item History Event Type

```php
'event_type' => 'purchase_order_unreceived',
'quantity_change' => -$quantityToUnreceive, // Negative!
```

### 4. Quick Action Buttons (Receive.vue)

```vue
<!-- Add after line 86 -->
<div class="mb-4 flex flex-col sm:flex-row justify-end gap-2">
    <SecondaryButton type="button" @click="receiveAllRemaining" class="w-full sm:w-auto justify-center min-h-[44px]">
        Receive All Remaining
    </SecondaryButton>
    <SecondaryButton type="button" @click="clearAll" class="w-full sm:w-auto justify-center min-h-[44px]">
        Clear All
    </SecondaryButton>
</div>
```

```typescript
// Add after line 54
const receiveAllRemaining = () => {
    props.order.items.forEach((item, index) => {
        form.items[index].quantity_to_receive = item.remaining_quantity;
    });
};

const clearAll = () => {
    props.order.items.forEach((item, index) => {
        form.items[index].quantity_to_receive = 0;
    });
};
```

### 5. Un-receive Button (Show.vue)

```vue
<!-- Desktop: Add after line 157 -->
<Link
    v-if="(order.status === 'partially_received' || order.status === 'received')"
    :href="route('locations.purchase-orders.unreceive', [location.id, order.id])"
>
    <SecondaryButton class="min-h-[44px]">
        Un-receive Items
    </SecondaryButton>
</Link>

<!-- Mobile: Add after line 208 -->
<Link
    v-if="(order.status === 'partially_received' || order.status === 'received')"
    :href="route('locations.purchase-orders.unreceive', [location.id, order.id])"
>
    <SecondaryButton class="w-full min-h-[44px]">
        Un-receive Items
    </SecondaryButton>
</Link>
```

---

## Validation Rules

### Un-receive Validation

1. ✅ Only items with `quantity_received > 0` can be unreceived
2. ✅ Cannot unreceive more than `quantity_received`
3. ✅ Cannot unreceive if inventory `quantity_on_hand` is insufficient
4. ✅ Cannot unreceive from cancelled, draft, or ordered POs
5. ✅ Requires `managePurchaseOrders` permission

---

## Testing Checklist

- [ ] `test_inventory_manager_can_unreceive_purchase_order_items`
- [ ] `test_unreceive_creates_item_history`
- [ ] `test_unreceive_updates_purchase_order_status`
- [ ] `test_cannot_unreceive_more_than_received`
- [ ] `test_cannot_unreceive_if_insufficient_inventory`
- [ ] `test_member_cannot_unreceive_items`
- [ ] `test_cannot_unreceive_cancelled_order`
- [ ] `test_unreceive_sends_notifications_to_subscribers`

---

## Implementation Order

1. **Backend** (30 min)
   - Create notification class
   - Add controller methods
   - Add routes

2. **Frontend - Un-receive** (45 min)
   - Create Unreceive.vue
   - Update Show.vue

3. **Frontend - Quick Toggle** (15 min)
   - Update Receive.vue

4. **Supporting** (15 min)
   - Update event type display
   - Update docs

5. **Testing** (60 min)
   - Write tests
   - Manual testing

---

## Common Pitfalls to Avoid

❌ **Don't forget:**
- Negative quantity_change in item history
- Validation for insufficient inventory
- Warning banner on unreceive page
- Both desktop AND mobile button placements
- Import statements for new notification class

✅ **Remember:**
- Use DB transactions
- Send notifications to subscribers
- Update PO status after unreceiving
- Follow existing code patterns

---

## Success Indicators

✅ All tests pass  
✅ Can unreceive items and inventory decreases  
✅ PO status updates correctly  
✅ Item history shows negative quantity_change  
✅ Notifications sent to subscribers  
✅ Quick buttons work on receive page  
✅ Responsive on mobile  
✅ Authorization works correctly  

---

**For detailed implementation instructions, see the full plan:**  
[purchase-order-unreceive-implementation-plan.md](./purchase-order-unreceive-implementation-plan.md)

