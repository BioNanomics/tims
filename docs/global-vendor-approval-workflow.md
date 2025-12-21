# Global Vendor Approval Workflow - Implementation Plan

## Overview

This document outlines the implementation plan for a global vendor approval workflow that allows any authenticated user to request global vendor status, with system admins reviewing and approving/rejecting requests.

## Current State

- **System admins** (`is_admin = true`) can create global vendors directly
- **Location admins** and other users cannot create global vendors
- Vendors are either global (`is_global = true`, `location_id = null`) or local (`is_global = false`, `location_id` set)

## New Workflow

### User Flow

1. **Any authenticated user** creates a vendor and requests global status
2. The vendor is saved as a **local vendor** (tied to user's location) with `global_approval_status = 'pending'`
3. **System admins** receive a notification about the pending request
4. System admin reviews and **approves** or **rejects** the request:
   - **Approved**: Vendor becomes global (`is_global = true`, `location_id = null`)
   - **Rejected**: Vendor remains local, requester is notified
5. The requesting user is notified of the decision

---

## Phase 1: Database Changes

### Migration: Add Global Approval Fields to Vendors Table

**File:** `database/migrations/YYYY_MM_DD_HHMMSS_add_global_approval_fields_to_vendors_table.php`

```php
Schema::table('vendors', function (Blueprint $table) {
    // Approval status: null (not requested), pending, approved, rejected
    $table->string('global_approval_status')->nullable()->after('is_global');
    
    // When the global status was requested
    $table->timestamp('global_approval_requested_at')->nullable();
    
    // Who reviewed the request (system admin)
    $table->foreignId('global_approval_reviewed_by')
        ->nullable()
        ->constrained('users')
        ->nullOnDelete();
    
    // When the request was reviewed
    $table->timestamp('global_approval_reviewed_at')->nullable();
    
    // Optional rejection reason
    $table->text('global_approval_notes')->nullable();
    
    $table->index('global_approval_status');
});
```

### Model Updates: Vendor.php

Add new fields to `$fillable`, `$casts`, and helper methods:

```php
protected $fillable = [
    // ... existing fields
    'global_approval_status',
    'global_approval_requested_at',
    'global_approval_reviewed_by',
    'global_approval_reviewed_at',
    'global_approval_notes',
];

protected $casts = [
    'is_global' => 'boolean',
    'global_approval_requested_at' => 'datetime',
    'global_approval_reviewed_at' => 'datetime',
];

// Helper methods
public function hasPendingGlobalApproval(): bool
public function wasGlobalApprovalRejected(): bool
public function approveGlobalStatus(User $reviewer, ?string $notes = null): void
public function rejectGlobalStatus(User $reviewer, ?string $notes = null): void
public function globalApprovalReviewedBy(): BelongsTo
```

---

## Phase 2: Notification System

### New Notifications

1. **GlobalVendorRequestNotification** - Sent to system admins when a request is submitted
2. **GlobalVendorApprovedNotification** - Sent to requester when approved
3. **GlobalVendorRejectedNotification** - Sent to requester when rejected

**Files:**
- `app/Notifications/GlobalVendorRequestNotification.php`
- `app/Notifications/GlobalVendorApprovedNotification.php`
- `app/Notifications/GlobalVendorRejectedNotification.php`

### Notification Type

Add new notification type: `global_vendor_approval`

This follows the existing pattern in `NotificationPreference` model.

---

## Phase 3: Backend Controller Changes

### VendorController Updates

**`store()` method changes:**

```php
public function store(Request $request)
{
    // If user is system admin AND requesting global vendor, create directly
    if (($validated['is_global'] ?? false) && Auth::user()->isAdmin()) {
        // Create as global vendor directly (existing behavior)
        $validated['location_id'] = null;
    }
    // If non-admin requests global status, create as local with pending approval
    elseif ($validated['is_global'] ?? false) {
        // Require a location for pending global requests
        $validated['is_global'] = false;  // Save as local for now
        $validated['global_approval_status'] = 'pending';
        $validated['global_approval_requested_at'] = now();
        // Notify system admins
    }
    // Otherwise, normal local vendor creation
}
```

### New Admin Controller

**File:** `app/Http/Controllers/Admin/GlobalVendorApprovalController.php`

```php
class GlobalVendorApprovalController extends Controller
{
    public function index()           // List pending requests
    public function approve(Vendor $vendor)  // Approve request
    public function reject(Vendor $vendor)   // Reject request
}
```

---

## Phase 4: Routes

### New Routes

**File:** `routes/web.php`

```php
// Admin routes for global vendor approval
Route::middleware(['auth', 'verified', 'admin'])->prefix('admin')->name('admin.')->group(function () {
    Route::get('/global-vendor-requests', [GlobalVendorApprovalController::class, 'index'])
        ->name('global-vendor-requests.index');
    Route::post('/global-vendor-requests/{vendor}/approve', [GlobalVendorApprovalController::class, 'approve'])
        ->name('global-vendor-requests.approve');
    Route::post('/global-vendor-requests/{vendor}/reject', [GlobalVendorApprovalController::class, 'reject'])
        ->name('global-vendor-requests.reject');
});
```

### Admin Middleware

**File:** `app/Http/Middleware/EnsureUserIsAdmin.php`

```php
class EnsureUserIsAdmin
{
    public function handle(Request $request, Closure $next): Response
    {
        if (!$request->user()?->isAdmin()) {
            abort(403, 'Access denied. Admin privileges required.');
        }
        return $next($request);
    }
}
```

---

## Phase 5: Frontend Changes

### Updated Components

#### 1. Vendor Create/Edit Form (`resources/js/Pages/Vendors/Create.vue`, `Edit.vue`)

- Add checkbox: "Request Global Vendor Status" (checked by default for new vendors)
- When checked, show info message: "Your vendor will be submitted for review. Once approved, it will be visible to all locations."
- For system admins, show: "Create as Global Vendor" (immediate, no approval needed)

#### 2. Vendor Detail Page (`resources/js/Pages/Vendors/Show.vue`)

- Display approval status badge:
  - `pending` → Yellow badge: "Pending Global Approval"
  - `approved` → Green badge: "Global" (already exists)
  - `rejected` → Red badge: "Global Status Rejected" with rejection reason
- If rejected, show option to request again

#### 3. New Admin Page (`resources/js/Pages/Admin/GlobalVendorRequests/Index.vue`)

- Table listing all pending global vendor requests
- Columns: Vendor Name, Requested By, Location, Requested At, Actions
- Actions: Approve, Reject (with optional reason modal)

#### 4. Admin Navigation

- Add link to "Global Vendor Requests" in admin navigation/dashboard
- Show badge count of pending requests

---

## Phase 6: Visibility Rules Updates

### Vendor Model Scopes

Update `scopeForLocation()` to handle pending approvals:

```php
public function scopeForLocation(Builder $query, int $locationId): Builder
{
    return $query->where(function ($q) use ($locationId) {
        // Global vendors (approved)
        $q->where('is_global', true)
        // OR local vendors for this location (including pending global requests)
          ->orWhere('location_id', $locationId);
    });
}
```

Vendors with `global_approval_status = 'pending'` remain local until approved, so no changes needed here.

---

## Phase 7: Authorization Updates

### VendorController Authorization Matrix

| User Type | Create Local Vendor | Request Global Status | Approve/Reject Requests |
|-----------|--------------------|-----------------------|------------------------|
| System Admin | ✅ Yes | ✅ Yes (immediate) | ✅ Yes |
| Location Admin (owner/co_owner/admin) | ✅ Yes | ✅ Yes (pending) | ❌ No |
| Inventory Manager | ✅ Yes | ✅ Yes (pending) | ❌ No |
| Member | ❌ No | ❌ No | ❌ No |

### Post-Approval Authorization (Existing)

After a vendor becomes global:
- Only system admins can edit/delete global vendors
- Location admins cannot edit global vendors

---

## Phase 8: Tests

### Feature Tests

**File:** `tests/Feature/GlobalVendorApprovalTest.php`

1. `test_user_can_request_global_vendor_status`
2. `test_pending_global_vendor_is_saved_as_local`
3. `test_system_admin_can_create_global_vendor_directly`
4. `test_system_admin_notified_on_global_vendor_request`
5. `test_system_admin_can_approve_global_vendor_request`
6. `test_approved_vendor_becomes_global`
7. `test_system_admin_can_reject_global_vendor_request`
8. `test_rejected_vendor_remains_local`
9. `test_requester_notified_on_approval`
10. `test_requester_notified_on_rejection`
11. `test_non_admin_cannot_access_approval_page`
12. `test_non_admin_cannot_approve_or_reject`

### Playwright E2E Tests

**File:** `tests/e2e/global-vendor-approval.spec.ts`

1. User requests global vendor status
2. Admin sees pending request in admin panel
3. Admin approves request - vendor becomes global
4. Admin rejects request - vendor remains local with reason
5. Notifications are displayed correctly

---

## Implementation Order

1. **Phase 1**: Database migration and model updates
2. **Phase 2**: Notification classes
3. **Phase 3**: Backend controller changes (VendorController updates, new admin controller)
4. **Phase 4**: Routes and middleware
5. **Phase 5**: Frontend components
6. **Phase 6**: Visibility rules (verify existing scopes work correctly)
7. **Phase 7**: Authorization updates
8. **Phase 8**: Tests (feature tests first, then E2E)

---

## Files to Create

| File | Description |
|------|-------------|
| `database/migrations/YYYY_MM_DD_add_global_approval_fields_to_vendors_table.php` | Migration |
| `app/Http/Middleware/EnsureUserIsAdmin.php` | Admin middleware |
| `app/Http/Controllers/Admin/GlobalVendorApprovalController.php` | Admin controller |
| `app/Notifications/GlobalVendorRequestNotification.php` | Notification |
| `app/Notifications/GlobalVendorApprovedNotification.php` | Notification |
| `app/Notifications/GlobalVendorRejectedNotification.php` | Notification |
| `resources/js/Pages/Admin/GlobalVendorRequests/Index.vue` | Admin page |
| `tests/Feature/GlobalVendorApprovalTest.php` | Feature tests |
| `tests/e2e/global-vendor-approval.spec.ts` | E2E tests |

## Files to Modify

| File | Changes |
|------|---------|
| `app/Models/Vendor.php` | Add new fields, casts, helper methods |
| `app/Http/Controllers/VendorController.php` | Update store/update logic |
| `resources/js/Pages/Vendors/Create.vue` | Add global request option |
| `resources/js/Pages/Vendors/Edit.vue` | Add global request option (if local) |
| `resources/js/Pages/Vendors/Show.vue` | Display approval status |
| `routes/web.php` | Add admin routes |
| `bootstrap/app.php` or `app/Http/Kernel.php` | Register admin middleware |

---

## Estimated Effort

| Phase | Estimated Time |
|-------|----------------|
| Phase 1: Database | 30 min |
| Phase 2: Notifications | 45 min |
| Phase 3: Backend Controllers | 1 hour |
| Phase 4: Routes & Middleware | 20 min |
| Phase 5: Frontend | 1.5 hours |
| Phase 6: Visibility Rules | 15 min |
| Phase 7: Authorization | 15 min |
| Phase 8: Tests | 1.5 hours |
| **Total** | **~6 hours** |

---

## Questions/Clarifications Needed

1. **Location Selection**: When a non-admin user requests global status, which location should the vendor be tied to? Options:
   - The user's primary/first location
   - Allow user to select from their locations
   - Require user to specify a location
   it should be tied to the location they clicked the create vendor button from

2. **Re-request After Rejection**: Should users be able to re-request global status after rejection? If yes, should there be a cooldown period?
no, they should not be able to re-request global status after rejection

3. **Admin Dashboard Integration**: Should pending requests appear on the main admin dashboard, or only on a dedicated page?
main admin dashboard

4. **Editing Pending Vendors**: Can the requesting user edit the vendor details while it's pending approval?
yes

---

## Approval Required

Please review this implementation plan and confirm:

1. ✅ The workflow meets your requirements
2. ✅ The phase breakdown is acceptable
3. ✅ Any clarifications needed for the questions above

Once approved, I will begin implementation starting with Phase 1 (Database Changes).

