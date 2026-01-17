# Null Location Relationship Fixes

## Issue Summary

**Production Error**: `ErrorException: Attempt to read property "id" on null`  
**Location**: `app/Http/Controllers/TransferController.php:160`  
**Date**: 2026-01-17

### Root Cause

The `Location` model uses soft deletes (`SoftDeletes` trait). When a location is soft-deleted, trust relationships referencing that location still exist in the database, but the `requestedLocation` or `requesterLocation` relationships return `null`.

The code was accessing these relationships without null checks, causing production errors when:
1. A trust relationship exists between two locations
2. One of those locations has been soft-deleted
3. Code tries to access properties like `$rel->requestedLocation->id`

## Files Fixed

### 1. TransferController.php
**Lines 157-187** (getLocationData method)
- Added null check before accessing `$rel->requestedLocation`
- Added null check before accessing `$rel->requesterLocation`
- Skip relationships where the related location has been deleted

**Lines 266-300** (create method)
- Added same null checks for consistency
- Prevents same error in transfer creation flow

### 2. TrustBalanceAdjustmentRequest.php
**Line 74** (getCounterpartyLocation method)
- Changed return type from `Location` to `?Location` (nullable)
- Now properly indicates that the method can return null

### 3. TrustRequestNotification.php
**Lines 30-42** (via method)
- Added early return if either location has been deleted
- Prevents notification from being sent if locations don't exist

**Lines 51-56** (toMail method)
- Added null coalescing operator for requester location name
- Defaults to "Unknown Location" if location is deleted

**Lines 69-71** (toArray method)
- Added null coalescing operator for requester location name
- Gracefully handles deleted locations in notification data

### 4. TrustRelationshipController.php
**Lines 312-325** (show method)
- Added null check in filter callback for `getCounterpartyLocation()`
- Filters out adjustment requests where counterparty location is deleted

### 5. TrustAccountController.php
**Lines 61-85** (credit method)
- Added null check for counterparty location
- Returns error if counterparty location not found
- Wrapped notification sending in try-catch for error handling

**Lines 113-137** (debit method)
- Added same null checks and error handling
- Consistent with credit method

### 6. TrustBalanceAdjustmentRequestController.php
**Lines 53-77** (credit method)
- Added null check before accessing counterparty location
- Returns error if location not found

**Lines 116-140** (debit method)
- Added same null checks

**Lines 148-154** (approve method)
- Added null check in authorization verification
- Prevents error when checking counterparty location ID

**Lines 192-198** (reject method)
- Added same null check in authorization verification

### 7. TrustBalanceAdjustmentRejectedNotification.php
**Lines 46-97** (toMail and toArray methods)
- Added null coalescing operators for counterparty location name and ID
- Defaults to "Unknown Location" and null ID if location is deleted

### 8. TrustBalanceAdjustmentApprovedNotification.php
**Lines 46-97** (toMail and toArray methods)
- Added null coalescing operators for counterparty location name and ID
- Consistent with rejected notification

### 9. TrustBalanceAdjustmentRequestNotification.php
**Lines 46-100** (toMail and toArray methods)
- Added null coalescing operators for both requesting and counterparty locations
- Handles both sides of the relationship being potentially deleted

## Testing Recommendations

1. **Test soft-deleted location scenarios**:
   - Create trust relationship between two locations
   - Soft delete one location
   - Verify transfer creation page loads without error
   - Verify trust relationship pages load without error

2. **Test notification handling**:
   - Create adjustment request
   - Soft delete one of the locations
   - Verify notifications don't crash

3. **Test authorization checks**:
   - Verify approve/reject actions handle deleted locations gracefully

## Prevention

To prevent similar issues in the future:
1. Always check for null when accessing Eloquent relationships on models that use `SoftDeletes`
2. Use nullable return types (`?Model`) for methods that might return null
3. Use null coalescing operators (`??`) when accessing properties that might be null
4. Consider adding database constraints or cleanup jobs to handle orphaned relationships

