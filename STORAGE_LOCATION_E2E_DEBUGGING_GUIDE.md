# Storage Location E2E Tests - Debugging Guide

## Problem Summary

The storage location E2E tests are failing because **form submissions are not creating storage locations**. This is NOT a selector issue - all selectors have been verified against the Vue.js source code and are correct.

## What's Happening

When the test runs:
1. ✅ Test navigates to `/locations/1/storage-locations`
2. ✅ Test clicks "Add Root Location" button
3. ✅ Test fills in the name field (`#add-name`)
4. ✅ Test clicks "Add" button
5. ❌ **Form submission fails** - the location is never created
6. ❌ The form stays visible (doesn't close)
7. ❌ The location name never appears on the page

## What Should Happen

When the form is submitted successfully:
1. Inertia.js sends a POST request to `locations.storage-locations.store`
2. Laravel controller creates the storage location
3. Inertia reloads the page with updated data
4. The form closes (`showAddForm.value = false`)
5. The new location appears in the list

## Root Cause Analysis

Based on the controller code (`app/Http/Controllers/StorageLocationController.php`), the `store` method requires:

### 1. **Authorization Check** (Line 45)
```php
Gate::authorize('update', $location);
```

This checks if the user has permission to update the location. According to `LocationPolicy.php`:
- User must be a **global admin** (system admin), OR
- User must have **'admin', 'co_owner', or 'owner'** role for this specific location

**Possible Issue:** The test user (`admin@tims.local`) may not have the required role for location ID 1.

### 2. **Validation Requirements** (Lines 47-51)
```php
$validated = $request->validate([
    'name' => 'required|string|max:255',
    'parent_id' => 'nullable|exists:storage_locations,id',
    'sort_order' => 'nullable|integer',
]);
```

**Possible Issue:** The form might be missing required fields or sending invalid data.

### 3. **CSRF Token**
Laravel requires a CSRF token for all POST requests. Inertia.js should handle this automatically, but it might not be configured correctly for E2E tests.

**Possible Issue:** CSRF token is missing or invalid.

## How to Diagnose

### Step 1: Check User Permissions

Run this in the Docker container to check if the test user has the right permissions:

```bash
docker exec tims-laravel.test-1 php artisan tinker
```

Then in tinker:
```php
$user = App\Models\User::where('email', 'admin@tims.local')->first();
$location = App\Models\Location::find(1);

// Check if user exists
echo "User exists: " . ($user ? 'Yes' : 'No') . "\n";

// Check if location exists
echo "Location exists: " . ($location ? 'Yes' : 'No') . "\n";

// Check user's role for this location
if ($user && $location) {
    $role = $location->getUserRole($user);
    echo "User role: " . ($role ?? 'NOT A MEMBER') . "\n";
    
    // Check if user can update location
    echo "Can update: " . (Gate::forUser($user)->allows('update', $location) ? 'Yes' : 'No') . "\n";
}
```

**Expected Output:**
- User exists: Yes
- Location exists: Yes
- User role: owner, co_owner, or admin
- Can update: Yes

**If the user is NOT a member or has role 'member' or 'inventory_manager', that's the problem!**

### Step 2: Check Browser Console

Run the test with headed mode to see browser errors:

```bash
npx playwright test tests/playwright/storage-location-management.spec.ts:26 --headed --project=chromium
```

Watch the browser console for:
- JavaScript errors
- Network request failures (look for 403 Forbidden or 422 Validation Error)
- CSRF token errors

### Step 3: Check Network Requests

Add this to the test to log network requests:

```typescript
page.on('response', response => {
    if (response.url().includes('storage-locations')) {
        console.log(`${response.status()} ${response.url()}`);
    }
});
```

Look for:
- **403 Forbidden** = Permission denied (user doesn't have 'admin' role)
- **422 Unprocessable Entity** = Validation failed
- **419 Page Expired** = CSRF token issue

## How to Fix

### Fix 1: Grant User Permissions

If the user doesn't have the right role, add them to location 1 with admin role:

```bash
docker exec tims-laravel.test-1 php artisan tinker
```

```php
$user = App\Models\User::where('email', 'admin@tims.local')->first();
$location = App\Models\Location::find(1);

// If user is not a member, add them
if (!$location->hasUser($user)) {
    $location->addUser($user, 'admin');
    echo "User added as admin\n";
} else {
    // If user is a member but wrong role, update it
    $location->updateUserRole($user, 'admin');
    echo "User role updated to admin\n";
}
```

### Fix 2: Update Database Seeder

Add this to your database seeder to ensure the test user always has admin access:

```php
// In database/seeders/DatabaseSeeder.php or a dedicated E2E seeder

$testUser = User::where('email', 'admin@tims.local')->first();
$location = Location::find(1);

if ($testUser && $location) {
    if (!$location->hasUser($testUser)) {
        $location->addUser($testUser, 'admin');
    } else {
        $location->updateUserRole($testUser, 'admin');
    }
}
```

### Fix 3: Configure CSRF for E2E Tests

If CSRF is the issue, you may need to configure Playwright to handle it. Check `playwright.config.ts` and ensure it's set up to maintain session cookies.

### Fix 4: Create Dedicated E2E Test User

Create a dedicated test user with guaranteed permissions:

```bash
docker exec tims-laravel.test-1 php artisan tinker
```

```php
// Create or find test user
$user = User::firstOrCreate(
    ['email' => 'e2e-test@tims.local'],
    ['name' => 'E2E Test User', 'password' => bcrypt('password')]
);

// Make them a global admin (bypasses all location-level checks)
$user->is_admin = true;
$user->save();

echo "E2E test user created/updated\n";
```

Then update the E2E tests to use `e2e-test@tims.local` instead of `admin@tims.local`.

## Quick Fix (Recommended)

The fastest way to fix this is:

1. **Make the test user a global admin:**
```bash
docker exec tims-laravel.test-1 php artisan tinker
```
```php
$user = App\Models\User::where('email', 'admin@tims.local')->first();
$user->is_admin = true;
$user->save();
```

2. **Or add them as admin to location 1:**
```bash
docker exec tims-laravel.test-1 php artisan tinker
```
```php
$user = App\Models\User::where('email', 'admin@tims.local')->first();
$location = App\Models\Location::find(1);
if (!$location->hasUser($user)) {
    $location->addUser($user, 'admin');
} else {
    $location->updateUserRole($user, 'admin');
}
```

3. **Run the test again:**
```bash
npx playwright test tests/playwright/storage-location-management.spec.ts --project=chromium
```

## Summary

The storage location E2E tests are failing because of **permissions**, not selectors. The test user needs to have:
- Global admin status (`is_admin = true`), OR
- 'owner', 'co_owner', or 'admin' role for location ID 1

Once the user has the correct permissions, all 5 storage location tests should pass.

