# Notification Error Handling Documentation

## Overview

The TIMS notification system includes comprehensive error handling to ensure resilience and proper failure tracking. This implementation prevents individual notification failures from blocking other pending notifications and provides detailed logging for debugging.

## Key Features

### 1. Error Isolation
- Individual notification failures don't block other notifications in a batch
- Try-catch blocks wrap all notification sending logic
- Failed notifications are logged but don't crash the application

### 2. Comprehensive Logging
- Dedicated `notifications` log channel in `storage/logs/notifications.log`
- Detailed error information including:
  - Notification class name and type
  - Recipient information (user ID, email)
  - Error message and stack trace
  - Notification data/payload
  - Timestamp and context

### 3. Automatic Retry Configuration
- **Retry attempts**: 3 attempts per notification
- **Backoff strategy**: 60s, 300s (5min), 900s (15min)
- **Timeout**: 120 seconds per attempt
- Failed jobs are recorded in Laravel's `failed_jobs` table

## Implementation Details

### Notification Classes

All queued notification classes use the `HandlesNotificationFailures` trait:

```php
use App\Notifications\Concerns\HandlesNotificationFailures;

class LowStockNotification extends Notification implements ShouldQueue
{
    use Queueable, HandlesNotificationFailures;
    
    // ... notification implementation
}
```

The trait provides:
- `failed()` method for handling job failures
- Retry configuration (`$tries`, `$backoff`, `$timeout`)
- Automatic error logging with detailed context
- Notification data extraction for debugging

### Bulk Notification Sending

Commands and controllers that send notifications in bulk include error handling:

```php
foreach ($managers as $manager) {
    try {
        $manager->notify(new TransferRequestNotification($transfer, $approvalType));
    } catch (\Throwable $e) {
        \Log::channel('notifications')->error('Failed to send notification', [
            'transfer_id' => $transfer->id,
            'manager_id' => $manager->id,
            'error' => $e->getMessage(),
        ]);
    }
}
```

This ensures that if one notification fails, the remaining notifications continue to be processed.

### Affected Files

**Notification Classes** (14 classes updated):
- `LowStockNotification`
- `CheckoutOverdueNotification`
- `TransferRequestNotification`
- `TransferApprovedNotification`
- `TransferRejectedNotification`
- `TrustRequestNotification`
- `LocationJoinRequestNotification`
- `AccessRequestNotification`
- `GlobalVendorApprovedNotification`
- `GlobalVendorRejectedNotification`
- `GlobalVendorRequestNotification`
- `TrustBalanceAdjustmentApprovedNotification`
- `TrustBalanceAdjustmentRejectedNotification`
- `TrustBalanceAdjustmentRequestNotification`

**Commands**:
- `GenerateLowStockNotifications`
- `GenerateOverdueCheckoutNotifications`

**Controllers**:
- `TransferController`
- `LocationMemberInvitationController`
- `TrustBalanceAdjustmentRequestController`
- `TrustInvitationController`

## Monitoring and Debugging

### Notification Error Monitor Service

Use the `NotificationErrorMonitor` service to track notification health:

```php
$monitor = new \App\Services\NotificationErrorMonitor();

// Check system health
$health = $monitor->checkHealth();
// Returns: status, recent_failures, pending_jobs, oldest_pending_job_age

// Get recent failures
$failures = $monitor->getRecentFailures(50);

// Get failure statistics by type
$stats = $monitor->getFailureStatsByType(7); // Last 7 days
```

### Viewing Logs

```bash
# View notification-specific logs
tail -f storage/logs/notifications.log

# View all Laravel logs
tail -f storage/logs/laravel.log
```

### Checking Failed Jobs

```bash
# List failed jobs
php artisan queue:failed

# Retry all failed jobs
php artisan queue:retry all

# Retry specific job
php artisan queue:retry {job-id}

# Clear all failed jobs
php artisan queue:flush
```

## Testing

Comprehensive tests verify error handling behavior:

```bash
# Run all notification error handling tests
php artisan test --filter=NotificationErrorHandling

# Run specific test
php artisan test --filter=test_notification_failures_are_logged
```

### Test Coverage

- ✅ Notification failures are logged with full context
- ✅ Failed notifications don't block other notifications
- ✅ Retry configuration is properly set
- ✅ Notification data is extracted for logging
- ✅ Bulk notification commands continue after individual failures
- ✅ Monitoring service provides accurate health metrics

## Best Practices

1. **Always use try-catch** when sending notifications in loops
2. **Log errors** to the `notifications` channel for easier debugging
3. **Monitor failed_jobs table** regularly in production
4. **Set up alerts** for high failure rates using the monitoring service
5. **Review notification logs** when debugging delivery issues

## Production Deployment

### Queue Worker Configuration

Update your supervisor configuration to handle retries:

```ini
[program:tims-queue-worker]
command=php /path/to/tims/artisan queue:work --tries=3 --timeout=120 --backoff=60,300,900
autostart=true
autorestart=true
```

### Monitoring Setup

Consider setting up automated monitoring:

```php
// In a scheduled command
$monitor = new \App\Services\NotificationErrorMonitor();
$health = $monitor->checkHealth();

if ($health['status'] === 'unhealthy') {
    // Send alert to administrators
    \Log::critical('Notification system unhealthy', $health);
}
```

## Troubleshooting

### High Failure Rate

1. Check `storage/logs/notifications.log` for error patterns
2. Verify mail server configuration if email notifications are failing
3. Check database connectivity
4. Review notification preferences settings

### Notifications Not Being Sent

1. Ensure queue worker is running: `ps aux | grep queue:work`
2. Check for pending jobs: `DB::table('jobs')->count()`
3. Review failed jobs: `php artisan queue:failed`
4. Verify notification preferences allow the notification type

### Performance Issues

1. Monitor queue depth: `DB::table('jobs')->count()`
2. Check oldest pending job age using the monitoring service
3. Consider increasing queue worker processes
4. Review retry backoff strategy if too aggressive

