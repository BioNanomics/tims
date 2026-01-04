# Available Quantity Update - Pending Transfer Support

## Overview

Updated the `Item` model's `available_quantity` accessor to account for pending outgoing transfers, preventing inventory from being overdrawn when creating new transfers or checkouts.

## Problem Statement

Previously, `available_quantity` only considered checked-out items:
```php
available_quantity = quantity_on_hand - checked_out_quantity
```

This allowed users to create multiple pending transfers that collectively exceeded available inventory, potentially resulting in negative inventory when transfers were completed.

## Solution

The `available_quantity` now accounts for items committed to pending outgoing transfers:
```php
available_quantity = quantity_on_hand - checked_out_quantity - pending_transfer_quantity
```

## Changes Made

### 1. Item Model (`app/Models/Item.php`)

#### Added Relationship
- **`outgoingTransferItems()`**: HasMany relationship to track transfer items where this item is the source

#### Updated Accessors
- **`getAvailableQuantityAttribute()`**: Now subtracts pending transfer quantity
- **`getPendingTransferQuantityAttribute()`**: New public accessor for transparency

#### New Protected Method
- **`getPendingTransferQuantity()`**: Calculates quantity committed to pending transfers
  - Counts transfers with status 'pending' or 'approved'
  - Only counts outgoing transfers (where this item is the source)
  - Handles both permanent transfers and unreturned loans
  - Uses approved quantity when available, otherwise uses requested quantity
  - Optimized to use eager-loaded relationships when available

#### Updated Appends
Added `pending_transfer_quantity` to the `$appends` array for automatic serialization.

### 2. TransferController (`app/Http/Controllers/TransferController.php`)

#### Updated `create()` Method
Eager loads relationships needed for `available_quantity` calculation:
- `activeCheckouts`
- `outgoingTransferItems` with appropriate constraints
- `transfer` relationship for status checking

#### Updated `getItemsFromLocation()` Method
Same eager loading optimization for items fetched from trusted locations.

### 3. ItemController (`app/Http/Controllers/ItemController.php`)

#### Updated `index()` Method
Eager loads relationships to prevent N+1 queries when displaying item lists.

#### Updated `show()` Method
Eager loads relationships to prevent N+1 queries when displaying item details.

## Transfer Status Handling

### Counted Statuses (Reduce Available Quantity)
- **pending**: Transfer created but not yet approved
- **approved**: Transfer approved but not yet completed

### Not Counted Statuses (Do Not Reduce Available Quantity)
- **completed**: Transfer finished, inventory already adjusted
- **cancelled**: Transfer cancelled, items released back to inventory
- **rejected**: Transfer rejected, items never committed

## Loan Transfer Handling

- **Pending/Approved Loans**: Reduce available quantity until returned
- **Returned Loans**: Do not reduce available quantity (have `actual_return_at` set)
- **Permanent Transfers**: Always reduce available quantity when pending/approved

## Performance Optimization

### Eager Loading Strategy
When loading items, the following relationships are eager loaded with constraints:
```php
'outgoingTransferItems' => function ($query) {
    $query->whereHas('transfer', function ($q) {
        $q->whereIn('status', ['pending', 'approved']);
    })
    ->where(function ($q) {
        $q->where('transfer_type', 'permanent')
          ->orWhere(function ($subQ) {
              $subQ->where('transfer_type', 'loan')
                   ->whereNull('actual_return_at');
          });
    })
    ->with('transfer:id,status');
}
```

### Relationship Loading Check
The `getPendingTransferQuantity()` method checks if relationships are already loaded:
- If loaded: Uses in-memory data (no additional queries)
- If not loaded: Executes optimized query

This prevents N+1 query issues while maintaining flexibility.

## Testing

Created comprehensive test suite (`tests/Unit/ItemAvailableQuantityTest.php`) covering:
- Available quantity without checkouts or transfers
- Available quantity with checkouts only
- Available quantity with pending transfers
- Available quantity with approved transfers
- Combined checkouts and pending transfers
- Completed transfers (should not affect availability)
- Cancelled transfers (should not affect availability)
- Rejected transfers (should not affect availability)
- Pending loans (should affect availability)
- Returned loans (should not affect availability)
- Multiple pending transfers
- Approved quantity vs requested quantity handling

## Impact on Existing Features

### Transfer Creation
- Validation now correctly prevents creating transfers that would overdraw inventory
- Accounts for all pending outgoing transfers when checking availability

### Checkout Creation
- Validation now correctly prevents checkouts that would overdraw inventory
- Accounts for all pending outgoing transfers when checking availability

### Item Display
- Item lists and detail pages now show accurate available quantities
- Users can see how many items are committed to pending transfers

## API Changes

### New Attribute
Items now include `pending_transfer_quantity` in their JSON representation:
```json
{
  "id": 1,
  "name": "Example Item",
  "quantity_on_hand": 100,
  "checked_out_quantity": 20,
  "pending_transfer_quantity": 15,
  "available_quantity": 65
}
```

## Migration Notes

No database migrations required. This is a pure logic change to the `available_quantity` calculation.

## Backward Compatibility

Fully backward compatible. The change only affects the calculation of `available_quantity`, which is a computed attribute. All existing code continues to work as expected.

## Future Considerations

1. **Dashboard/Reports**: Consider adding pending transfer quantity to inventory reports
2. **Notifications**: Consider notifying users when available quantity is low due to pending transfers
3. **Transfer Approval**: Consider showing impact on available quantity when approving transfers
4. **Bulk Operations**: Ensure bulk transfer operations properly account for available quantity

