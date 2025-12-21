# Notification System Improvements Plan

## Executive Summary

This document outlines the implementation plan to address three critical issues in the TIMS notification system:
1. Email notifications not being sent
2. Missing deep links in notifications
3. Notifications not being auto-resolved when underlying issues are addressed

---

## 1. Current State Analysis

### 1.1 Notification Infrastructure

**Models & Database:**
- `NotificationPreference` model stores user preferences per notification type and location
- Uses Laravel's built-in `notifications` table (UUID primary key, morphs for notifiable, JSON data, read_at timestamp)
- User model uses Laravel's `Notifiable` trait

**Notification Classes (14 total in `app/Notifications/`):**
| Notification | Entity | Has Email Template |
|-------------|--------|-------------------|
| AccessRequestNotification | AccessRequest | ✅ |
| CheckoutOverdueNotification | ItemCheckout | ✅ |
| GlobalVendorApprovedNotification | Vendor | ✅ |
| GlobalVendorRejectedNotification | Vendor | ✅ |
| GlobalVendorRequestNotification | Vendor | ✅ |
| LocationMemberInvitationNotification | Invitation | ✅ |
| LowStockNotification | Item | ✅ |
| TransferApprovedNotification | Transfer | ✅ |
| TransferRejectedNotification | Transfer | ✅ |
| TransferRequestNotification | Transfer | ✅ |
| TrustBalanceAdjustmentApprovedNotification | TrustBalanceAdjustmentRequest | ✅ |
| TrustBalanceAdjustmentRejectedNotification | TrustBalanceAdjustmentRequest | ✅ |
| TrustBalanceAdjustmentRequestNotification | TrustBalanceAdjustmentRequest | ✅ |
| TrustRequestNotification | TrustRelationship | ✅ |

**Channel Selection Logic:**
Each notification checks `NotificationPreference::shouldNotify()` to determine which channels to use:
- `'database'` for in-app notifications
- `'mail'` for email notifications

### 1.2 Email Infrastructure Status

**Current Configuration:**
- Default mailer: `log` (emails are logged, not sent)
- `.env.example` shows `MAIL_MAILER=log`
- `config/mail.php` supports: smtp, ses, mailgun, postmark, resend, sendmail

**Issue:** Email templates exist and are properly implemented in `toMail()` methods, but the mail driver is set to `log`, so emails are written to the log file instead of being delivered.

### 1.3 Queue Configuration

- Default queue: `database`
- All notifications implement `ShouldQueue` for async processing
- Queue worker must be running for notifications to be processed

### 1.4 Deep Links Status

**Current State:**
- Email templates include action links via `->action()` method
- Database notifications (`toArray()`) include entity IDs but **NO `url` or `link` field**
- Frontend (`Notifications/Index.vue`) displays message only, no clickable link to entity

**Example of missing link in `toArray()`:**
```php
// TransferRequestNotification::toArray()
return [
    'type' => 'transfer_request',
    'transfer_id' => $this->transfer->id,
    // ... but no 'url' field!
];
```

### 1.5 Auto-Resolution Status

**Current State:**
- When entities are resolved (e.g., transfer approved, access request processed), no notifications are cleared
- Related notifications remain in `unread` state indefinitely
- Controllers update entity status but don't touch notifications

---

## 2. Proposed Changes

### 2.1 Email Notifications Implementation

**Problem:** Emails are configured to log only, not actually sent.

**Solution:**

#### A. Environment Configuration Update
Update `.env.example` with production-ready email settings:

```env
# Development (Mailpit/MailHog for local testing)
MAIL_MAILER=smtp
MAIL_HOST=localhost
MAIL_PORT=1025
MAIL_USERNAME=null
MAIL_PASSWORD=null
MAIL_ENCRYPTION=null
MAIL_FROM_ADDRESS="noreply@tims.local"
MAIL_FROM_NAME="${APP_NAME}"

# Production options documented:
# For AWS SES: MAIL_MAILER=ses
# For Mailgun: MAIL_MAILER=mailgun
# For SMTP: MAIL_MAILER=smtp
```

#### B. Documentation
Create setup documentation for:
- Local development with Mailpit
- Production setup with common providers (SES, Mailgun, Postmark)
- Queue worker requirements

#### C. Queue Processing
Ensure queue worker is documented for production:
```bash
php artisan queue:work --queue=default
```

**Files to modify:**
- `.env.example` - Add email configuration documentation
- Update any deployment/setup documentation

**No code changes required** - email templates already exist and work correctly.

---

### 2.2 Deep Links Implementation

**Problem:** In-app notifications don't include clickable links to the related entity.

**Solution:**

#### A. Backend: Add `url` field to all notification `toArray()` methods

Each notification needs a `url` field that points to the relevant page:

| Notification | URL Format |
|-------------|-----------|
| AccessRequestNotification | `/locations/{location_id}/access-requests` |
| CheckoutOverdueNotification | `/locations/{location_id}/items/{item_id}` |
| GlobalVendorApprovedNotification | `/locations/{location_id}/vendors/{vendor_id}` |
| GlobalVendorRejectedNotification | `/locations/{location_id}/vendors/{vendor_id}` |
| GlobalVendorRequestNotification | `/admin/global-vendor-requests` |
| LocationMemberInvitationNotification | `/locations/browse` or invitation link |
| LowStockNotification | `/locations/{location_id}/items/{item_id}` |
| TransferApprovedNotification | `/locations/{location_id}/transfers/{transfer_id}` |
| TransferRejectedNotification | `/locations/{location_id}/transfers/{transfer_id}` |
| TransferRequestNotification | `/locations/{dest_location_id}/transfers/{transfer_id}` |
| TrustBalanceAdjustmentApprovedNotification | `/locations/{location_id}/trust-accounts` |
| TrustBalanceAdjustmentRejectedNotification | `/locations/{location_id}/trust-accounts` |
| TrustBalanceAdjustmentRequestNotification | `/locations/{counterparty_id}/trust-balance-adjustment-requests` |
| TrustRequestNotification | `/locations/{trusted_location_id}/trust-relationships` |

**Example change for `TransferRequestNotification`:**
```php
public function toArray(object $notifiable): array
{
    return [
        'type' => 'transfer_request',
        'transfer_id' => $this->transfer->id,
        // ... existing fields ...
        'url' => '/locations/' . $this->transfer->destination_location_id . '/transfers/' . $this->transfer->id,
        'title' => 'New Transfer Request',  // Also add title for consistency
    ];
}
```

#### B. Frontend: Update Notifications/Index.vue

Update the notification display to include clickable links:

```vue
<template>
    <!-- ... -->
    <div v-for="notification in notifications.data" :key="notification.id" class="border rounded-lg p-4">
        <div class="flex items-start justify-between">
            <div class="flex-1">
                <Link
                    v-if="notification.data.url"
                    :href="notification.data.url"
                    class="font-medium text-indigo-600 hover:text-indigo-900"
                    @click="markAsRead(notification.id)"
                >
                    {{ notification.data.title || 'Notification' }}
                </Link>
                <p v-else class="font-medium">{{ notification.data.title || 'Notification' }}</p>
                <!-- ... rest of template ... -->
            </div>
        </div>
    </div>
</template>
```

**Files to modify:**
- All 14 notification classes in `app/Notifications/`
- `resources/js/Pages/Notifications/Index.vue`

---

### 2.3 Auto-Resolution of Notifications

**Problem:** Notifications persist even after the underlying issue is resolved.

**Solution:** Create a service to clear related notifications when entities are resolved.

#### A. Create NotificationService

```php
// app/Services/NotificationService.php
namespace App\Services;

use Illuminate\Support\Facades\DB;

class NotificationService
{
    /**
     * Mark notifications as read for a specific entity.
     *
     * @param string $notificationType Full class name of notification
     * @param string $entityIdField Field name in notification data (e.g., 'transfer_id')
     * @param int|string $entityId The entity ID to match
     */
    public static function resolveForEntity(
        string $notificationType,
        string $entityIdField,
        int|string $entityId
    ): int {
        return DB::table('notifications')
            ->where('type', $notificationType)
            ->whereNull('read_at')
            ->whereRaw("JSON_EXTRACT(data, '$.{$entityIdField}') = ?", [$entityId])
            ->update(['read_at' => now()]);
    }

    /**
     * Delete notifications for a specific entity.
     */
    public static function deleteForEntity(
        string $notificationType,
        string $entityIdField,
        int|string $entityId
    ): int {
        return DB::table('notifications')
            ->where('type', $notificationType)
            ->whereRaw("JSON_EXTRACT(data, '$.{$entityIdField}') = ?", [$entityId])
            ->delete();
    }
}
```

#### B. Integration Points

Call `NotificationService::resolveForEntity()` in the following locations:

| Action | Controller Method | Notification to Clear |
|--------|------------------|----------------------|
| Transfer approved | `TransferController::approve()` | TransferRequestNotification |
| Transfer rejected | `TransferController::reject()` | TransferRequestNotification |
| Transfer completed | `TransferController::complete()` | TransferRequestNotification |
| Access request approved | `AccessRequestController::approve()` | AccessRequestNotification |
| Access request rejected | `AccessRequestController::reject()` | AccessRequestNotification |
| Trust request approved | `TrustRelationshipController::approve()` | TrustRequestNotification |
| Trust request rejected | `TrustRelationshipController::reject()` | TrustRequestNotification |
| Balance adjustment approved | `TrustBalanceAdjustmentRequestController::approve()` | TrustBalanceAdjustmentRequestNotification |
| Balance adjustment rejected | `TrustBalanceAdjustmentRequestController::reject()` | TrustBalanceAdjustmentRequestNotification |
| Item restocked (above threshold) | `ItemController::update()` | LowStockNotification |
| Checkout returned | `ItemCheckoutController::return()` | CheckoutOverdueNotification |
| Global vendor approved | `GlobalVendorApprovalController::approve()` | GlobalVendorRequestNotification |
| Global vendor rejected | `GlobalVendorApprovalController::reject()` | GlobalVendorRequestNotification |

**Example integration in `TransferController::approve()`:**
```php
use App\Services\NotificationService;
use App\Notifications\TransferRequestNotification;

// After successful approval:
NotificationService::resolveForEntity(
    TransferRequestNotification::class,
    'transfer_id',
    $transfer->id
);
```

**Files to create:**
- `app/Services/NotificationService.php`

**Files to modify:**
- `app/Http/Controllers/TransferController.php`
- `app/Http/Controllers/AccessRequestController.php`
- `app/Http/Controllers/TrustRelationshipController.php`
- `app/Http/Controllers/TrustBalanceAdjustmentRequestController.php`
- `app/Http/Controllers/ItemController.php`
- `app/Http/Controllers/ItemCheckoutController.php`
- `app/Http/Controllers/Admin/GlobalVendorApprovalController.php`

---

## 3. New Dependencies

### 3.1 Email Infrastructure (Production)

Choose ONE of the following email providers:

| Provider | Laravel Package | Cost |
|----------|----------------|------|
| AWS SES | Built-in | ~$0.10/1000 emails |
| Mailgun | `symfony/mailgun-mailer` | Free tier: 5000/month |
| Postmark | `symfony/postmark-mailer` | $1.25/1000 emails |
| Resend | `resend/resend-laravel` | Free tier: 3000/month |
| SMTP (any) | Built-in | Varies |

**Recommended for development:** Mailpit (Docker) or Laravel Herd's built-in mail testing.

### 3.2 Queue Worker (Required for Email)

Emails are queued via `ShouldQueue`. Ensure queue worker runs in production:

```bash
# Supervisor config or systemd service needed
php artisan queue:work --queue=default --tries=3
```

---

## 4. Implementation Order

### Phase 1: Deep Links (Low Risk, High Value)
1. Update all 14 notification classes with `url` and `title` fields
2. Update frontend `Notifications/Index.vue` to display clickable links
3. Test each notification type manually

### Phase 2: Auto-Resolution (Medium Risk, High Value)
1. Create `NotificationService` with helper methods
2. Integrate into `TransferController` (most common use case)
3. Extend to other controllers
4. Add tests for notification resolution

### Phase 3: Email Infrastructure (Requires Infrastructure)
1. Document email configuration options
2. Set up development email testing (Mailpit)
3. Configure production email provider
4. Verify queue worker is running
5. Test end-to-end email delivery

---

## 5. Risks and Considerations

### 5.1 Technical Risks

| Risk | Mitigation |
|------|------------|
| JSON querying may be slow on large datasets | Add database index on notification type |
| Email provider rate limits | Use queue with delays, implement rate limiting |
| Queue worker not running | Add monitoring/alerts for queue health |

### 5.2 User Experience Considerations

- **Notification overload**: Consider adding notification grouping/bundling
- **Email frequency**: Consider digest emails vs. immediate notifications
- **Read state sync**: Clicking deep link should mark notification as read

### 5.3 Database Considerations

For MySQL/MariaDB, the `JSON_EXTRACT` query works natively. For SQLite (testing), ensure version supports JSON functions. For PostgreSQL, use `->` operator instead.

**Cross-database compatible approach:**
```php
// For better compatibility, consider storing entity_type and entity_id as columns
// This would require a migration but improves query performance
```

---

## 6. Testing Plan

### 6.1 Unit Tests
- Test `NotificationService::resolveForEntity()` marks correct notifications
- Test `NotificationService::deleteForEntity()` removes correct notifications
- Test notification `toArray()` includes `url` field

### 6.2 Feature Tests
- Test notification is cleared when transfer is approved
- Test notification is cleared when access request is processed
- Test email is sent when preference is enabled
- Test deep link navigation works

### 6.3 Manual Testing Checklist
- [ ] Create transfer request → notification appears → approve → notification cleared
- [ ] Request location access → notification appears → approve → notification cleared
- [ ] Low stock triggers → notification with link → restock → notification cleared
- [ ] Email received when enabled (with Mailpit)

---

## 7. Estimated Effort

| Task | Effort |
|------|--------|
| Deep links in notifications (backend) | 2-3 hours |
| Deep links in frontend | 1 hour |
| NotificationService creation | 1 hour |
| Integration in all controllers | 3-4 hours |
| Email documentation | 1 hour |
| Testing | 2-3 hours |
| **Total** | **10-13 hours** |

---

## 8. Approval Checklist

Please review and approve:

- [ ] Phase 1: Deep Links implementation approach
- [ ] Phase 2: Auto-Resolution implementation approach
- [ ] Phase 3: Email infrastructure recommendations
- [ ] Implementation order (Phases 1 → 2 → 3)
- [ ] Database query approach for notification resolution

---

*Document prepared for review. Awaiting approval before implementation.*

