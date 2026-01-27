# Draft Auto-Save Multiple Items Fix

## Problem Identified

The draft/auto-save feature was only saving and restoring **one item** from the `selectedItems` array instead of all items that were added to the transfer.

### Root Cause: Auto-Save Disabled After Restoration

The issue was caused by the `!draftRestored.value` condition in the auto-save watchers:

```typescript
// BEFORE FIX - Auto-save watchers
watch(selectedItems, () => {
    if (!draftRestored.value && shouldRestoreDraft()) {
        debouncedSaveDraft();
    }
}, { deep: true });
```

**The Problem Flow:**
1. User adds Item A → auto-save works (saves Item A)
2. User navigates away
3. User returns → draft is restored with Item A
4. `draftRestored.value = true` is set **permanently**
5. User adds Item B → auto-save is **BLOCKED** by `!draftRestored.value` condition
6. User navigates away again
7. Only Item A is in the draft (Item B was never saved!)

The `draftRestored` flag was intended to show the UI notification, but it was also being used to prevent auto-save. Once set to `true`, it stayed `true` forever, permanently disabling auto-save for the rest of the session.

## Solution: Separate Flags for Different Purposes

Created two separate flags with distinct purposes:

### 1. `draftRestored` (UI State)
- **Purpose:** Indicates a draft was restored (for showing notification banner)
- **Lifecycle:** Set to `true` after restoration, stays `true` for the session
- **Used for:** UI display logic only

### 2. `isRestoringDraft` (Process State)
- **Purpose:** Indicates restoration is currently in progress
- **Lifecycle:** Set to `true` at start of restoration, set to `false` after completion
- **Used for:** Preventing auto-save during the restoration process only

## Changes Made

### 1. Added New State Variable (line 108)
```typescript
const isRestoringDraft = ref(false); // Indicates restoration is in progress
```

### 2. Updated `restoreDraft()` - Phase 1 (line 589)
```typescript
const restoreDraft = (draft: DraftData) => {
    // Set flag to prevent auto-save during restoration
    isRestoringDraft.value = true;
    
    // ... restore form fields ...
};
```

### 3. Updated `completeDraftRestore()` - Phase 2 (lines 625-629)
```typescript
const completeDraftRestore = (draft: DraftData) => {
    // ... restore items ...
    
    draftRestored.value = true; // For UI notification
    
    // Re-enable auto-save after restoration is complete
    nextTick(() => {
        isRestoringDraft.value = false; // Auto-save now works again!
    });
};
```

### 4. Updated Auto-Save Watchers (lines 987, 999)
```typescript
// AFTER FIX - Auto-save watchers
watch(selectedItems, () => {
    if (!isRestoringDraft.value && shouldRestoreDraft()) {
        debouncedSaveDraft(); // Now works after restoration!
    }
}, { deep: true });
```

### 5. Added Import (line 13)
```typescript
import { ref, watch, computed, onMounted, nextTick } from 'vue';
```

## Expected Behavior After Fix

✅ **Initial Save:** User adds multiple items → all items are saved to draft  
✅ **Restoration:** User returns → all items are restored correctly  
✅ **Post-Restoration Save:** User adds more items → all items (old + new) are saved  
✅ **No Infinite Loops:** Auto-save is disabled only during restoration, not after  
✅ **UI Notification:** Draft notification banner still shows correctly

## Testing Checklist

- [ ] Add 3 items to a transfer (Item A, B, C)
- [ ] Verify draft saves (check localStorage or wait for "Draft saved" indicator)
- [ ] Navigate away from the page
- [ ] Return to Transfer Create page
- [ ] Verify all 3 items are restored
- [ ] Add 2 more items (Item D, E)
- [ ] Verify draft saves again
- [ ] Navigate away and return
- [ ] Verify all 5 items (A, B, C, D, E) are restored
- [ ] Modify quantities of existing items
- [ ] Verify changes are saved
- [ ] Test with both outgoing and incoming transfers

## Files Modified

- `resources/js/Pages/Locations/Transfers/Create.vue`
  - Line 13: Added `nextTick` import
  - Line 108: Added `isRestoringDraft` state variable
  - Line 589: Set `isRestoringDraft = true` at start of restoration
  - Lines 625-629: Reset `isRestoringDraft = false` after restoration completes
  - Lines 987, 999: Changed condition from `!draftRestored` to `!isRestoringDraft`

