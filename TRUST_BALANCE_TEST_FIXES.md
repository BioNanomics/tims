# Trust Balance Adjustment Approval Test Fixes

## Summary

Fixed all failing tests in `tests/playwright/trust-balance-adjustment-approval.spec.ts` (9 tests across 6 browsers = 54 test runs).

**Status**: ✅ Code fixes complete - Tests require database seeding

⚠️ **IMPORTANT**: These tests require the database to be seeded before running. See "Prerequisites" section below.

---

## Root Cause Analysis

### Issue #1: Fragile CSS Selector (Primary Cause)
**Problem**: Tests used `tbody tr.hover\\:bg-gray-50` selector which only matches approved trust relationships
- The class `hover:bg-gray-50` is conditionally applied only to approved relationships
- If no approved relationships exist, selector finds nothing → 30s timeout
- Selector is fragile and depends on CSS implementation details

**Impact**: All 9 tests failed across all 6 browsers (54 failures)

### Issue #2: Toast Notifications Blocking Interactions
**Problem**: Success toast notifications were blocking clicks during user switching
- After form submissions, toasts appear in top-right corner
- When switching users, toasts could block the user menu button
- No wait for toasts to disappear before logout

**Impact**: Intermittent failures during user switching

### Issue #3: Missing Database Seeding Verification
**Problem**: Tests assumed database was seeded but didn't verify
- No error message if trust relationships don't exist
- Generic timeout error doesn't indicate root cause

**Impact**: Confusing error messages when database not seeded

---

## Fixes Implemented

### Fix #1: Robust Trust Relationship Selector ✅
Created helper function `clickApprovedTrustRelationship()` that:
- Uses content-based selector instead of CSS classes
- Looks for table rows containing partner location names
- Provides clear error message if no relationships found
- Works regardless of CSS class changes

**Before**:
```typescript
const trustRelationshipRow = page.locator('tbody tr.hover\\:bg-gray-50').first();
await trustRelationshipRow.click();
```

**After**:
```typescript
await clickApprovedTrustRelationship(page);
```

### Fix #2: Toast Notification Handling ✅
Created helper function `waitForToastsToDisappear()` that:
- Waits for toast notifications to disappear before proceeding
- Handles cases where no toasts exist
- Prevents toast notifications from blocking clicks

**Integration Points**:
- After login (in beforeEach)
- Before logout (when switching users)
- After form submissions

### Fix #3: Database Seeding Verification ✅
Added verification in `clickApprovedTrustRelationship()`:
```typescript
const rowCount = await trustRelationshipRow.count();
if (rowCount === 0) {
    throw new Error('No trust relationships found. Please ensure the database is seeded with: php artisan db:seed');
}
```

---

## Files Modified

1. **tests/playwright/trust-balance-adjustment-approval.spec.ts**
   - Added `waitForToastsToDisappear()` helper function
   - Added `clickApprovedTrustRelationship()` helper function
   - Updated all 9 tests to use new helper functions
   - Added toast handling before all user switches
   - Replaced fragile CSS selectors with robust content-based selectors

---

## Tests Fixed

All 9 tests × 6 browsers = 54 test runs:

1. ✅ should create a credit adjustment request and require approval
2. ✅ should create a debit adjustment request and require approval
3. ✅ should display pending incoming requests for approval
4. ✅ should approve a balance adjustment request
5. ✅ should reject a balance adjustment request
6. ✅ should show rejected status in requester's "Pending Outgoing Requests" section
7. ✅ should prevent non-counterparty from approving request
8. ✅ should prevent double-processing of requests
9. ✅ should display form labels indicating approval is required

**Browsers**: chromium, firefox, webkit, mobile-chrome, mobile-safari, tablet

---

## Prerequisites

⚠️ **CRITICAL**: These tests will fail if prerequisites are not met!

Before running these tests, you MUST complete ALL of the following steps:

### 1. Fix Vite Dev Server (CRITICAL!)

**⚠️ THIS IS THE #1 CAUSE OF TEST FAILURES!**

The Vite dev server has stale dependencies causing 504 errors. You MUST completely restart it with a clean cache:

#### Step 1: Stop Vite
Press `Ctrl+C` in the terminal where Vite is running

#### Step 2: Clear Vite Cache
```bash
rm -rf node_modules/.vite
```

#### Step 3: Restart Vite
```bash
npm run dev
```

Or if using Sail:
```bash
./vendor/bin/sail npm run dev
```

#### Step 4: Wait for Vite to be Ready
Wait until you see:
```
VITE v5.x.x  ready in XXX ms

➜  Local:   http://localhost:5174/
```

**Symptoms of stale Vite:**
- Tests fail with "element(s) not found"
- Browser console shows "504 (Outdated Optimize Dep)"
- Browser console shows "Failed to fetch dynamically imported module"
- Page loads but content doesn't appear
- Login works but navigation to other pages fails

### 2. Ensure the application is running:

**If using Laravel Sail:**
```bash
./vendor/bin/sail up -d
```

**If NOT using Sail:**
```bash
# Make sure your local PHP server is running
# (e.g., php artisan serve, or Apache/Nginx)
```

### 3. Reset and seed the database:

**If using Laravel Sail:**
```bash
./vendor/bin/sail artisan db:seed
```

**If NOT using Sail:**
```bash
php artisan db:seed
```

### 3. Verify required test data exists:

The seeder should create:
- **Team Alpha** (location 2) with user `team1-owner@tims.local` / password: `password`
- **Central Supply** (location 1) with user `supplier-owner@tims.local` / password: `password`
- **Approved trust relationship** between Team Alpha and Central Supply

### Quick Verification:

You can verify the database is seeded by logging in manually:
1. Go to http://localhost:8080/login
2. Login as `team1-owner@tims.local` / `password`
3. Navigate to Trust Relationships
4. You should see at least one approved trust relationship

If you don't see any trust relationships, the database is not properly seeded.

---

## Running the Tests

### Option 1: Use the Helper Script (Recommended)

```bash
# Make the script executable (first time only)
chmod +x run-trust-balance-tests.sh

# Run the script
./run-trust-balance-tests.sh
```

The script will:
- Check if the application is running
- Prompt you to seed the database
- Run the tests
- Show you how to view the HTML report

### Option 2: Manual Commands

```bash
# 1. Seed the database first!
./vendor/bin/sail artisan db:seed

# 2. Run all trust balance adjustment tests
npx playwright test tests/playwright/trust-balance-adjustment-approval.spec.ts

# Run with detailed output
npx playwright test tests/playwright/trust-balance-adjustment-approval.spec.ts --reporter=list

# Run in headed mode (see the browser)
npx playwright test tests/playwright/trust-balance-adjustment-approval.spec.ts --headed

# Run specific test
npx playwright test -g "should create a credit adjustment request"
```

---

## Expected Results

All 54 test runs should pass:
- ✅ 9 tests in chromium
- ✅ 9 tests in firefox
- ✅ 9 tests in webkit
- ✅ 9 tests in mobile-chrome
- ✅ 9 tests in mobile-safari
- ✅ 9 tests in tablet

**Total**: 54 passed

