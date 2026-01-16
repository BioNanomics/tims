# Filter State Persistence - Test Plan

**Date**: 2026-01-16  
**Feature**: Filter state persistence for Items Index page  
**Status**: Ready for Testing

---

## Test Environment Setup

1. Start the development server: `./start-dev.sh` or `php artisan serve` + `npm run dev`
2. Log in as a user with access to a location
3. Navigate to a location's Items page
4. Ensure there are multiple items in different categories with different attributes

---

## Test Scenarios

### Scenario 1: Browser Back Button with Search Filter

**Steps**:
1. Navigate to Items Index page
2. Enter "test" in the search box
3. Wait for results to filter
4. Click on any item in the filtered results
5. On the item detail page, click the browser's back button

**Expected Result**:
- ✅ Returns to Items Index page
- ✅ Search box still contains "test"
- ✅ Results are still filtered to show only items matching "test"

---

### Scenario 2: Breadcrumb Back Button with Category Filter

**Steps**:
1. Navigate to Items Index page
2. Open the filters panel
3. Select one or more categories
4. Wait for results to filter
5. Click on any item in the filtered results
6. On the item detail page, click the "Back to items" breadcrumb button (arrow icon)

**Expected Result**:
- ✅ Returns to Items Index page
- ✅ Selected categories are still active in the filter panel
- ✅ Results are still filtered to show only items in selected categories

---

### Scenario 3: Multiple Filters Combined

**Steps**:
1. Navigate to Items Index page
2. Apply multiple filters:
   - Search: "widget"
   - Category: "Electronics"
   - Item Type: "Consumable"
   - Low Stock Only: checked
3. Click on any item in the filtered results
4. Test BOTH navigation methods:
   a. Click browser back button
   b. Navigate forward again, then click breadcrumb

**Expected Result**:
- ✅ ALL filters are preserved with both navigation methods
- ✅ Search query is maintained
- ✅ Category selection is maintained
- ✅ Item type filter is maintained
- ✅ Low stock checkbox is maintained

---

### Scenario 4: Custom Field Filters

**Steps**:
1. Navigate to Items Index page for a location with custom fields
2. Apply a custom field filter (text, select, or multiselect)
3. Click on any item in the filtered results
4. Click browser back button OR breadcrumb

**Expected Result**:
- ✅ Custom field filter is preserved
- ✅ Results show only items matching the custom field criteria

---

### Scenario 5: Pagination with Filters

**Steps**:
1. Navigate to Items Index page with many items
2. Apply filters to get multiple pages of results
3. Navigate to page 2 or 3 using pagination
4. Click on an item
5. Click back (browser or breadcrumb)

**Expected Result**:
- ✅ Returns to the same page number
- ✅ Filters are still applied
- ✅ Pagination state is preserved

---

### Scenario 6: Direct Navigation (No Return URL)

**Steps**:
1. Copy the URL of an item detail page
2. Open a new browser tab
3. Paste the URL and navigate directly to the item
4. Click the "Back to items" breadcrumb

**Expected Result**:
- ✅ Returns to Items Index page
- ✅ Shows all items (no filters applied)
- ✅ No errors occur

---

### Scenario 7: Filter Panel State

**Steps**:
1. Navigate to Items Index page
2. Open the filters panel (if it's collapsible)
3. Apply some filters
4. Click on an item
5. Click back

**Expected Result**:
- ✅ Filters are preserved
- ✅ Filter panel state (open/closed) may reset (this is acceptable)

---

### Scenario 8: Mobile Testing

**Steps**:
1. Open the site on a mobile device or resize browser to mobile width
2. Navigate to Items Index page
3. Apply filters using mobile UI
4. Tap on an item card
5. Tap the back button (breadcrumb)

**Expected Result**:
- ✅ Filters are preserved on mobile
- ✅ Mobile card view shows filtered results
- ✅ Touch interactions work correctly

---

## Edge Cases to Test

### Edge Case 1: Empty Filters
- Navigate with no filters applied
- Back button should return to unfiltered index

### Edge Case 2: All Filters Applied
- Apply every possible filter type
- Verify all are preserved

### Edge Case 3: Special Characters in Search
- Search for items with special characters (quotes, ampersands, etc.)
- Verify search is preserved correctly

### Edge Case 4: Very Long Filter URLs
- Apply many filters to create a long URL
- Verify URL doesn't break or get truncated

---

## Browser Compatibility

Test on:
- ✅ Chrome/Edge (latest)
- ✅ Firefox (latest)
- ✅ Safari (latest)
- ✅ Mobile Safari (iOS)
- ✅ Chrome Mobile (Android)

---

## Success Criteria

All test scenarios must pass with:
1. ✅ Filters preserved when using browser back button
2. ✅ Filters preserved when using breadcrumb back button
3. ✅ No JavaScript errors in console
4. ✅ No visual glitches or UI issues
5. ✅ Performance is acceptable (no noticeable lag)

---

## Regression Testing

Verify that existing functionality still works:
- ✅ Applying filters updates results correctly
- ✅ Clearing filters works
- ✅ Pagination works
- ✅ Creating/editing items works
- ✅ All other item operations work normally

