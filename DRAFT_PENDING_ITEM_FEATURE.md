# Draft Auto-Save: Pending Item State Feature

## Overview

Enhanced the draft/auto-save feature in the Transfer Create page to preserve the "pending item" - the item that has been selected in the "Add an item" form but hasn't been added to the cart yet (before the user clicks the "Add" button).

## Problem

Previously, the draft only saved items that were already in the `selectedItems` array. If a user had:
1. Selected an item in the dropdown (`currentItemId`)
2. Entered a quantity (`currentQuantity`)
3. Chosen a transfer type (`currentTransferType`)
4. Set an expected return date if applicable (`currentExpectedReturnAt`)

...but hadn't clicked "Add" yet, this pending selection was lost when they navigated away and returned.

## Solution

Updated the draft save/restore logic to include the pending item state in the draft data.

## Changes Made

### 1. Updated `DraftData` Interface (lines 65-86)

Added a new `pending_item` field to store the pending item state:

```typescript
interface DraftData {
    // ... existing fields ...
    
    // Pending item state (item selected but not yet added)
    pending_item: {
        item_id: number | string | null;
        quantity: number;
        transfer_type: 'permanent' | 'loan';
        expected_return_at: string;
    } | null;
}
```

### 2. Updated `saveDraft()` Function (lines 466-497)

Added logic to save the pending item state if an item is currently selected:

```typescript
const saveDraft = () => {
    // ... existing code ...
    
    const draftData: DraftData = {
        // ... existing fields ...
        
        // Save pending item state (item selected but not yet added)
        pending_item: currentItemId.value ? {
            item_id: currentItemId.value,
            quantity: currentQuantity.value,
            transfer_type: currentTransferType.value,
            expected_return_at: currentExpectedReturnAt.value,
        } : null,
    };
    
    // ... save to localStorage ...
};
```

### 3. Updated `restoreDraft()` Function (lines 601-635)

Added logic to restore the pending item state during Phase 1 of draft restoration:

```typescript
const restoreDraft = (draft: DraftData) => {
    // ... existing restoration code ...
    
    // Restore pending item state (if any)
    if (draft.pending_item) {
        currentItemId.value = draft.pending_item.item_id;
        currentQuantity.value = draft.pending_item.quantity;
        currentTransferType.value = draft.pending_item.transfer_type;
        currentExpectedReturnAt.value = draft.pending_item.expected_return_at;
    }
    
    // ... Phase 2 will happen in watcher ...
};
```

### 4. Updated `clearDraft()` Function (lines 533-552)

Added logic to clear the pending item state when the draft is cleared:

```typescript
const clearDraft = () => {
    // ... remove from localStorage ...
    
    // Clear pending item state
    currentItemId.value = null;
    currentQuantity.value = 1;
    currentTransferType.value = 'permanent';
    currentExpectedReturnAt.value = '';
};
```

### 5. Added Pending Item Watcher (lines 1037-1051)

Added a new watcher to trigger auto-save when pending item fields change:

```typescript
// Watch pending item fields for changes and auto-save
watch(
    () => ({
        item_id: currentItemId.value,
        quantity: currentQuantity.value,
        transfer_type: currentTransferType.value,
        expected_return_at: currentExpectedReturnAt.value,
    }),
    () => {
        // Only auto-save if not currently restoring and no pre-selection
        if (!isRestoringDraft.value && shouldRestoreDraft()) {
            debouncedSaveDraft();
        }
    },
    { deep: true }
);
```

## Expected Behavior

### Scenario 1: Pending Item Saved and Restored
1. User selects an item in the dropdown
2. User enters quantity and selects transfer type
3. User navigates away **before** clicking "Add"
4. Draft is auto-saved with pending item state
5. User returns to Transfer Create page
6. Pending item is restored (dropdown shows selected item, quantity, transfer type)
7. User can click "Add" to add the item to the cart

### Scenario 2: Pending Item Cleared on Submit
1. User has a pending item selected
2. User submits the form successfully
3. Draft is cleared including pending item state
4. User returns to Transfer Create page
5. Form is clean with no pending item

### Scenario 3: Pending Item Cleared Manually
1. User has a pending item selected
2. User clicks "Start Fresh" button
3. Pending item state is cleared
4. Form resets to initial state

## Testing Checklist

- [ ] Select an item in the dropdown without clicking "Add"
- [ ] Navigate away from the page
- [ ] Return to Transfer Create page
- [ ] Verify the item is still selected in the dropdown
- [ ] Verify quantity, transfer type, and return date are restored
- [ ] Click "Add" to verify the item can be added normally
- [ ] Submit the form successfully
- [ ] Return to Transfer Create page
- [ ] Verify pending item state is cleared
- [ ] Test "Start Fresh" button clears pending item
- [ ] Test with both permanent and loan transfer types
- [ ] Test with expected return date for loan transfers

## Files Modified

- `resources/js/Pages/Locations/Transfers/Create.vue`
  - Lines 65-86: Updated `DraftData` interface
  - Lines 466-497: Updated `saveDraft()` function
  - Lines 601-635: Updated `restoreDraft()` function
  - Lines 533-552: Updated `clearDraft()` function
  - Lines 1037-1051: Added pending item watcher

