# Trust Balance Adjustment Notification URL Fix

## Problem

Users were experiencing 404 "Not Found" errors when clicking on trust balance adjustment request notifications (both in-app and email links).

### Root Cause

After the trust relationship detail page refactor, the notification classes were still generating URLs pointing to routes that no longer exist:

**Old URLs (404 errors):**
- `/locations/{location}/trust-balance-adjustment-requests` (never existed)
- `/locations/{location}/trust` (never existed)

**Correct URL:**
- `/locations/{location}/trust-relationships/{trustRelationship}` (trust relationship detail page)

## Solution

Updated all three trust balance adjustment notification classes to use the correct route that points to the trust relationship detail page.

### Files Modified

1. **`app/Notifications/TrustBalanceAdjustmentRequestNotification.php`**
   - Updated `toMail()` method to use `route('locations.trust-relationships.show')`
   - Updated `toArray()` method to use `route('locations.trust-relationships.show')`

2. **`app/Notifications/TrustBalanceAdjustmentApprovedNotification.php`**
   - Updated `toMail()` method to use `route('locations.trust-relationships.show')`
   - Updated `toArray()` method to use `route('locations.trust-relationships.show')`

3. **`app/Notifications/TrustBalanceAdjustmentRejectedNotification.php`**
   - Updated `toMail()` method to use `route('locations.trust-relationships.show')`
   - Updated `toArray()` method to use `route('locations.trust-relationships.show')`

### Files Created

4. **`tests/Feature/TrustBalanceAdjustmentNotificationUrlTest.php`**
   - Tests that notification URLs point to the correct route
   - Tests that the URLs are accessible (no 404 errors)
   - Tests both in-app and email notification URLs
   - **All 4 tests passing (10 assertions)**

## Changes Made

### Before (Broken)
```php
// TrustBalanceAdjustmentRequestNotification.php
'url' => url('/locations/' . $this->request->getCounterpartyLocation()->id . '/trust-balance-adjustment-requests')
```

### After (Fixed)
```php
// TrustBalanceAdjustmentRequestNotification.php
'url' => route('locations.trust-relationships.show', [
    'location' => $counterpartyLocation->id,
    'trustRelationship' => $this->request->trust_relationship_id
])
```

## Verification

### Test Results

```
✅ All notification tests passing: 48 tests (176 assertions)
✅ New URL tests passing: 4 tests (10 assertions)
```

### Manual Testing Steps

1. **Create a trust balance adjustment request:**
   ```bash
   # As Location A admin, request credit from Location B
   POST /locations/{locationA}/trust-balance-adjustment-requests/{locationB}/request-credit
   ```

2. **Check notification URL:**
   - Location B admin receives notification
   - Click notification link
   - Should navigate to: `/locations/{locationB}/trust-relationships/{trustRelationshipId}`
   - Should see pending request in "Pending Incoming Requests" section
   - Should be able to approve/reject the request

3. **Verify email link:**
   - Check email sent to Location B admin
   - Click "Review Request" button
   - Should navigate to trust relationship detail page
   - No 404 error

## Impact

### What Works Now

✅ Clicking notification links navigates to trust relationship detail page  
✅ Users can view pending balance adjustment requests  
✅ Users can approve/reject requests from the detail page  
✅ Email links work correctly  
✅ In-app notification links work correctly  

### Existing Notifications

**Note:** Existing notifications in the database may still have old URLs stored in the `data` JSON column. These will continue to show 404 errors until:

1. Users receive new notifications (which will have correct URLs)
2. Old notifications are marked as read/deleted
3. Optional: Run a migration to update existing notification URLs (see below)

## Optional: Update Existing Notifications

If you want to fix existing notifications in the database, run this SQL:

```sql
-- Update TrustBalanceAdjustmentRequestNotification URLs
UPDATE notifications
SET data = json_set(
    data,
    '$.url',
    'http://your-domain.com/locations/' || json_extract(data, '$.counterparty_location_id') || '/trust-relationships/' || json_extract(data, '$.trust_relationship_id')
)
WHERE type = 'App\\Notifications\\TrustBalanceAdjustmentRequestNotification'
AND json_extract(data, '$.trust_relationship_id') IS NOT NULL;

-- Update TrustBalanceAdjustmentApprovedNotification URLs
UPDATE notifications
SET data = json_set(
    data,
    '$.url',
    'http://your-domain.com/locations/' || json_extract(data, '$.requesting_location_id') || '/trust-relationships/' || json_extract(data, '$.trust_relationship_id')
)
WHERE type = 'App\\Notifications\\TrustBalanceAdjustmentApprovedNotification'
AND json_extract(data, '$.trust_relationship_id') IS NOT NULL;

-- Update TrustBalanceAdjustmentRejectedNotification URLs
UPDATE notifications
SET data = json_set(
    data,
    '$.url',
    'http://your-domain.com/locations/' || json_extract(data, '$.requesting_location_id') || '/trust-relationships/' || json_extract(data, '$.trust_relationship_id')
)
WHERE type = 'App\\Notifications\\TrustBalanceAdjustmentRejectedNotification'
AND json_extract(data, '$.trust_relationship_id') IS NOT NULL;
```

**Note:** Replace `http://your-domain.com` with your actual domain.

## Deployment

1. **Deploy the code changes**
2. **Run tests to verify:**
   ```bash
   php artisan test tests/Feature/TrustBalanceAdjustmentNotificationUrlTest.php
   ```
3. **Optional:** Update existing notifications using SQL above
4. **Verify manually:** Create a test balance adjustment request and click the notification

## Related Documentation

- Trust relationship detail page: `resources/js/Pages/Locations/Trust/Show.vue`
- Trust relationship controller: `app/Http/Controllers/TrustRelationshipController.php`
- Routes: `routes/web.php` (lines 123-124)

