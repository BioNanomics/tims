# Inline Vendor Creation Feature - Implementation Plan

## Overview

Add the ability to create a new vendor inline when adding a supplier to an item, without leaving the item create/edit form.

## Current State Analysis

### Components Involved

1. **Item Create Form**: `resources/js/Pages/Locations/Items/Create.vue`
   - Contains vendor dropdown in a supplier association section
   - Uses `props.vendors` (array of `Vendor` objects with `id`, `name`, `is_global`)
   - Dropdown shows vendors grouped by "Global" and "Local"
   - Uses `getAvailableVendors(index)` to filter already-selected vendors

2. **Item Edit Form**: `resources/js/Pages/Locations/Items/Edit.vue`
   - Same vendor dropdown structure as Create form
   - Both forms share identical vendor selection UI

3. **Vendor Store Endpoint**: `VendorController::store` at `POST /vendors`
   - Validates using `Vendor::validationRules()`
   - Handles duplicate detection (case-insensitive)
   - Supports both global vendor requests and local vendor creation
   - Required field: `name` only
   - Optional: `customer_service_email`, `customer_service_phone`, `website`

4. **Existing Modal Component**: `resources/js/Components/Modal.vue`
   - Reusable modal with size options (`sm`, `md`, `lg`, `xl`, `2xl`)
   - Supports `show`, `closeable` props and `close` event

### Vendor Validation Rules (from `Vendor::validationRules()`)
- `name`: required, string, max 255
- `website`: nullable, url, max 255
- `customer_service_email`: nullable, email with TLD validation
- `customer_service_phone`: nullable, phone number format (10-15 digits)
- `is_global`: required, boolean
- `location_id`: nullable, required if not global

## Implementation Plan

### Step 1: Create a Dedicated API Endpoint for Inline Vendor Creation

**File:** `app/Http/Controllers/VendorController.php`

Add a new method `storeQuick` that:
- Accepts JSON request
- Returns JSON response with created vendor data
- Simplified flow for local vendor creation (no global request option for inline)
- Returns validation errors as JSON

**Route:** Add to `routes/web.php`:
```php
Route::post('/locations/{location}/vendors/quick', [VendorController::class, 'storeQuick'])
    ->name('locations.vendors.store-quick');
```

### Step 2: Create a Reusable CreateVendorModal Component

**File:** `resources/js/Components/CreateVendorModal.vue`

A modal component that:
- Takes `show` (boolean), `locationId` (number), and emits `close`, `vendor-created`
- Contains form fields: Name (required), Website, Customer Service Email, Customer Service Phone
- Uses axios to POST to the quick endpoint
- Displays validation errors inline
- On success, emits the newly created vendor object
- Simple, focused form (no global vendor request option - creates local vendor only)

### Step 3: Create VendorSelectWithCreate Component

**File:** `resources/js/Components/VendorSelectWithCreate.vue`

A wrapper component that:
- Wraps the existing vendor `<select>` dropdown
- Adds a "+ Create New Vendor" option at the end
- When selected, opens the CreateVendorModal
- On vendor creation, adds the new vendor to local list and selects it
- Props: `modelValue`, `vendors`, `locationId`, `disabled`, `required`
- Emits: `update:modelValue`, `vendor-created`

### Step 4: Update Item Create/Edit Forms

**Files:**
- `resources/js/Pages/Locations/Items/Create.vue`
- `resources/js/Pages/Locations/Items/Edit.vue`

Changes:
1. Import the new `VendorSelectWithCreate` component
2. Replace the `<select>` dropdown with `<VendorSelectWithCreate>`
3. Add reactive `localVendors` ref initialized from `props.vendors`
4. Handle `@vendor-created` event to add new vendor to `localVendors`
5. Update `getAvailableVendors()` to use `localVendors` instead of `props.vendors`

### Step 5: Handle Edge Cases

1. **Duplicate vendor detection**: The API endpoint will check for duplicates
2. **Permission checks**: Use `Gate::authorize('createVendor', $location)`
3. **Form processing state**: Disable modal while submitting
4. **Error handling**: Display server validation errors in modal

---

## Questions Before Implementation

1. **Global Vendor Option**: Should the inline creation allow requesting global vendor status, or should it create local vendors only?
   allow requesting global vendor status

2. **Minimum Fields**: The current implementation plan only shows Name as required. Should we enforce Website as well for inline creation?
   Keep only Name required, matching the existing vendor creation behavior.

3. **Auto-fill from dropdown**: If user types in dropdown search and no match found, should we pre-fill the vendor name in the modal?
   Out of scope for initial implementation - the current dropdown is a basic HTML select without search.

4. **Success notification**: Should we show a toast/flash message on successful vendor creation?
   A brief success state in the modal before closing, then the dropdown shows the new vendor selected.

---

## Testing Plan

### Unit Tests (Backend)

1. **VendorController::storeQuick**
   - Test successful local vendor creation returns JSON with vendor data
   - Test validation errors return 422 with error details
   - Test duplicate vendor name returns appropriate error
   - Test unauthorized user cannot create vendor
   - Test missing required field (name) returns validation error

### Feature/Integration Tests (Backend)

1. Create vendor via quick endpoint with valid data
2. Create vendor with duplicate name at same location
3. Create vendor without authentication (should fail)
4. Create vendor at location without permission (should fail)

### E2E Tests (Playwright)

1. **Create Item with New Vendor**
   - Navigate to item create page
   - Click "Add Vendor" button
   - In vendor dropdown, select "+ Create New Vendor"
   - Verify modal appears
   - Fill in vendor name
   - Submit modal
   - Verify modal closes and new vendor is selected
   - Complete item creation
   - Verify item is created with the new vendor

2. **Edit Item - Add New Vendor**
   - Navigate to item edit page
   - Click "Add Vendor" button
   - Create vendor via modal
   - Verify new vendor is selected
   - Save changes
   - Verify vendor association persisted

3. **Validation Error in Modal**
   - Open create vendor modal
   - Submit with empty name
   - Verify error message appears
   - Fill valid name
   - Submit successfully

4. **Duplicate Vendor Error**
   - Create a vendor named "Test Vendor"
   - Try to create another vendor named "Test Vendor" via modal
   - Verify duplicate error appears

5. **Cancel Modal**
   - Open create vendor modal
   - Fill in some data
   - Cancel modal (click outside or press Escape)
   - Verify modal closes
   - Verify dropdown still shows previous selection

---

## File Changes Summary

| File | Change Type | Description |
|------|-------------|-------------|
| `app/Http/Controllers/VendorController.php` | Modify | Add `storeQuick()` method |
| `routes/web.php` | Modify | Add quick vendor creation route |
| `resources/js/Components/CreateVendorModal.vue` | New | Modal form for vendor creation |
| `resources/js/Components/VendorSelectWithCreate.vue` | New | Dropdown with inline create option |
| `resources/js/Pages/Locations/Items/Create.vue` | Modify | Use new vendor select component |
| `resources/js/Pages/Locations/Items/Edit.vue` | Modify | Use new vendor select component |
| `tests/Feature/VendorQuickCreateTest.php` | New | Backend tests for quick create |
| `tests/playwright/inline-vendor-creation.spec.ts` | New | E2E tests |

---

## Implementation Order

1. Backend: Add `storeQuick` method and route
2. Frontend: Create `CreateVendorModal.vue`
3. Frontend: Create `VendorSelectWithCreate.vue`
4. Frontend: Update `Items/Create.vue`
5. Frontend: Update `Items/Edit.vue`
6. Testing: Add backend tests
7. Testing: Add E2E tests

---

## Approval Checklist

- [ ] Implementation approach approved
- [ ] Questions answered
- [ ] Testing plan approved
- [ ] Ready to begin development

