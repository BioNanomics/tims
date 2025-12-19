# Trust Relationship Detail Page Refactor

## Overview

This document outlines the implementation plan for refactoring the trust balance adjustment request workflow into a dedicated trust relationship detail page. Currently, balance adjustments are managed on a separate page (`BalanceAdjustmentRequests.vue`). After this refactor, users will click on a trust relationship from the index page and navigate to a new detail page for that specific relationship.

## Current State

### Existing Files
- **Trust Relationships Index**: `resources/js/Pages/Locations/Trust/Index.vue` (822 lines)
  - Lists outgoing and incoming trust relationships
  - Has inline "Manage Balance" expansion with credit/debit forms
  - Links to separate Balance Adjustment Requests page
  
- **Balance Adjustment Requests Page**: `resources/js/Pages/Locations/Trust/BalanceAdjustmentRequests.vue` (252 lines)
  - Shows pending incoming requests awaiting approval
  - Shows "My Requests" (outgoing requests with status)
  - Has approve/reject buttons for pending requests

- **Controllers**:
  - `TrustRelationshipController.php` - index, pending, store, approve, reject, destroy
  - `TrustBalanceAdjustmentRequestController.php` - index, requestCredit, requestDebit, approve, reject

- **Routes** (in `routes/web.php`):
  - `locations.trust-relationships.index` - GET `/locations/{location}/trust-relationships`
  - `locations.trust-balance-adjustment-requests.index` - GET `/locations/{location}/trust-balance-adjustment-requests`

## Implementation Plan

### Phase 1: Backend Changes

#### 1.1 Add Show Method to TrustRelationshipController
Create a new `show` method that returns:
- Trust relationship details (both locations, status, balance, charge settings)
- Pending adjustment requests for this specific relationship
- My requests (outgoing) for this specific relationship
- Transaction history (paginated)
- Authorization check: user must have view access to the location

```php
// New route needed:
Route::get('/locations/{location}/trust-relationships/{trustRelationship}', [TrustRelationshipController::class, 'show'])
    ->name('locations.trust-relationships.show');
```

#### 1.2 Update TrustBalanceAdjustmentRequestController Routes
Modify routes to also work with the new detail page context:
- Keep existing routes for backward compatibility during transition
- Routes already accept `{trustedLocation}` which maps to the relationship

### Phase 2: Frontend Changes

#### 2.1 Create New Trust Relationship Detail Page
**File**: `resources/js/Pages/Locations/Trust/Show.vue`

**Sections**:
1. **Header Section**
   - Relationship info (your location ↔ partner location)
   - Current balance display with color coding
   - Back button to trust relationships index

2. **Trust Relationship Settings Section**
   - Charge settings (always/ask/never) with edit form
   - Notes field
   - Only editable by users with co_owner or owner role
   - Button to revoke trust relationship (with confirmation)

3. **Balance Adjustment Section**
   - Request Credit form with clear explanation
   - Request Debit form with clear explanation
   - Labels indicating "Requires approval from [Partner Location]"
   - Explanation of what credit/debit means in this context

4. **Pending Requests Section**
   - **Incoming**: Requests from partner awaiting our approval (with Approve/Reject buttons)
   - **Outgoing**: Our requests awaiting partner's approval (with status badges)

5. **Transaction History Section**
   - Paginated list of all transactions
   - Shows: date, type, amount, description, balance after
   - Includes both manual adjustments and transfer charges

#### 2.2 Update Trust Relationships Index Page
**File**: `resources/js/Pages/Locations/Trust/Index.vue`

Changes:
- Make each trust relationship row clickable (navigate to detail page)
- Remove inline "Manage Balance" expansion (moved to detail page)
- Remove "Balance Adjustment Requests" button from header
- Keep status badges and basic info visible on index
- Remove inline "Revoke" button

#### 2.3 Remove BalanceAdjustmentRequests Page (After Migration)
**File to Delete**: `resources/js/Pages/Locations/Trust/BalanceAdjustmentRequests.vue`

### Phase 3: Route Updates

```php
// Add new route
Route::get('/locations/{location}/trust-relationships/{trustRelationship}', 
    [TrustRelationshipController::class, 'show'])
    ->name('locations.trust-relationships.show');

// Remove old route (after tests updated)
// Route::get('/locations/{location}/trust-balance-adjustment-requests', ...)
```

### Phase 4: Test Updates

#### 4.1 Update Playwright E2E Tests
**File**: `tests/playwright/trust-balance-adjustment-approval.spec.ts`

Changes needed:
- Navigate to trust relationship detail page instead of separate requests page
- Update selectors for new page structure
- Test navigation from index to detail page
- Keep all existing test scenarios but update URLs and selectors

### Phase 5: Cleanup

After all tests pass:
1. Remove `BalanceAdjustmentRequests.vue`
2. Remove `TrustBalanceAdjustmentRequestController::index()` method
3. Remove the `locations.trust-balance-adjustment-requests.index` route
4. Update any documentation

## File Changes Summary

| File | Action | Description |
|------|--------|-------------|
| `app/Http/Controllers/TrustRelationshipController.php` | MODIFY | Add `show()` method |
| `routes/web.php` | MODIFY | Add show route, remove old index route |
| `resources/js/Pages/Locations/Trust/Show.vue` | CREATE | New detail page component |
| `resources/js/Pages/Locations/Trust/Index.vue` | MODIFY | Make rows clickable, remove inline management |
| `resources/js/Pages/Locations/Trust/BalanceAdjustmentRequests.vue` | DELETE | Remove after migration |
| `app/Http/Controllers/TrustBalanceAdjustmentRequestController.php` | MODIFY | Remove index method |
| `tests/playwright/trust-balance-adjustment-approval.spec.ts` | MODIFY | Update for new page structure |

## Authorization Requirements

- **View Detail Page**: User must have `view` gate access to the location
- **Modify Settings**: User must have `manageAccessRequests` gate access (co_owner/owner)
- **Create Adjustment Requests**: User must have `inventory_manager` role or higher
- **Approve/Reject Requests**: User must have `inventory_manager` role or higher at the counterparty location

## UI/UX Considerations

1. **Balance Display**: Use clear color coding (green = they owe you, red = you owe them)
2. **Credit/Debit Explanation**: Add tooltips or help text explaining:
   - Credit = "Increase your balance (they owe you more)"
   - Debit = "Decrease your balance (reduce what they owe you)"
3. **Approval Required**: Clear visual indicators that requests require counterparty approval
4. **Transaction History**: Show running balance after each transaction

## Rollback Plan

If issues arise:
1. Keep old routes active during transition
2. Both pages can coexist temporarily
3. Use feature flag if needed for gradual rollout

## Estimated Timeline

- Phase 1 (Backend): 30 minutes
- Phase 2 (Frontend): 1-2 hours
- Phase 3 (Routes): 15 minutes
- Phase 4 (Tests): 30-45 minutes
- Phase 5 (Cleanup): 15 minutes

**Total**: ~3-4 hours

---

## Approval Checklist

Before implementation begins, please confirm:

- [ ] The proposed page structure meets requirements
- [ ] The authorization model is correct
- [ ] The cleanup approach (removing old page after migration) is acceptable
- [ ] Any additional features or changes needed

**Please reply with your approval or requested changes.**

