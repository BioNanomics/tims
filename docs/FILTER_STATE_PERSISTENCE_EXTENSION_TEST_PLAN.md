# Filter State Persistence Extension - Test Plan

**Date**: 2026-01-18
**Status**: Ready for Testing
**Persona**: Laravel Product Owner

---

## Overview

This test plan verifies that the extended `returnUrl` pattern correctly preserves filter state across all item action workflows.

## Prerequisites

1. Development server running (`./start-dev.sh` or `php artisan serve` + `npm run dev`)
2. Test location with multiple items
3. Items with various categories, vendors, storage locations
4. At least one item with active checkouts

---

## Test Scenarios

### Test 1: Stock Adjustment Workflow

**Objective**: Verify filters are preserved when adjusting stock quantity

**Steps**:
1. Navigate to Items Index page
2. Apply multiple filters:
   - Search: "test"
   - Category: Select any category
   - Vendor: Select any vendor
   - Storage Location: Select any location
   - Item Type: Select "Consumable" or "Durable"
3. Note the filtered results count
4. Click on any item to view details
5. Scroll to "Adjust Quantity" section (admin+ only)
6. Enter an adjustment amount (e.g., +5)
7. Enter a reason (e.g., "Restock")
8. Click "Adjust" button
9. **Expected**: Redirected back to Items Index with ALL filters preserved
10. **Verify**: Same filtered results count and filter selections visible

**Pass Criteria**: ✅ All filters preserved, same results displayed

---

### Test 2: Checkout Workflow

**Objective**: Verify filters are preserved when checking out an item

**Steps**:
1. Navigate to Items Index page
2. Apply multiple filters (same as Test 1)
3. Note the filtered results count
4. Click on any item with available quantity
5. Scroll to "Checkout Item" section
6. Enter quantity to checkout (e.g., 1)
7. Optionally enter expected return date and notes
8. Click "Checkout" button
9. **Expected**: Redirected back to Items Index with ALL filters preserved
10. **Verify**: Same filtered results count and filter selections visible

**Pass Criteria**: ✅ All filters preserved, same results displayed

---

### Test 3: Checkin Workflow

**Objective**: Verify filters are preserved when checking in an item

**Steps**:
1. Navigate to Items Index page
2. Apply multiple filters (same as Test 1)
3. Note the filtered results count
4. Click on any item with active checkouts
5. Scroll to "Active Checkouts" section
6. Click "Check In" button for any active checkout
7. **Expected**: Redirected back to Items Index with ALL filters preserved
8. **Verify**: Same filtered results count and filter selections visible

**Pass Criteria**: ✅ All filters preserved, same results displayed

---

### Test 4: Loan Transfer Return Workflow

**Objective**: Verify filters are preserved when returning a loan transfer

**Prerequisites**: Item with an active loan transfer checkout

**Steps**:
1. Navigate to Items Index page
2. Apply multiple filters (same as Test 1)
3. Note the filtered results count
4. Click on any item with an active loan transfer checkout
5. Scroll to "Active Checkouts" section
6. Click "Check In" button for the loan transfer checkout
7. **Expected**: Redirected back to Items Index with ALL filters preserved
8. **Verify**: Same filtered results count and filter selections visible

**Pass Criteria**: ✅ All filters preserved, same results displayed

---

### Test 5: Negative Adjustment Confirmation

**Objective**: Verify filters are preserved even when adjustment requires confirmation

**Steps**:
1. Navigate to Items Index page
2. Apply multiple filters (same as Test 1)
3. Click on an item with low quantity
4. Attempt to adjust quantity to create negative available quantity
5. **Expected**: Warning message displayed
6. Click "Confirm and Proceed"
7. **Expected**: Redirected back to Items Index with ALL filters preserved
8. **Verify**: Same filtered results count and filter selections visible

**Pass Criteria**: ✅ All filters preserved through confirmation flow

---

### Test 6: Overbook Checkout Confirmation

**Objective**: Verify filters are preserved even when checkout requires confirmation

**Steps**:
1. Navigate to Items Index page
2. Apply multiple filters (same as Test 1)
3. Click on an item with low available quantity
4. Attempt to checkout more than available quantity
5. **Expected**: Overbook warning displayed
6. Click "Confirm and Proceed"
7. **Expected**: Redirected back to Items Index with ALL filters preserved
8. **Verify**: Same filtered results count and filter selections visible

**Pass Criteria**: ✅ All filters preserved through confirmation flow

---

### Test 7: Custom Field Filters

**Objective**: Verify custom field filters are also preserved

**Prerequisites**: Items with custom fields defined

**Steps**:
1. Navigate to Items Index page
2. Apply custom field filters (if available)
3. Also apply standard filters
4. Perform any action (checkout, adjust, or checkin)
5. **Expected**: Redirected back to Items Index with ALL filters preserved
6. **Verify**: Custom field filters still applied

**Pass Criteria**: ✅ Custom field filters preserved

---

### Test 8: Filter Panel State

**Objective**: Verify filter panel open/closed state is preserved

**Steps**:
1. Navigate to Items Index page
2. Open the filter panel (if collapsed)
3. Apply some filters
4. Perform any action (checkout, adjust, or checkin)
5. **Expected**: Redirected back to Items Index with filter panel in same state
6. **Verify**: Filter panel open/closed state preserved

**Pass Criteria**: ✅ Filter panel state preserved

---

### Test 9: Backward Compatibility

**Objective**: Verify system works without returnUrl parameter

**Steps**:
1. Directly navigate to an item show page (bypass Items Index)
2. Perform any action (checkout, adjust, or checkin)
3. **Expected**: Redirected back to Item Show page (not Items Index)
4. **Verify**: No errors, normal redirect behavior

**Pass Criteria**: ✅ Fallback to Item Show page works correctly

---

### Test 10: Edit Workflow (Existing)

**Objective**: Verify existing Edit workflow still works

**Steps**:
1. Navigate to Items Index page
2. Apply multiple filters
3. Click on any item
4. Click "Edit" button
5. Make changes and click "Update Item"
6. **Expected**: Redirected back to Items Index with ALL filters preserved
7. **Verify**: Same filtered results count and filter selections visible

**Pass Criteria**: ✅ Existing Edit workflow unaffected

---

## Browser Compatibility Testing

Test all scenarios in:
- ✅ Chrome/Edge (Desktop)
- ✅ Firefox (Desktop)
- ✅ Safari (Desktop)
- ✅ Mobile Safari (iOS)
- ✅ Chrome (Android)

---

## Summary

All workflows from Items Index → Item Show → [Action] → Items Index should preserve:
- ✅ Search query
- ✅ Category filters
- ✅ Vendor filters
- ✅ Storage location filters
- ✅ Item type filter (consumable/durable)
- ✅ Stock status filter (low stock, hide no available)
- ✅ Custom field filters
- ✅ Filter panel open/closed state
- ✅ Pagination state (if applicable)

---

## Reporting Issues

If any test fails, report:
1. Test scenario number
2. Steps to reproduce
3. Expected vs actual behavior
4. Browser and version
5. Console errors (if any)

