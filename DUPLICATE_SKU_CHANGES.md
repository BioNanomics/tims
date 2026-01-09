# Duplicate SKU Support - Implementation Summary

## Overview
Modified the TIMS inventory system to allow duplicate SKUs within a single location. Multiple items in the same location can now share the same SKU, while the system maintains the ability to find and work with all matching items through search functionality.

## Changes Made

### 1. Database Migration
**File:** `database/migrations/2026_01_09_170244_remove_unique_sku_constraint_from_items_table.php`

- Removed the unique constraint `items_location_sku_deleted_unique` that prevented duplicate SKUs within a location
- Added a regular index on the `sku` column for search performance
- Migration can be rolled back to restore the unique constraint if needed

### 2. Controller Validation Updates
**File:** `app/Http/Controllers/ItemController.php`

**Changes in `store()` method (lines 603-623):**
- Removed the custom validation closure that checked for duplicate SKUs in the location
- Simplified SKU validation to just: `'sku' => 'nullable|string|max:255'`

**Changes in `update()` method (lines 793-813):**
- Removed the custom validation closure that checked for duplicate SKUs in the location
- Simplified SKU validation to just: `'sku' => 'nullable|string|max:255'`

### 3. Import Service Updates
**File:** `app/Services/ItemImportService.php`

**Changes in `validateConstraints()` method (lines 617-644):**
- Removed validation that checked if SKU already exists in the database for the location
- Kept validation for duplicate SKUs within the same import file
- Updated method documentation to reflect the change

### 4. Barcode Scanning Behavior
**File:** `resources/js/Components/GlobalItemSearch.vue`

**Changes in `handleEnterKey()` function (lines 102-129):**
- Removed the `findExactSkuMatch()` function that auto-navigated to a single SKU match
- Now only auto-navigates if there's exactly one total result
- Shows all results when multiple items share the same SKU

**Changes in `handleBarcodeScan()` function (lines 162-191):**
- Removed auto-navigation for exact SKU matches
- Now only auto-navigates if there's exactly one total result
- Shows all matching items when multiple items share the same SKU
- Added comment explaining the behavior

### 5. Search Functionality
**Files:** `app/Http/Controllers/GlobalItemSearchController.php` and `app/Http/Controllers/ItemController.php`

- No changes needed - search already returns all matching items using `LIKE` queries
- Both global search and location-specific search return up to 20 results
- All items matching a SKU are included in results

### 6. UI Components
**Files:** `resources/js/Components/SearchableSelect.vue` and `resources/js/Components/GlobalItemSearch.vue`

- No changes needed - components already display sufficient information to distinguish items:
  - Item name
  - SKU
  - Location name (in global search)
  - Vendor item numbers
  - Price
  - Available quantity
  
These fields allow users to differentiate between items with the same SKU.

### 7. Test Updates
**File:** `tests/Feature/ItemTest.php`

Updated tests to reflect new behavior:
- `test_can_create_item_with_duplicate_sku_in_same_location()` - Now expects success instead of error
- `test_can_create_items_with_same_sku_different_case()` - Now expects success instead of error
- `test_can_update_item_to_use_another_items_sku()` - Now expects success instead of error
- `test_search_returns_all_items_with_same_sku()` - New test to verify search returns all matches

**File:** `tests/Unit/ItemImportServiceTest.php`

Updated tests to reflect new behavior:
- `test_allows_sku_matching_existing_database_items()` - Now expects both rows to be valid
- `test_allows_sku_matching_existing_items_case_insensitive()` - Now expects success instead of error

## Behavior Changes

### Before
- SKUs were unique within a location (case-insensitive)
- Attempting to create/update an item with an existing SKU in the same location would fail
- Barcode scanning would auto-navigate to the single item with matching SKU
- Import would reject rows with SKUs that already exist in the location

### After
- Multiple items within the same location can share the same SKU
- Creating/updating items with duplicate SKUs is allowed
- Barcode scanning shows all items with matching SKU (unless only one result total)
- Import allows SKUs that already exist in the location
- Import still rejects duplicate SKUs within the same import file
- Search returns all items matching a SKU
- UI displays enough information (name, location, quantity, etc.) to distinguish between items

## Migration Instructions

1. Run the migration: `php artisan migrate`
2. The unique constraint will be removed and replaced with a regular index
3. To rollback: `php artisan migrate:rollback` (Note: rollback will fail if duplicate SKUs exist)

## Testing

Unit tests for import service validation are passing. Feature tests require proper test environment configuration (encryption key).

To test manually:
1. Create an item with SKU "TEST-001" in a location
2. Create another item with SKU "TEST-001" in the same location - should succeed
3. Search for "TEST-001" - should return both items
4. Scan barcode "TEST-001" - should show both items for selection

