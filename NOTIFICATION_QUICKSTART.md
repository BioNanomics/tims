# Notification System Quick Start Guide

## Getting Started in 3 Steps

### 1. Start the Queue Worker

The queue worker processes notifications in the background. You must have this running for notifications to be delivered.

```bash
# Option A: Use the provided script (recommended)
./start-queue.sh

# Option B: Run directly with artisan
php artisan queue:work --tries=3 --timeout=90
```

**Important**: Keep this terminal window open while testing. The queue worker must be running for notifications to be processed.

### 2. Generate Test Notifications

Create low stock notifications for existing items that are below their restock threshold:

```bash
# In a new terminal window
php artisan notifications:generate-low-stock
```

This will:
- Find all items with low stock (quantity_on_hand ≤ restock_threshold)
- Send notifications to managers and admins of each location
- Show you a summary of notifications sent

### 3. View Notifications in the App

1. Log in to the TIMS application
2. Look for the bell icon in the top navigation bar
3. Click the bell to see your notifications
4. Click on a notification to mark it as read and navigate to the relevant page

## Common Commands

```bash
# Start queue worker
./start-queue.sh

# Generate low stock notifications
php artisan notifications:generate-low-stock

# View failed queue jobs
php artisan queue:failed

# Retry failed jobs
php artisan queue:retry all

# Clear all failed jobs
php artisan queue:flush

# Check queue status (in tinker)
php artisan tinker
>>> DB::table('jobs')->count()
>>> DB::table('failed_jobs')->count()
```

## Testing Individual Notifications

Use Laravel Tinker to send test notifications:

```bash
php artisan tinker
```

```php
// Get a user
$user = App\Models\User::first();

// Low stock notification
$item = App\Models\Item::first();
$user->notify(new App\Notifications\LowStockNotification($item));

// Transfer request notification
$transfer = App\Models\Transfer::first();
$user->notify(new App\Notifications\TransferRequestNotification($transfer));

// Check notifications
$user->notifications;
$user->unreadNotifications;
$user->unreadNotifications->count();

// Mark as read
$user->unreadNotifications->markAsRead();
```

## Troubleshooting

### Notifications not appearing?

1. **Check if queue worker is running**
   ```bash
   ps aux | grep "queue:work"
   ```
   If nothing shows up, start the queue worker with `./start-queue.sh`

2. **Check for failed jobs**
   ```bash
   php artisan queue:failed
   ```
   If you see failed jobs, check the error message and retry with:
   ```bash
   php artisan queue:retry all
   ```

3. **Check Laravel logs**
   ```bash
   tail -f storage/logs/laravel.log
   ```

4. **Verify database connection**
   Make sure your `.env` file has correct database credentials

### Queue worker keeps stopping?

For development, you need to manually restart the queue worker when you make code changes. For production, use a process monitor like Supervisor (see NOTIFICATIONS.md for configuration).

## What's Next?

- Read the full [NOTIFICATIONS.md](NOTIFICATIONS.md) for detailed documentation
- Check out the notification classes in `app/Notifications/`
- Review the API endpoints in `routes/api.php`
- Explore the frontend components in `resources/js/components/Notifications/`

## Quick Reference

| Notification Type | Trigger | Recipients |
|------------------|---------|------------|
| Low Stock | Item quantity ≤ threshold | Location managers/admins |
| Transfer Request | Transfer created | Destination location managers/admins |
| Transfer Approved | Transfer approved | Source location managers/admins |
| Transfer Rejected | Transfer rejected | Source location managers/admins |
| Access Request | User requests access | Location managers/admins |
| Checkout Overdue | Checkout past due date | User who checked out item |
| Trust Request | Trust relationship requested | Requested location managers/admins |
| Global Vendor Request | Vendor global request | System administrators |
| Global Vendor Approved | Request approved | Requesting user |
| Global Vendor Rejected | Request rejected | Requesting user |
| Member Invitation | User invited to location | Invited user |
| Trust Balance Adjustment Request | Adjustment requested | Counterparty location managers/admins |
| Trust Balance Adjustment Approved | Adjustment approved | Requesting location managers/admins |
| Trust Balance Adjustment Rejected | Adjustment rejected | Requesting location managers/admins |

