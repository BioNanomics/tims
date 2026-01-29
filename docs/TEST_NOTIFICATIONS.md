# Testing Notifications

This guide explains how to send test notifications using the custom `notification:test` command.

## Quick Start

### List Available Notification Types

```bash
php artisan notification:test --list
```

This will show all 17 available notification types:
- `low_stock`
- `transfer_request`
- `transfer_approved`
- `transfer_rejected`
- `access_request`
- `checkout_overdue`
- `trust_request`
- `global_vendor_request`
- `global_vendor_approved`
- `global_vendor_rejected`
- `member_invitation`
- `trust_balance_adjustment_request`
- `trust_balance_adjustment_approved`
- `trust_balance_adjustment_rejected`
- `weekly_low_stock_summary`
- `shopping_list_summary`
- `shopping_list_urgent`

### Send a Test Notification

**Interactive Mode** (will prompt you to choose):
```bash
php artisan notification:test
```

**Direct Mode** (specify the type):
```bash
php artisan notification:test low_stock
```

**Specify User** (send to a specific user):
```bash
php artisan notification:test low_stock --user=1
```

If you don't specify a user, the command will send the notification to the first user in the database.

## How It Works

The command will:

1. **Find or Create Test Data**: If the required data doesn't exist (e.g., an item for low stock notification), the command will create test data automatically.

2. **Send the Notification**: The notification will be queued and sent to the specified user.

3. **Show Verification Instructions**: After sending, the command displays instructions on how to verify the notification was received.

## Verifying Notifications

### Option 1: Check in the Browser

1. Make sure the queue worker is running:
   ```bash
   php artisan queue:work
   ```

2. Log in as the user who received the notification

3. Click the bell icon in the top navigation to see notifications

### Option 2: Check via Tinker

```bash
php artisan tinker
```

```php
// Get the user
$user = User::find(1);

// View all notifications
$user->notifications;

// View unread notifications
$user->unreadNotifications;

// Count unread
$user->unreadNotifications->count();

// Mark all as read
$user->unreadNotifications->markAsRead();
```

### Option 3: Check the Database

```bash
php artisan tinker
```

```php
// View latest notification
DB::table('notifications')->latest()->first();

// View notifications for a specific user
DB::table('notifications')->where('notifiable_id', 1)->get();

// Count total notifications
DB::table('notifications')->count();
```

## Examples

### Test Low Stock Notification

```bash
php artisan notification:test low_stock
```

This will:
- Find or create a test item with low stock
- Send a low stock notification to the first user
- Show verification instructions

### Test Transfer Request

```bash
php artisan notification:test transfer_request --user=5
```

This will:
- Find or create a test transfer
- Send a transfer request notification to user ID 5
- Show verification instructions

### Test Multiple Notifications

You can run the command multiple times to send different notification types:

```bash
php artisan notification:test low_stock
php artisan notification:test transfer_request
php artisan notification:test checkout_overdue
```

## Testing Shopping List Notifications

### Test Daily Shopping List Summary

To test the daily shopping list summary notification:

```bash
php artisan notifications:generate-daily-shopping-list-summary
```

This command will:
1. Find all shopping list items where `needed_by` is within 7 days or overdue
2. Group items by location
3. Send a consolidated summary notification to managers and admins of each location
4. Display a summary of notifications sent

**Prerequisites:**
- At least one location with shopping list items
- Shopping list items with `needed_by` dates within the next 7 days or in the past
- Users with inventory_manager or admin role at the location

**Creating Test Data:**

```bash
php artisan tinker
```

```php
// Get or create a location
$location = App\Models\Location::first();

// Get or create a user with inventory_manager role
$user = App\Models\User::first();
if (!$location->users->contains($user)) {
    $location->users()->attach($user, ['role' => 'inventory_manager']);
}

// Create shopping list items with various needed_by dates
// Overdue item
App\Models\ShoppingListItem::create([
    'location_id' => $location->id,
    'item_name' => 'Urgent Lab Supplies',
    'quantity' => 5,
    'needed_by' => now()->subDays(2),
    'added_by' => $user->id,
]);

// Due today
App\Models\ShoppingListItem::create([
    'location_id' => $location->id,
    'item_name' => 'Safety Goggles',
    'quantity' => 10,
    'needed_by' => now(),
    'added_by' => $user->id,
]);

// Due in 3 days
App\Models\ShoppingListItem::create([
    'location_id' => $location->id,
    'item_name' => 'Gloves Box',
    'quantity' => 2,
    'needed_by' => now()->addDays(3),
    'added_by' => $user->id,
]);
```

### Test Urgent Shopping List Item Notification

Urgent shopping list notifications are triggered automatically when a shopping list item is created with a `needed_by` date within 7 days.

**Via the Application:**
1. Log in as a user with inventory_manager or admin role
2. Navigate to Shopping List page
3. Create a new shopping list item with a `needed_by` date within the next 7 days
4. The system will automatically send an urgent notification to all inventory managers and admins

**Via Tinker:**

```bash
php artisan tinker
```

```php
// Get a location and user
$location = App\Models\Location::first();
$user = App\Models\User::first();

// Create an urgent shopping list item (needed within 7 days)
$item = App\Models\ShoppingListItem::create([
    'location_id' => $location->id,
    'item_name' => 'Critical Lab Equipment',
    'quantity' => 1,
    'needed_by' => now()->addDays(3),
    'notes' => 'Urgent - needed for upcoming experiment',
    'added_by' => $user->id,
]);

// Manually trigger the notification
$recipients = $location->users()
    ->wherePivotIn('role', ['admin', 'inventory_manager'])
    ->get();

Notification::send($recipients, new App\Notifications\UrgentShoppingListItemNotification($item));
```

**Verification:**
1. Check the notification bell icon for the inventory manager/admin user
2. The notification should show:
   - Item name and quantity
   - Needed by date
   - Days until needed (or "overdue" if past due)
   - Link to the shopping list page

**Note:** Items with `needed_by` dates more than 7 days in the future will NOT trigger urgent notifications. They will only appear in the daily summary when they come within the 7-day window.

## Important Notes

### Queue Workers

Notifications are queued for asynchronous processing. Make sure the queue worker is running:

```bash
php artisan queue:work
```

Without a queue worker, notifications will be stored in the `jobs` table but not sent until the worker processes them.

### Test Data

The command creates minimal test data when needed. This data is real and will appear in your database. You may want to:

- Use a development/testing database
- Clean up test data after testing
- Review created data before using in production

### Email Notifications

If email notifications are enabled, test notifications will attempt to send emails. Make sure your mail configuration is set up correctly, or use a service like Mailtrap for testing.

## Troubleshooting

### "No users found in the database"

Create a user first:
```bash
php artisan tinker
>>> User::factory()->create();
```

### Notifications Not Appearing

1. Check if the queue worker is running
2. Check the `jobs` table for pending jobs
3. Check the `failed_jobs` table for errors
4. Check the logs in `storage/logs/laravel.log`

### Database Connection Errors

Make sure your `.env` file is configured with the correct database credentials and the database server is running.

## Related Documentation

- [NOTIFICATIONS.md](../NOTIFICATIONS.md) - Complete notification system documentation
- [NOTIFICATION_QUICKSTART.md](../NOTIFICATION_QUICKSTART.md) - Quick start guide for notifications
- [NOTIFICATION_ERROR_HANDLING.md](../NOTIFICATION_ERROR_HANDLING.md) - Error handling and troubleshooting

