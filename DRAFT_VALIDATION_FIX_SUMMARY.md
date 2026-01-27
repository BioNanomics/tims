# Draft Validation Fix Summary

## Problem Identified

The draft/auto-save feature in the Transfer Create page was incorrectly reporting that previously selected items were "no longer available" even when those items still existed with sufficient quantity.

### Root Cause: Race Condition

The issue was a **race condition** in the draft restoration logic:

1. When `restoreDraft()` was called, it would:
   - Set `selectedLocationId.value = draft.selected_location_id` (line 587)
   - Set `form.direction = draft.direction` (line 589)
   - Set `form.other_location_id = draft.other_location_id` (line 591)
   - **Immediately** call `validateDraftItems(draft.selectedItems)` (line 596)

2. The problem:
   - Setting `selectedLocationId` and `form.direction` triggers a watcher (line 653)
   - This watcher **asynchronously** fetches/updates `availableItems`
   - But `validateDraftItems()` runs **immediately**, before the watcher completes
   - So validation runs against the **old/wrong** items from the previous location
   - Valid items are marked as "unavailable" because they don't exist in the wrong location's items

## Solution: Two-Phase Draft Restoration

Split draft restoration into two phases to ensure items are validated against the correct location's inventory:

### Phase 1: Restore Form Metadata
- Restore location, direction, other_location_id, notes, charge_applied
- This triggers the watcher to load the correct items for the selected location
- Set `pendingDraftRestore` flag to indicate Phase 2 is needed

### Phase 2: Restore Selected Items (After Items Load)
- Wait for `availableItems` to be updated with the correct items
- Then validate and restore the selected items
- Show validation warnings if needed
- Clear the `pendingDraftRestore` flag

## Changes Made

### 1. Added State Variable (line 111)
```typescript
const pendingDraftRestore = ref<DraftData | null>(null); // Track draft waiting for items to load
```

### 2. Split `restoreDraft()` into Two Functions (lines 585-621)

**`restoreDraft()` - Phase 1:**
- Stores draft in `pendingDraftRestore`
- Restores form metadata only
- Triggers item loading via watchers

**`completeDraftRestore()` - Phase 2:**
- Validates items against correct `availableItems`
- Restores selected items
- Shows validation warnings
- Clears `pendingDraftRestore` flag

### 3. Added Watcher for Phase 2 (lines 735-751)
```typescript
watch(availableItems, (newItems) => {
    if (pendingDraftRestore.value) {
        const draft = pendingDraftRestore.value;
        
        // For outgoing: wait for items to be loaded
        // For incoming: wait for items from other location
        const shouldComplete = draft.direction === 'outgoing' 
            ? newItems.length > 0 
            : (draft.other_location_id ? newItems.length > 0 : true);
        
        if (shouldComplete) {
            completeDraftRestore(draft);
        }
    }
}, { immediate: false });
```

### 4. Simplified `onMounted()` (lines 1001-1011)
- Removed complex nested watcher
- Simply calls `restoreDraft()` to start Phase 1
- Phase 2 is handled by the `availableItems` watcher

## Expected Behavior After Fix

✅ Draft restoration now waits for the correct items to load before validation
✅ Items are validated against the correct location's inventory
✅ Items are only marked as "unavailable" if they truly don't exist or have insufficient quantity
✅ No false positives for items that are still available

## Testing Checklist

- [ ] Save a draft with outgoing transfer and items
- [ ] Navigate away and return
- [ ] Verify items are restored without false "unavailable" warnings
- [ ] Save a draft with incoming transfer and items
- [ ] Navigate away and return
- [ ] Verify items are restored correctly
- [ ] Test with items that truly are no longer available
- [ ] Verify those items ARE flagged correctly
- [ ] Test with items that have reduced quantity
- [ ] Verify quantity is adjusted correctly

## Files Modified

- `resources/js/Pages/Locations/Transfers/Create.vue`
  - Line 111: Added `pendingDraftRestore` state variable
  - Lines 585-621: Split restoration into two phases
  - Lines 735-751: Added watcher for Phase 2 completion
  - Lines 1001-1011: Simplified `onMounted()` hook

