# Low Available Stock Filter Bug Fix

## Summary
Fixed a critical bug in the "Low Available Stock" filter where items were incorrectly appearing in filtered results when they shouldn't.

## The Bug

**Reported Issue:**
- An item with **14 available quantity** and a **restock threshold of 10** was appearing in the "Low Available Stock" filter
- Since 14 > 10, this item should NOT appear in the filter
- The filter should only show items where `available_quantity <= restock_threshold`

**Root Cause:**
The SQL query in the `low_available_stock` filter was checking for transfers with status `IN ('pending', 'approved')`, but the `available_quantity` attribute only counts transfers with status `'pending'`.

This mismatch caused the filter to calculate a different available quantity than what's displayed on the item details page.

## The Fix

### Files Changed
- `app/Http/Controllers/ItemController.php` (2 locations)

### Changes Made

**In `index()` method (line 446):**
- Changed: `AND transfers.status IN (?, ?)` 
- To: `AND transfers.status = ?`
- Updated bindings from `['pending', 'approved', 'permanent', 'loan']` to `['pending', 'permanent', 'loan']`

**In `export()` method (line 976):**
- Same changes as above

### Why This Fix Works

The `available_quantity` attribute is calculated as:
```php
available_quantity = quantity_on_hand - checked_out_quantity - pending_transfer_quantity
```

The `pending_transfer_quantity` only includes transfers with status `'pending'` (see `Item::getPendingTransferQuantity()` at line 374-418).

**Key insight:** When a transfer is approved, the inventory is immediately adjusted via `adjustInventoryOnApproval()`. Therefore, approved transfers should NOT be counted in `pending_transfer_quantity` because the quantity has already been deducted from `quantity_on_hand`.

## Tests Added

Added three comprehensive tests to `tests/Feature/ItemTest.php`:

### 1. `test_low_available_stock_filter_excludes_approved_transfers`
Tests the exact bug scenario:
- Item with 14 quantity on hand, restock threshold of 10
- Has an approved transfer for 5 units
- Available quantity should be 14 (approved transfers don't reduce it)
- Should NOT appear in low_available_stock filter since 14 > 10

### 2. `test_low_available_stock_filter_pending_vs_approved_transfers`
Compares pending vs approved transfers side-by-side:
- Item 1: Has PENDING transfer → should reduce available quantity → SHOULD appear in filter
- Item 2: Has APPROVED transfer → should NOT reduce available quantity → should NOT appear in filter
- Item 3: No transfers → should NOT appear in filter

### 3. `test_low_available_stock_filter_with_completed_transfer`
Tests completed transfers:
- Item with completed transfer should NOT reduce available quantity
- Should NOT appear in filter

## Running the Tests

To verify the fix works correctly, run:

```bash
# Run all low_available_stock filter tests
php artisan test --filter=test_low_available_stock

# Run just the new tests
php artisan test --filter=test_low_available_stock_filter_excludes_approved_transfers
php artisan test --filter=test_low_available_stock_filter_pending_vs_approved_transfers
php artisan test --filter=test_low_available_stock_filter_with_completed_transfer
```

## Expected Behavior After Fix

The "Low Available Stock" filter now correctly:
1. Only counts PENDING transfers (not approved/completed)
2. Matches the `available_quantity` attribute calculation
3. Only shows items where `available_quantity <= restock_threshold`

## Related Documentation

- `AVAILABLE_QUANTITY_UPDATE.md` - Documents how available_quantity is calculated
- `app/Models/Item.php` lines 374-418 - `getPendingTransferQuantity()` implementation
- `app/Models/Item.php` lines 269-274 - `getAvailableQuantityAttribute()` implementation

