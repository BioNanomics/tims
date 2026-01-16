# Trusted Inventory Authorization Security Fix

## Summary

Fixed a security vulnerability where users could potentially access trusted inventory pages by directly navigating to `/trusted-inventory/{location}` URLs, even when they didn't have proper authorization. The authorization logic in the `browseInventory` policy now exactly matches the logic used in `HandleInertiaRequests::getTrustedLocations()` that determines which locations appear in the navigation dropdown.

## Problem

The original implementation had a security gap:
- Users could guess location IDs and attempt to access `/trusted-inventory/{location}` directly
- The `browseInventory` policy used a different query structure than `getTrustedLocations()`
- The policy referenced obsolete roles (`'owner'`, `'co_owner'`) that were removed in a previous migration

## Solution

### 1. Updated `LocationPolicy::browseInventory()` (app/Policies/LocationPolicy.php)

**Changes:**
- Removed references to obsolete roles (`'owner'`, `'co_owner'`)
- Changed query structure to exactly match `getTrustedLocations()` logic
- Split the authorization check into two separate queries for clarity:
  - Case 1: User's location is the requester, partner granted browsing
  - Case 2: User's location is the requested, partner granted browsing

**Authorization Requirements:**
1. User must be a global admin, OR
2. User must have `'admin'` or `'inventory_manager'` role at one of their locations, AND
3. An active trust relationship must exist (status = 'approved', revoked_at is null), AND
4. The target location must have granted `allow_inventory_browsing` permission

### 2. Verified `HandleInertiaRequests::getTrustedLocations()` (app/Http/Middleware/HandleInertiaRequests.php)

**Status:** Already correct
- Uses only valid roles: `'admin'`, `'inventory_manager'`
- Implements the same authorization logic as the updated policy

## Testing

Created comprehensive test suite in `tests/Feature/TrustedInventoryAuthorizationTest.php` with 11 tests:

1. ✅ User cannot access without trust relationship
2. ✅ User cannot access with pending trust
3. ✅ User cannot access with revoked trust
4. ✅ User cannot access without browsing permission
5. ✅ Members cannot access even with trust
6. ✅ Inventory managers can access with proper authorization
7. ✅ Admins can access with proper authorization
8. ✅ Global admins can access any location
9. ✅ Authorization works in reverse direction (user's location is requested)
10. ✅ Users cannot guess location IDs to access inventory
11. ✅ Authorization matches navigation dropdown logic

**All 653 tests pass** (including 11 new authorization tests)

## Security Impact

**Before:** Users could potentially:
- Guess location IDs and attempt unauthorized access
- Access inventory pages that don't appear in their navigation dropdown
- Bypass the intended permission system

**After:** Users can only:
- Access trusted inventory pages that appear in their navigation dropdown
- Access locations where they have proper trust relationships and permissions
- Access locations where they have at least `'inventory_manager'` role at their own location

## Files Modified

1. `app/Policies/LocationPolicy.php` - Updated `browseInventory()` method
2. `tests/Feature/TrustedInventoryAuthorizationTest.php` - New comprehensive test suite

## Backward Compatibility

✅ **Fully backward compatible**
- No breaking changes to existing functionality
- All existing tests continue to pass
- Only tightens security, doesn't change legitimate user access

## Related Code

The authorization logic now perfectly aligns with:
- `HandleInertiaRequests::getTrustedLocations()` - Determines dropdown items
- `TrustedInventoryController::index()` - Uses `Gate::authorize('browseInventory', $trustedLocation)`
- Trust relationship settings in `TrustAccountController`

## Verification

To verify the fix works correctly:

```bash
# Run all tests
php artisan test

# Run only authorization tests
php artisan test --filter=TrustedInventoryAuthorizationTest

# Run trust relationship tests
php artisan test --filter=TrustRelationship
```

All tests should pass with no failures.

