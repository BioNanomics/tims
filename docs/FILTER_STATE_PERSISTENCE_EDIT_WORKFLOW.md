# Filter State Persistence - Edit Workflow Extension

**Date**: 2026-01-17
**Status**: ✅ Complete
**Persona**: Laravel Product Owner

---

## Overview

Extended the filter state persistence pattern to include the item edit workflow. Users can now apply filters on the Items Index page, navigate through Show → Edit pages, save changes, and return to the Index page with all filters intact.

## Problem Statement

Previously, when users:
1. Applied filters on the Items Index page (search, categories, vendors, etc.)
2. Clicked on an item to view its details
3. Clicked "Edit" to modify the item
4. Made changes and clicked "Update Item"

The user was redirected back to the Items Index page, but **all previously applied filters were lost**, forcing them to re-apply their search criteria.

### Previous Behavior
- Index (with filters) → Show → Edit → **Update** → Index (filters lost ❌)

### New Behavior
- Index (with filters) → Show → Edit → **Update** → Index (filters preserved ✅)

## Solution

Extended the existing `returnUrl` pattern from the Show page to also work through the Edit workflow. The returnUrl now flows through the entire navigation chain: Index → Show → Edit → back to Index.

## Technical Implementation

### Files Modified

#### 1. `resources/js/Pages/Locations/Items/Show.vue`

**Edit Button Links Updated** (Lines 336, 342):
```vue
<!-- Desktop Edit button -->
<Link :href="route('locations.items.edit', { location: location.id, item: item.id, returnUrl: returnUrl })">
    <PrimaryButton class="min-h-[44px]">Edit</PrimaryButton>
</Link>

<!-- Mobile Edit button -->
<Link :href="route('locations.items.edit', { location: location.id, item: item.id, returnUrl: returnUrl })" class="w-full">
    <PrimaryButton class="w-full justify-center min-h-[44px]">Edit Item</PrimaryButton>
</Link>
```

**What Changed**: The Edit button now passes the `returnUrl` prop (which contains the filtered Index URL) to the Edit page.

#### 2. `app/Http/Controllers/ItemController.php`

**edit() Method Signature** (Line 767):
```php
public function edit(Request $request, Location $location, Item $item): Response
```

**returnUrl Prop Added** (Line 805):
```php
return Inertia::render('Locations/Items/Edit', [
    // ... other props
    'returnUrl' => $request->query('returnUrl', route('locations.items.show', [$location->id, $item->id])),
]);
```

**update() Method Redirect** (Lines 905-909):
```php
// Get returnUrl from request, fallback to show page
$returnUrl = $request->query('returnUrl', route('locations.items.show', [$location, $item]));

return redirect($returnUrl)
    ->with('success', 'Item updated successfully.');
```

**What Changed**: 
- The `edit()` method now accepts `Request $request` to access the `returnUrl` query parameter
- The `returnUrl` is passed to the Edit view with a fallback to the Show page
- The `update()` method redirects to the `returnUrl` instead of always going to the Show page

#### 3. `resources/js/Pages/Locations/Items/Edit.vue`

**Props Definition** (Lines 75-85):
```typescript
const props = defineProps<{
    // ... other props
    returnUrl: string;
}>();
```

**Form Submission** (Lines 242-244):
```typescript
const submit = () => {
    form.patch(route('locations.items.update', [props.location.id, props.item.id]) + `?returnUrl=${encodeURIComponent(props.returnUrl)}`);
};
```

**BackButton** (Line 259):
```vue
<BackButton :href="returnUrl" aria-label="Back to item details" />
```

**Cancel Button** (Line 440):
```vue
<Link :href="returnUrl">
    <SecondaryButton type="button">Cancel</SecondaryButton>
</Link>
```

**What Changed**:
- Added `returnUrl` to the props interface
- The form submission now includes the `returnUrl` as a query parameter
- The BackButton and Cancel button now use `returnUrl` instead of hardcoded Show page route

### How It Works

1. **Index → Show**: User navigates from filtered Index to Show page, passing `returnUrl` with all filter parameters
2. **Show → Edit**: User clicks Edit button, which passes the same `returnUrl` to the Edit page
3. **Edit Page**: The Edit page receives and stores the `returnUrl` prop
4. **Form Submission**: When user clicks "Update Item", the form includes `returnUrl` as a query parameter
5. **Backend Redirect**: The controller's `update()` method redirects to the `returnUrl` instead of the Show page
6. **Back to Index**: User returns to the Index page with all filters intact

### Backward Compatibility

The implementation maintains full backward compatibility:
- **Direct Edit Navigation**: If a user navigates directly to an edit page (not from Show), the `returnUrl` defaults to the Show page
- **Missing returnUrl**: If `returnUrl` is not provided, the system falls back to the Show page route
- **Cancel/Back Buttons**: Both navigate to the `returnUrl`, providing consistent behavior

## User Experience Improvements

### Complete Workflow Example

**Before**:
1. User applies filters: "Category: Lab Equipment, Vendor: Fisher Scientific, Low Stock Only"
2. User clicks on "Centrifuge" item → Show page
3. User clicks "Edit" → Edit page
4. User updates quantity and clicks "Update Item"
5. User is redirected to Index page → ❌ **All filters lost**

**After**:
1. User applies filters: "Category: Lab Equipment, Vendor: Fisher Scientific, Low Stock Only"
2. User clicks on "Centrifuge" item → Show page
3. User clicks "Edit" → Edit page
4. User updates quantity and clicks "Update Item"
5. User is redirected to Index page → ✅ **All filters preserved**

### Navigation Options

All navigation paths now preserve filters:
- ✅ Update Item button → Returns to filtered Index
- ✅ Cancel button → Returns to filtered Index (or Show if that was the source)
- ✅ Back button (breadcrumb) → Returns to filtered Index (or Show if that was the source)
- ✅ Browser back button → Works as expected (browser history)

## Testing Recommendations

### Manual Testing Steps
1. Navigate to Items Index page for any location
2. Apply multiple filters (search, category, vendor, storage location, etc.)
3. Click on any item in the list → Verify Show page loads
4. Click "Edit" button → Verify Edit page loads
5. Make changes to the item (e.g., update quantity, add vendor)
6. Click "Update Item" → Verify redirect to Index page
7. **Verify all filters are still applied**
8. Verify filter panel state is preserved
9. Verify active filter chips are displayed correctly

### Edge Cases to Test
- Direct navigation to Edit page (URL bookmark) → Should redirect to Show page after update
- Cancel button on Edit page → Should return to appropriate page with filters
- Browser back button from Edit page → Should work correctly
- Delete item from Edit page → Should handle appropriately

## Related Documentation

- **Original Implementation**: `FILTER_STATE_PERSISTENCE_IMPLEMENTATION.md` (Show page returnUrl pattern)
- **Filter Infrastructure**: `resources/js/Pages/Locations/Items/Index.vue` (lines 103-223)

---

**Implementation Complete** ✅

