# TIMS Notification System

## Overview

The TIMS notification system provides real-time in-app notifications for various events throughout the application. Notifications are queued for asynchronous processing and delivered to users based on their roles and permissions.

## Notification Types

### 1. Low Stock Notifications

TIMS implements a two-tier low stock notification system to balance immediate awareness with reduced notification fatigue:

#### 1a. Immediate Low Stock Alert (Real-time)
- **Trigger**: Sent immediately when an item's `quantity_on_hand` first drops to or below its `restock_threshold`
- **Frequency**: Once per item per low-stock episode (no repeats until restocked above threshold)
- **Recipients**: Location inventory managers and admins for the affected item's location
- **Data**: Single item details (name, SKU, current quantity, threshold, location)
- **Implementation**: Triggered automatically via `Item::checkAndNotifyLowStock()` after any quantity adjustment
- **Tracking**: Uses `last_low_stock_notification_sent_at` timestamp to prevent duplicate notifications
- **Reset**: Timestamp is cleared when item is restocked above threshold, allowing new notifications for future low-stock episodes

#### 1b. Weekly Low Stock Summary (Batch)
- **Trigger**: Sent every Monday at 8:00 AM via scheduled command
- **Frequency**: Weekly, only if there are items below threshold
- **Recipients**: Location inventory managers and admins (grouped by location)
- **Data**: Tabular summary of ALL low stock items per location with columns for:
  - Item name
  - SKU
  - Current quantity
  - Restock threshold
  - Days below threshold
- **Implementation**: `notifications:generate-weekly-low-stock-summary` command
- **Purpose**: Provides consolidated weekly overview to prevent notification overload while maintaining inventory oversight

### 2. Transfer Request Notifications
- **Trigger**: When a transfer or loan request is created
- **Recipients**: Managers and admins of the destination location
- **Data**: Transfer details, source/destination locations, quantity requested

### 3. Transfer Approved Notifications
- **Trigger**: When a transfer request is approved
- **Recipients**: Managers and admins of the source location
- **Data**: Transfer details, approved quantity, destination location

### 4. Transfer Rejected Notifications
- **Trigger**: When a transfer request is rejected
- **Recipients**: Managers and admins of the source location
- **Data**: Transfer details, destination location

### 5. Access Request Notifications
- **Trigger**: When a user requests access to a location
- **Recipients**: Location managers and admins
- **Data**: User details, location info

### 6. Checkout Overdue Notifications
- **Trigger**: When a checkout becomes overdue
- **Recipients**: The user who checked out the item
- **Data**: Item details, expected return date, days overdue

### 7. Trust Request Notifications
- **Trigger**: When a location requests a trust relationship
- **Recipients**: Managers and admins of the requested location
- **Data**: Requester location details

### 8. Global Vendor Request Notifications
- **Trigger**: When a user requests to make a vendor global
- **Recipients**: System administrators
- **Data**: Vendor details, requesting user and location

### 9. Global Vendor Approved Notifications
- **Trigger**: When a global vendor request is approved
- **Recipients**: The user who requested the global vendor
- **Data**: Vendor details, reviewer info, approval notes

### 10. Global Vendor Rejected Notifications
- **Trigger**: When a global vendor request is rejected
- **Recipients**: The user who requested the global vendor
- **Data**: Vendor details, reviewer info, rejection notes

### 11. Location Member Invitation Notifications
- **Trigger**: When a user is invited to join a location
- **Recipients**: The invited user
- **Data**: Location details, inviter info, role, invitation URL

### 12. Trust Balance Adjustment Request Notifications
- **Trigger**: When a trust balance adjustment is requested
- **Recipients**: Managers and admins of the counterparty location
- **Data**: Adjustment amount, type (credit/debit), description

### 13. Trust Balance Adjustment Approved Notifications
- **Trigger**: When a trust balance adjustment is approved
- **Recipients**: Managers and admins of the requesting location
- **Data**: Adjustment details, counterparty location

### 14. Trust Balance Adjustment Rejected Notifications
- **Trigger**: When a trust balance adjustment is rejected
- **Recipients**: Managers and admins of the requesting location
- **Data**: Adjustment details, counterparty location

### 15. Shopping List Notifications

TIMS implements a two-tier shopping list notification system to ensure timely awareness of upcoming and overdue purchases:

#### 15a. Urgent Shopping List Item Notification (Real-time)
- **Trigger**: Sent immediately when a new shopping list item is created with a `needed_by` date within 7 days or less
- **Frequency**: Once per item at creation time
- **Recipients**: Location inventory managers and admins for the item's location
- **Data**: Item details (name, quantity, vendor, product URL, notes), needed_by date, days until needed
- **Implementation**: Triggered automatically in `ShoppingListController::store()` when item is created
- **Purpose**: Provides immediate awareness of urgent purchasing needs

#### 15b. Daily Shopping List Summary (Batch)
- **Trigger**: Sent every day at 8:00 AM via scheduled command
- **Frequency**: Daily, only if there are items needed within 7 days or overdue
- **Recipients**: Location inventory managers and admins (grouped by location)
- **Data**: Tabular summary of ALL shopping list items per location with:
  - Item name
  - Quantity needed
  - Vendor
  - Needed by date
  - Status (overdue, due today, due in X days)
  - Product URL (if available)
- **Implementation**: `notifications:generate-daily-shopping-list-summary` command
- **Purpose**: Provides consolidated daily overview of all upcoming and overdue shopping list items

## Scheduled Tasks

TIMS uses Laravel's task scheduler to send periodic notifications. The scheduler is configured in `routes/console.php`.

### Weekly Low Stock Summary
- **Schedule**: Every Monday at 8:00 AM
- **Command**: `notifications:generate-weekly-low-stock-summary`
- **Purpose**: Sends consolidated low stock summaries to location managers

### Overdue Checkout Notifications
- **Schedule**: Daily at 8:00 AM
- **Command**: `notifications:generate-overdue-checkouts`
- **Purpose**: Notifies users about overdue item checkouts

### Daily Shopping List Summary
- **Schedule**: Daily at 8:00 AM
- **Command**: `notifications:generate-daily-shopping-list-summary`
- **Purpose**: Sends consolidated shopping list summaries to location managers for items needed within 7 days or overdue

To run the scheduler in development:

```bash
php artisan schedule:work
```

For production, add this to your crontab:

```bash
* * * * * cd /path/to/tims && php artisan schedule:run >> /dev/null 2>&1
```

## Queue Configuration

Notifications are processed asynchronously using Laravel's queue system. The queue configuration is in `config/queue.php`.

### Starting the Queue Worker

To process notifications, you need to run the queue worker:

```bash
# Using the provided script
chmod +x start-queue.sh
./start-queue.sh

# Or directly with artisan
php artisan queue:work --tries=3 --timeout=90
```

### Production Deployment

For production, use a process monitor like Supervisor to keep the queue worker running:

```ini
[program:tims-queue-worker]
process_name=%(program_name)s_%(process_num)02d
command=php /path/to/tims/artisan queue:work --sleep=3 --tries=3 --max-time=3600
autostart=true
autorestart=true
stopasgroup=true
killasgroup=true
user=www-data
numprocs=2
redirect_stderr=true
stdout_logfile=/path/to/tims/storage/logs/queue-worker.log
stopwaitsecs=3600
```

## Testing Notifications

### Generate Weekly Low Stock Summary

To test the weekly low stock summary notification:

```bash
php artisan notifications:generate-weekly-low-stock-summary
```

This command will:
1. Find all items where quantity_on_hand ≤ restock_threshold
2. Group items by location
3. Send a consolidated summary notification to managers and admins of each location
4. Display a summary of notifications sent

### Generate Daily Shopping List Summary

To test the daily shopping list summary notification:

```bash
php artisan notifications:generate-daily-shopping-list-summary
```

This command will:
1. Find all shopping list items where needed_by is within 7 days or overdue
2. Group items by location
3. Send a consolidated summary notification to managers and admins of each location
4. Display a summary of notifications sent

### Test Immediate Low Stock Notifications

Immediate low stock notifications are triggered automatically when an item's quantity is adjusted.
To test this functionality:

1. Adjust an item's quantity to or below its restock threshold
2. The system will automatically send an immediate notification (once per low-stock episode)
3. Check the notification log at `storage/logs/notifications.log`

You can also manually trigger the check in Tinker:

```bash
php artisan tinker
```

```php
$item = App\Models\Item::find(1);
$item->checkAndNotifyLowStock();
```

### Test Urgent Shopping List Notifications

Urgent shopping list notifications are triggered automatically when a shopping list item is created with a needed_by date within 7 days.
To test this functionality:

1. Create a shopping list item with a `needed_by` date within the next 7 days
2. The system will automatically send an urgent notification to location managers and admins
3. Check the notification log at `storage/logs/notifications.log`

You can also manually trigger the notification in Tinker:

```bash
php artisan tinker
```

```php
$item = App\Models\ShoppingListItem::first();
$location = $item->location;
$recipients = $location->users()->wherePivotIn('role', ['admin', 'inventory_manager'])->get();
Notification::send($recipients, new App\Notifications\UrgentShoppingListItemNotification($item));
```

### Manual Testing

You can manually trigger notifications in Tinker:

```bash
php artisan tinker
```

```php
// Low stock notification
$item = App\Models\Item::first();
$user = App\Models\User::first();
$user->notify(new App\Notifications\LowStockNotification($item));

// Check notifications
$user->notifications;
$user->unreadNotifications;
```

## API Endpoints

### Get User Notifications
```
GET /api/notifications
```

Returns all notifications for the authenticated user.

### Mark Notification as Read
```
POST /api/notifications/{id}/read
```

Marks a specific notification as read.

### Mark All Notifications as Read
```
POST /api/notifications/mark-all-read
```

Marks all notifications for the authenticated user as read.

## Frontend Integration

The notification system is integrated with the React frontend through:

1. **NotificationContext**: Provides notification state and actions
2. **NotificationBell**: Displays unread count and notification dropdown
3. **Real-time Updates**: Polls for new notifications every 30 seconds

### Using Notifications in Components

```jsx
import { useNotifications } from '@/contexts/NotificationContext';

function MyComponent() {
  const { notifications, unreadCount, markAsRead, markAllAsRead } = useNotifications();
  
  // Display notifications
  // ...
}
```

## Notification Data Structure

All notifications include the following standard fields:

- `id`: Unique notification ID
- `type`: Notification type identifier
- `title`: Human-readable notification title
- `message`: Detailed notification message
- `url`: Link to the relevant resource
- `read_at`: Timestamp when notification was read (null if unread)
- `created_at`: Timestamp when notification was created

Additional fields vary by notification type.

## Troubleshooting

### Notifications Not Being Sent

1. Check if the queue worker is running:
   ```bash
   ps aux | grep "queue:work"
   ```

2. Check the queue table for pending jobs:
   ```bash
   php artisan queue:failed
   ```

3. Check Laravel logs:
   ```bash
   tail -f storage/logs/laravel.log
   ```

### Failed Jobs

View failed jobs:
```bash
php artisan queue:failed
```

Retry failed jobs:
```bash
php artisan queue:retry all
```

Clear failed jobs:
```bash
php artisan queue:flush
```

## Development

### Creating New Notifications

1. Generate a new notification:
   ```bash
   php artisan make:notification MyNotification
   ```

2. Implement the notification class:
   - Define `via()` method to specify channels (database, mail, etc.)
   - Implement `toArray()` method with required fields (type, title, message, url)
   - Add any additional data fields needed

3. Send the notification:
   ```php
   $user->notify(new MyNotification($data));
   // or
   Notification::send($users, new MyNotification($data));
   ```

4. Update this documentation with the new notification type.

