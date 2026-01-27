# Test Coverage Summary

## Overview

This document summarizes the test coverage for the new shopping cart, transfer draft/auto-save, and clear form functionality.

## Frontend Unit Tests (Vitest)

### 1. Shopping Cart Tests (`resources/js/Utils/cartUtils.test.ts`)

**File Under Test:** `resources/js/Utils/cartUtils.ts`

**Test Coverage:**
- ✅ Storage key generation
- ✅ Load cart from localStorage (valid data, expired data, missing data, corrupted data)
- ✅ Save cart to localStorage
- ✅ Clear cart from localStorage
- ✅ Add items to cart (new items, updating existing items)
- ✅ Remove items from cart
- ✅ Update item quantities (including removal when quantity <= 0)
- ✅ Cart expiration logic (24-hour TTL)
- ✅ Calculate total item count

**Total Tests:** 25+ assertions

### 2. Transfer Draft Tests (`resources/js/Utils/transferDraftUtils.test.ts`)

**File Under Test:** `resources/js/Utils/transferDraftUtils.ts`

**Test Coverage:**
- ✅ Storage key generation
- ✅ Load draft from localStorage (valid data, expired data, missing data, corrupted data)
- ✅ Save draft to localStorage (single item, multiple items, with pending item)
- ✅ Clear draft from localStorage
- ✅ Draft expiration logic (24-hour TTL)
- ✅ Validate draft items against available inventory
  - Items that no longer exist
  - Items with insufficient quantity
  - Items at exact available quantity
  - Mixed valid and invalid items
- ✅ Pending item state detection

**Total Tests:** 30+ assertions

## What's Covered by Unit Tests

### Shopping Cart
- ✅ localStorage persistence with 24-hour expiration
- ✅ Adding/removing/updating items
- ✅ Quantity management
- ✅ Cart expiration and cleanup
- ✅ Error handling for corrupted data

### Transfer Draft/Auto-save
- ✅ Draft save/restore with 24-hour expiration
- ✅ Multiple items persistence
- ✅ Pending item state caching
- ✅ Item validation against current inventory
- ✅ Handling of removed or quantity-adjusted items
- ✅ Error handling for corrupted data

### Clear Form
- ✅ Draft removal from localStorage
- ✅ Form state reset logic (tested via utility functions)

## What Requires E2E Testing (Playwright)

### Shopping Cart UI
- [ ] Cart icon displays correct item count
- [ ] Adding items from browse page updates cart
- [ ] Cart drawer opens/closes correctly
- [ ] Inline quantity adjusters (+/-) work correctly
- [ ] Items are removed when quantity reaches 0
- [ ] Cart persists across page navigation
- [ ] Cart transfers to Transfer Create page
- [ ] Toast notifications appear for cart actions

### Transfer Draft/Auto-save UI
- [ ] Draft notification banner appears on page load
- [ ] Auto-save indicator shows "Saving..." and "Saved"
- [ ] Draft restores all form fields correctly
- [ ] Draft restores all selected items
- [ ] Draft restores pending item state
- [ ] Validation warnings appear for unavailable items
- [ ] Auto-save triggers on form changes (debounced)
- [ ] Draft expires after 24 hours

### Clear Form UI
- [ ] "Clear Form" button appears when draft exists
- [ ] Clicking "Clear Form" resets all form fields
- [ ] Clicking "Clear Form" clears selected items
- [ ] Clicking "Clear Form" clears pending item
- [ ] Clicking "Clear Form" removes draft notification
- [ ] Form returns to initial state after clear

## Running the Tests

### Frontend Unit Tests
```bash
# Run all frontend tests
npm run test

# Run in watch mode
npm run test:watch

# Run specific test file
npm run test -- cartUtils.test.ts
npm run test -- transferDraftUtils.test.ts
```

### Backend Tests
```bash
# Run all backend tests
./vendor/bin/sail test

# Run specific test suite
./vendor/bin/sail test --testsuite=Feature
./vendor/bin/sail test --testsuite=Unit
```

### E2E Tests (Playwright)
```bash
# Run all E2E tests
npm run test:e2e

# Run specific test file
npm run test:e2e -- tests/playwright/shopping-cart.spec.ts
```

## Test Files Created

1. `resources/js/Utils/cartUtils.ts` - Shopping cart utility functions
2. `resources/js/Utils/cartUtils.test.ts` - Shopping cart unit tests
3. `resources/js/Utils/transferDraftUtils.ts` - Transfer draft utility functions
4. `resources/js/Utils/transferDraftUtils.test.ts` - Transfer draft unit tests

## Next Steps

1. ✅ Run frontend unit tests to ensure they pass
2. ⏳ Create E2E tests for UI interactions (if needed)
3. ⏳ Update existing components to use new utility functions (optional refactoring)
4. ⏳ Add integration tests for cart + transfer workflow

## Notes

- All utility functions are pure and testable without DOM dependencies
- localStorage is mocked by Vitest's jsdom environment
- Tests cover both happy paths and error cases
- 24-hour TTL is consistent across cart and draft features
- Validation logic ensures data integrity when restoring drafts

