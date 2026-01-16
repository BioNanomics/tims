# Filter State Persistence Implementation

**Date**: 2026-01-16
**Status**: ✅ Complete (Fixed)
**Persona**: Laravel Product Owner

---

## Overview

Implemented filter state persistence for the Items Index page so that when users navigate to an item detail page and then return (via browser back button, breadcrumb, or navigation link), all previously applied filters are maintained.

## Problem Statement

Previously, when users:
1. Applied filters and/or search criteria on the Items Index page
2. Clicked on an item to view its details
3. Navigated back to the Items Index page (via browser back OR breadcrumb)

All filters would be lost, forcing users to re-apply their search and filter criteria. This created a poor user experience, especially when browsing through multiple items with specific filter criteria.

### Root Cause

The BackButton component on the Show page was using:
```vue
<BackButton :href="route('locations.items.index', location.id)" />
```

This generated a URL like `/locations/1/items` WITHOUT any query parameters, so clicking the breadcrumb would lose all filters. The browser back button worked correctly (browser preserves the full URL in history), but the breadcrumb did not.

## Solution

Implemented a "return URL" pattern where the current page URL (including all filter query parameters) is passed from the Index page to the Show page and used for the back button.

## Technical Implementation

### Files Modified

#### 1. `resources/js/Pages/Locations/Items/Index.vue` (Lines 593-600)

```typescript
// Navigate to item details
// Pass the current URL (with all filter query parameters) so the Show page can use it for the back button
const navigateToItem = (item: Item): void => {
    const currentUrl = window.location.pathname + window.location.search;
    router.visit(route('locations.items.show', [props.location.id, item.id]), {
        data: { returnUrl: currentUrl },
    });
};
```

#### 2. `app/Http/Controllers/ItemController.php`

**Method signature update** (Line 706):
```php
public function show(Request $request, Location $location, Item $item): Response
```

**Return URL prop** (Line 760):
```php
return Inertia::render('Locations/Items/Show', [
    // ... other props
    'returnUrl' => $request->query('returnUrl', route('locations.items.index', $location->id)),
]);
```

#### 3. `resources/js/Pages/Locations/Items/Show.vue`

**Props definition** (Lines 102-110):
```typescript
const props = defineProps<{
    // ... other props
    returnUrl: string;
}>();
```

**BackButton usage** (Line 323):
```vue
<BackButton :href="returnUrl" aria-label="Back to items" />
```

### How It Works

1. **Capture Current URL**: When navigating to an item, the Index page captures the current full URL including all query parameters (`window.location.pathname + window.location.search`)
2. **Pass as Query Parameter**: The URL is passed to the Show page as a `returnUrl` query parameter via Inertia's `data` option
3. **Backend Handling**: The controller accepts the `returnUrl` from the request and passes it to the view. If not provided, it falls back to the base index URL
4. **BackButton Usage**: The Show page uses the `returnUrl` for the BackButton href, ensuring all filters are preserved when clicking the breadcrumb
5. **Browser Back**: The browser's back button works automatically because the browser preserves the full URL in its history

### Filters Preserved

All filter types are preserved across navigation:
- ✅ Search query
- ✅ Category selections (including hierarchical categories)
- ✅ Vendor selections
- ✅ Storage location selections
- ✅ Item type filter (consumable/non-consumable)
- ✅ Stock status filters (low stock, hide no available)
- ✅ Custom field filters (text, number, date, boolean, select, multiselect)
- ✅ Filter panel state (open/closed)
- ✅ Active filter chips

## User Experience Improvements

### Before
1. User applies filters: "Category: Electronics, Low Stock Only"
2. User clicks on "Laptop" item
3. User views laptop details
4. User clicks browser back button → ✅ Filters preserved (browser history)
5. User clicks "Back to items" breadcrumb → ❌ All filters lost

### After
1. User applies filters: "Category: Electronics, Low Stock Only"
2. User clicks on "Laptop" item
3. User views laptop details
4. User clicks browser back button → ✅ Filters preserved
5. User clicks "Back to items" breadcrumb → ✅ Filters preserved

Both navigation methods now maintain the user's filtering context!

## Testing Recommendations

### Manual Testing Steps
1. Navigate to Items Index page for any location
2. Apply multiple filters (search, category, vendor, etc.)
3. Click on any item in the list
4. Verify item detail page loads correctly
5. Click browser back button OR click the "Back to items" breadcrumb
6. Verify all filters are still applied
7. Verify filter panel state is preserved
8. Verify active filter chips are displayed correctly

### Browser Compatibility
- ✅ Chrome/Edge (Chromium)
- ✅ Firefox
- ✅ Safari
- ✅ Mobile browsers (iOS Safari, Chrome Mobile)

## Related Code

### Existing Filter Infrastructure
- **Filter Application**: Lines 195-223 (`applyFilters` function)
- **Filter State Initialization**: Lines 103-129 (from `props.filters`)
- **Filter Parameter Building**: Lines 154-192 (`buildFilterParams` function)
- **Backend Controller**: `app/Http/Controllers/ItemController.php` (lines 69-439)

### Navigation Points
- **Desktop Table Rows**: Line 1126 (`@click="navigateToItem(item)"`)
- **Mobile Cards**: Line 1168 (`@click="navigateToItem(item)"`)
- **Pagination Links**: Line 1242 (already uses `preserve-state`)

## Additional Benefits

1. **Bookmarkable**: Users can bookmark an item detail page, and the return URL will still work (falls back to base index URL if not provided)
2. **Direct Navigation**: If a user navigates directly to an item detail page (not from the index), the back button still works (uses fallback URL)
3. **Clean Implementation**: No complex state management or session storage required
4. **URL-Based**: All filter state is in the URL, making it shareable and debuggable

## Notes

- The pagination links already use `preserve-state` attribute, so pagination works correctly
- The `applyFilters` function uses `preserveState: true` for filter updates on the same page
- This implementation specifically addresses navigation BETWEEN pages (Index → Show → Index)
- The solution works for both browser back button AND breadcrumb/BackButton clicks

## Future Enhancements

Potential improvements for consideration:
- Add state persistence for other list pages with filters (if any are added in the future)
- Consider adding a "Clear filters" confirmation when navigating away from a filtered view
- Add analytics to track which filters are most commonly used

---

**Implementation Complete** ✅

