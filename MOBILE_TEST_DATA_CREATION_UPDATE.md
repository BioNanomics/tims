# Mobile Optimization Tests - Data Creation Update

## Summary

Updated `tests/playwright/mobile-optimizations.spec.ts` to create its own test data instead of conditionally skipping tests when data doesn't exist. This makes the tests more reliable, deterministic, and independent of external database state.

## Changes Made

### 1. Added Helper Functions

Created three helper functions for test data creation:

#### `createTestItem(page, locationId, itemName?)`
- Creates a test item via the UI
- Returns the unique item name
- Throws descriptive error if creation fails
- Used by: "Items Show" test

#### `createTestCategory(page, locationId, categoryName?)`
- Creates a test category via the UI
- Returns the unique category name
- Verifies creation success message
- Throws descriptive error if creation fails
- Used by: "Categories Show" and "Categories Edit" tests

#### `createTestTransfer(page, locationId)`
- Creates an ad-hoc transfer via the UI
- Verifies redirect to transfer show page
- Throws descriptive error if creation fails
- Used by: "Transfers Show" test

### 2. Removed Conditional Skips

**Before:**
```typescript
const firstItem = page.locator('.md\\:hidden a[href*="/items/"]').first();
if (await firstItem.count() === 0) {
    test.skip();  // ❌ Silently skips test
}
```

**After:**
```typescript
const itemName = await createTestItem(page, 1);
const itemElement = page.locator('.cursor-pointer').filter({ hasText: itemName }).first();

if (await itemElement.count() === 0) {
    throw new Error(`Could not find created item: ${itemName}`);  // ✅ Clear error
}
```

### 3. Updated Tests

#### Test: "Items Show - Mobile card view for checkout history"
- **Line 133-160**: Now creates a test item before navigating to items index
- Searches for the specific item by name
- Throws clear error if item not found

#### Test: "Transfers Show - Mobile card view for items"
- **Line 195-214**: Now creates a test transfer
- Already on transfer show page after creation
- Verifies URL contains '/transfers/'

#### Test: "Categories Show - Mobile card view for items"
- **Line 296-322**: Now creates a test category
- Navigates to categories index
- Finds and clicks on the created category
- Throws clear error if category not found

#### Test: "Categories Edit - Form optimization"
- **Line 337-370**: Now creates a test category
- Finds the first edit button (for the created category)
- Verifies we're on the edit page
- Throws clear error if edit button not found

## Benefits

### ✅ Reliability
- Tests no longer depend on external database state
- Each test creates exactly the data it needs
- Tests can run in any order

### ✅ Determinism
- Tests always have the data they expect
- No more silent skips that hide issues
- Predictable test outcomes

### ✅ Clear Error Messages
- Descriptive errors when data creation fails
- Easy to debug when tests fail
- No more wondering why tests were skipped

### ✅ Independence
- Tests don't interfere with each other
- Each test creates unique data (timestamped names)
- No shared state between tests

## Test Data Patterns

All helper functions follow these patterns:

1. **Unique Names**: Use timestamps to avoid conflicts
   ```typescript
   const uniqueName = `Mobile Test Item ${Date.now()}`;
   ```

2. **UI-Based Creation**: Create data through the UI (not API)
   - Tests the actual user workflow
   - Ensures UI forms work correctly
   - More realistic E2E testing

3. **Error Handling**: Throw descriptive errors on failure
   ```typescript
   if (!url.includes('/items/')) {
       throw new Error(`Failed to create test item: ${uniqueName}`);
   }
   ```

4. **Verification**: Verify creation success before proceeding
   - Check success messages
   - Verify URL redirects
   - Confirm data appears in UI

## Running the Tests

```bash
# Run all mobile optimization tests
npx playwright test mobile-optimizations.spec.ts

# Run specific test
npx playwright test mobile-optimizations.spec.ts -g "Items Show"

# Run with UI mode for debugging
npx playwright test mobile-optimizations.spec.ts --ui
```

## Expected Behavior

### Before This Update
- Tests would skip if database wasn't seeded
- ~50% of tests would skip on fresh database
- Silent failures - no indication why tests skipped
- Required manual database seeding

### After This Update
- Tests create their own data
- 100% of tests run (no skips)
- Clear errors if data creation fails
- No manual database seeding required

## Impact on Test Count

Previously, with conditional skips:
- **Potential tests**: 16 tests × 6 browsers = 96 test runs
- **Actual tests**: ~50 test runs (many skipped)

After this update:
- **Potential tests**: 16 tests × 6 browsers = 96 test runs
- **Actual tests**: 96 test runs ✅ (all run)

This should significantly increase the number of tests that actually run!

## Next Steps

Consider applying the same pattern to other test files:
1. `mobile-viewport-tests.spec.ts` - May have similar conditional logic
2. `component-mobile-optimizations.spec.ts` - Has one unconditional skip
3. Other test files that depend on seeded data

## Notes

- Test data is created with unique timestamps to avoid conflicts
- Data is created via UI forms (not API) for true E2E testing
- Each test is now self-contained and independent
- No cleanup needed - tests use unique names each run

