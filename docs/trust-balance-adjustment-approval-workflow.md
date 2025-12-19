# Trust Balance Adjustment Approval Workflow

## Overview

This document describes the approval workflow implementation for trust balance adjustments in TIMS. The workflow ensures that both parties in a trust relationship have visibility and control over balance changes, preventing unilateral modifications.

## Implementation Summary

### Database Schema

A new table `trust_balance_adjustment_requests` was created with the following fields:
- `id` - Primary key
- `trust_relationship_id` - Foreign key to trust_relationships
- `amount` - Decimal(10,2) - The adjustment amount
- `type` - Enum('credit', 'debit') - Type of adjustment
- `description` - Text - Description of the adjustment
- `requested_by_user_id` - Foreign key to users - Who created the request
- `requested_by_location_id` - Foreign key to locations - Which location created the request
- `status` - Enum('pending', 'approved', 'rejected') - Current status
- `responded_by_user_id` - Nullable foreign key to users - Who approved/rejected
- `responded_at` - Nullable timestamp - When it was approved/rejected
- `created_at`, `updated_at` - Timestamps

### Models

**TrustBalanceAdjustmentRequest** (`app/Models/TrustBalanceAdjustmentRequest.php`)
- Relationships: `trustRelationship()`, `requestedByUser()`, `requestedByLocation()`, `respondedByUser()`
- Scopes: `pending()`, `approved()`, `rejected()`
- Methods:
  - `approve(User $approver)` - Approves the request and performs the balance adjustment
  - `reject(User $rejector)` - Rejects the request without changing the balance
  - `getCounterpartyLocation()` - Returns the location that needs to approve the request
  - `isCredit()`, `isDebit()` - Type checking helpers

**TrustRelationship** (`app/Models/TrustRelationship.php`)
- Added `balanceAdjustmentRequests()` relationship

### Controllers

**TrustBalanceAdjustmentRequestController** (`app/Http/Controllers/TrustBalanceAdjustmentRequestController.php`)
- `index(Location $location)` - Display pending requests for a location
- `requestCredit(Location $location, Location $trustedLocation)` - Create a credit request
- `requestDebit(Location $location, Location $trustedLocation)` - Create a debit request
- `approve(Location $location, TrustBalanceAdjustmentRequest $request)` - Approve a request
- `reject(Location $location, TrustBalanceAdjustmentRequest $request)` - Reject a request

**TrustAccountController** (`app/Http/Controllers/TrustAccountController.php`)
- Modified `credit()` and `debit()` methods to create adjustment requests instead of direct modifications

### Notifications

Three notification classes were created:
1. **TrustBalanceAdjustmentRequestNotification** - Sent to counterparty when a request is created
2. **TrustBalanceAdjustmentApprovedNotification** - Sent to requester when approved
3. **TrustBalanceAdjustmentRejectedNotification** - Sent to requester when rejected

All notifications support both email and in-app delivery based on user preferences.

### Routes

New routes added in `routes/web.php`:
```php
// View pending requests
GET /locations/{location}/trust-balance-adjustment-requests

// Create requests
POST /locations/{location}/trust-balance-adjustment-requests/{trustedLocation}/request-credit
POST /locations/{location}/trust-balance-adjustment-requests/{trustedLocation}/request-debit

// Approve/reject requests
POST /locations/{location}/trust-balance-adjustment-requests/{adjustmentRequest}/approve
POST /locations/{location}/trust-balance-adjustment-requests/{adjustmentRequest}/reject
```

Existing routes modified:
```php
// These now create requests instead of direct modifications
POST /locations/{location}/trust-accounts/{trustedLocation}/credit
POST /locations/{location}/trust-accounts/{trustedLocation}/debit
```

## Workflow

1. **Request Creation**: When a location wants to adjust a trust balance (credit or debit), they submit a request
2. **Notification**: The counterparty location's managers receive a notification
3. **Review**: The counterparty can view pending requests and decide to approve or reject
4. **Approval**: If approved, the balance is adjusted and the requester is notified
5. **Rejection**: If rejected, the balance remains unchanged and the requester is notified

## Testing

### Unit Tests

Run unit tests for the model:
```bash
php artisan test tests/Unit/TrustBalanceAdjustmentRequestTest.php
```

Tests cover:
- Creating credit and debit requests
- Approving requests and verifying balance changes
- Rejecting requests and verifying no balance changes
- Preventing double-processing of requests
- Counterparty location identification
- Scopes (pending, approved, rejected)

### Feature Tests

Run feature tests for the complete workflow:
```bash
php artisan test tests/Feature/TrustBalanceAdjustmentWorkflowTest.php
```

Tests cover:
- Creating credit and debit adjustment requests via HTTP
- Approving requests and verifying notifications
- Rejecting requests and verifying notifications
- Authorization checks (non-counterparty cannot approve)
- Preventing self-approval
- Preventing double-processing

### Running All Tests

```bash
# Run all tests
php artisan test

# Run with coverage
php artisan test --coverage
```

## Database Migration

To apply the database changes:
```bash
php artisan migrate
```

## Frontend Implementation ✅ COMPLETE

### New Page: Balance Adjustment Requests
Created `resources/js/Pages/Locations/Trust/BalanceAdjustmentRequests.vue` with:
- **Pending Incoming Requests Section**: Shows requests awaiting this location's approval with approve/reject buttons
- **My Requests Section**: Shows all requests created by this location with status badges (pending/approved/rejected)
- Pagination support for "My Requests"
- Clear visual indicators for request type (credit/debit) and status

### Updated Page: Trust Relationships Index
Modified `resources/js/Pages/Locations/Trust/Index.vue` to:
- Add "Balance Adjustment Requests" button in header for easy navigation
- Update credit form title to "Request Credit Adjustment" with subtitle "Requires approval from {location}"
- Update debit form title to "Request Debit Adjustment" with subtitle "Requires approval from {location}"
- Change button text from "Add Credit" to "Request Credit"
- Change button text from "Remove Credit" to "Request Debit"
- Applied changes to both outgoing and incoming trust relationship sections

## Playwright E2E Tests ✅ COMPLETE

Created comprehensive E2E test suite in `tests/playwright/trust-balance-adjustment-approval.spec.ts` with 10 test cases:

1. **Create Credit Request**: Tests creating a credit adjustment request and verifying it appears in "My Requests"
2. **Create Debit Request**: Tests creating a debit adjustment request
3. **Display Pending Incoming Requests**: Tests that counterparty sees pending requests awaiting approval
4. **Approve Request**: Tests the approval workflow and balance modification
5. **Reject Request**: Tests the rejection workflow (no balance change)
6. **Show Rejected Status**: Verifies rejected requests appear with correct status in requester's view
7. **Prevent Non-Counterparty Approval**: Tests authorization - only counterparty can approve
8. **Prevent Double-Processing**: Tests that approved/rejected requests cannot be processed again
9. **Form Labels**: Verifies UI clearly indicates approval is required
10. **Multi-User Workflow**: Tests complete workflow with two different users

### Running the Tests

```bash
# Start the application (requires Docker)
./vendor/bin/sail up

# Run all Playwright tests
npx playwright test

# Run only the balance adjustment approval tests
npx playwright test tests/playwright/trust-balance-adjustment-approval.spec.ts

# Run tests in UI mode for debugging
npx playwright test --ui

# Run tests in headed mode (see browser)
npx playwright test --headed
```

## Next Steps

1. **Start Docker and Database**:
   ```bash
   # Start Docker Desktop or Docker daemon
   # Then start the application
   ./vendor/bin/sail up -d
   ```

2. **Run the Migration**:
   ```bash
   ./vendor/bin/sail artisan migrate
   ```

3. **Run All Tests**:
   ```bash
   # Run Laravel tests
   ./vendor/bin/sail test

   # Run Playwright E2E tests
   npx playwright test
   ```

4. **Verify the Implementation**:
   - Login to the application
   - Navigate to a location's trust relationships
   - Create a credit/debit request
   - Login as a user from the counterparty location
   - Approve or reject the request
   - Verify notifications are sent
   - Verify balance changes (or doesn't change for rejection)

## Security Considerations

- Only location managers (owner, co_owner, admin) can create, approve, or reject requests
- Requesters cannot approve their own requests
- Only the counterparty location can approve/reject a request
- Requests can only be processed once (no double-approval/rejection)
- All actions are logged with user IDs and timestamps for audit trail

