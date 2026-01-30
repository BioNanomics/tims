# Purchase Order Subscribe Feature Implementation

## Summary
Successfully implemented the subscribe/unsubscribe button for Purchase Orders in the UI. The backend functionality was already complete, so this implementation only required frontend changes.

## Changes Made

### File Modified: `resources/js/Pages/Locations/PurchaseOrders/Show.vue`

#### 1. Updated TypeScript Interface (Line 45)
Added `is_subscribed: boolean` to the `PurchaseOrder` interface to track subscription status.

#### 2. Added Toggle Function (Lines 95-101)
```typescript
const toggleSubscription = () => {
    if (props.order.is_subscribed) {
        router.delete(route('locations.purchase-orders.unsubscribe', [props.location.id, props.order.id]));
    } else {
        router.post(route('locations.purchase-orders.subscribe', [props.location.id, props.order.id]));
    }
};
```

#### 3. Added Subscribe Button - Desktop View (Lines 118-131)
- Placed before management buttons (visible to all users, not just managers)
- Shows filled bell icon when subscribed, outlined bell when not subscribed
- Button text changes between "Subscribe" and "Unsubscribe"
- Includes helpful tooltip explaining the feature

#### 4. Added Subscribe Button - Mobile View (Lines 169-184)
- Same functionality as desktop, but full-width for mobile
- Placed at the top of the mobile action buttons

## Features

### User Experience
- **Visibility**: Available to ALL location members (not just those with `managePurchaseOrders` permission)
- **Visual Feedback**: 
  - Filled bell icon (🔔) when subscribed
  - Outlined bell icon when not subscribed
  - Button text changes dynamically
- **Tooltips**: Helpful hover text explaining what the button does
- **Responsive**: Works on both desktop and mobile layouts

### Functionality
- **Subscribe**: Users receive notifications when items are received for this PO
- **Unsubscribe**: Users stop receiving notifications for this PO
- **Backend Routes**:
  - Subscribe: `POST /locations/{location}/purchase-orders/{purchaseOrder}/subscribe`
  - Unsubscribe: `DELETE /locations/{location}/purchase-orders/{purchaseOrder}/unsubscribe`

## Backend (Already Implemented)
- Controller methods: `PurchaseOrderController::subscribe()` and `PurchaseOrderController::unsubscribe()`
- Routes defined in `routes/web.php` (lines 366-371)
- Comprehensive tests in `tests/Feature/PurchaseOrderSubscriptionTest.php`
- Notifications sent via `PurchaseOrderItemsReceivedNotification`

## Location in UI
The subscribe button appears in the **Purchase Order detail page header**, to the left of the management buttons:

**Desktop**: `[Subscribe/Unsubscribe] [Edit Order] [Mark as Ordered] [Receive Items] [Cancel Order]`

**Mobile**: Stacked vertically with Subscribe/Unsubscribe at the top

## Testing Recommendations
1. Navigate to any Purchase Order detail page
2. Click the "Subscribe" button - should see success message
3. Refresh the page - button should now show "Unsubscribe" with filled bell icon
4. Click "Unsubscribe" - should see success message
5. Verify notifications are sent when items are received (for subscribed users only)
6. Test on mobile devices to ensure responsive layout works correctly

## Notes
- The backend already passes `is_subscribed` status to the view (confirmed in `PurchaseOrderController::show()` line 345)
- All existing tests should continue to pass
- No database migrations needed (subscription functionality already exists)
- Feature is permission-aware: any location member can subscribe, but only managers see management buttons

