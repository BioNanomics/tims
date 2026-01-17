# Low Stock Notification System Refactor

## Overview

This document describes the refactoring of the TIMS low stock notification system from a daily repeated notification model to a two-tier system that balances immediate awareness with reduced notification fatigue.

## Problem Statement

The previous system sent low stock notifications **daily at 8:30 AM** for every item below its restock threshold. This resulted in:
- **Notification fatigue**: Users received the same notification every day for items that remained low on stock
- **No immediate alerts**: Users had to wait until the next scheduled run to be notified of newly low items
- **Lack of tracking**: No mechanism to prevent duplicate notifications for the same low-stock episode

## Solution: Two-Tier Notification System

### 1. Immediate Low Stock Alert (Real-time)

**Purpose**: Provide instant awareness when an item first becomes low on stock.

**Trigger**: Sent immediately when an item's `quantity_on_hand` first drops to or below its `restock_threshold`

**Frequency**: Once per item per low-stock episode (no repeats until restocked above threshold)

**Implementation**:
- Modified `Item::checkAndNotifyLowStock()` method
- Added `last_low_stock_notification_sent_at` timestamp to items table
- Timestamp is set when notification is sent
- Timestamp is cleared when item is restocked above threshold
- Prevents duplicate notifications for the same low-stock episode

**Recipients**: Location inventory managers and admins for the affected item's location

**Content**: Single item details (name, SKU, current quantity, threshold, location)

### 2. Weekly Low Stock Summary (Batch)

**Purpose**: Provide consolidated weekly overview of all low stock items to maintain inventory oversight without overwhelming users.

**Trigger**: Sent every Monday at 8:00 AM via scheduled command

**Frequency**: Weekly, only if there are items below threshold

**Implementation**:
- New `WeeklyLowStockSummaryNotification` class
- New `notifications:generate-weekly-low-stock-summary` command
- Groups items by location
- Sends one summary per location to all managers/admins

**Recipients**: Location inventory managers and admins (grouped by location)

**Content**: Tabular summary of ALL low stock items per location with:
- Item name
- SKU
- Current quantity
- Restock threshold
- Days below threshold (calculated from `last_low_stock_notification_sent_at`)

## Changes Made

### 1. Database Migration

**File**: `database/migrations/2026_01_17_000001_add_last_low_stock_notification_sent_at_to_items_table.php`

Added `last_low_stock_notification_sent_at` timestamp column to `items` table:
- Nullable timestamp
- Indexed for efficient queries
- Tracks when the last low stock notification was sent for each item
- Reset to NULL when item is restocked above threshold

### 2. Item Model Updates

**File**: `app/Models/Item.php`

- Added `last_low_stock_notification_sent_at` to `$fillable` array
- Added `last_low_stock_notification_sent_at` to `$casts` array (as datetime)
- Updated `checkAndNotifyLowStock()` method:
  - Checks if notification was already sent for current low-stock episode
  - Sends notification only if not already sent
  - Updates timestamp after sending notification
  - Clears timestamp when item is restocked above threshold
  - Adds comprehensive logging

### 3. New Notification Class

**File**: `app/Notifications/WeeklyLowStockSummaryNotification.php`

New notification class for weekly summaries:
- Accepts a location and collection of low stock items
- Formats items in tabular format for email
- Calculates days below threshold for each item
- Respects user notification preferences
- Includes deep links to inventory page and individual items
- Implements `ShouldQueue` for async processing
- Uses `HandlesNotificationFailures` trait for error handling

### 4. New Console Command

**File**: `app/Console/Commands/GenerateWeeklyLowStockSummary.php`

New command for weekly summaries:
- Finds all items where `quantity_on_hand <= restock_threshold`
- Groups items by location
- Sends one summary notification per location
- Comprehensive error handling and logging
- Displays progress and summary information

### 5. Scheduler Configuration

**File**: `routes/console.php`

- **Removed**: Daily `notifications:generate-low-stock` command (scheduled at 8:30 AM)
- **Added**: Weekly `notifications:generate-weekly-low-stock-summary` command
  - Runs every Monday at 8:00 AM
  - Uses `weeklyOn(1, '08:00')` method
  - Includes `withoutOverlapping()` to prevent concurrent runs

### 6. Documentation Updates

**File**: `NOTIFICATIONS.md`

- Updated Low Stock Notifications section with two-tier system details
- Added explanation of immediate vs. weekly notifications
- Updated testing instructions
- Added scheduled tasks section
- Documented new command usage

## Migration Path

### Running the Migration

```bash
php artisan migrate
```

This will add the `last_low_stock_notification_sent_at` column to the items table.

### Existing Data

- All existing items will have `last_low_stock_notification_sent_at` set to NULL
- First time an item goes low on stock after migration, it will receive an immediate notification
- Weekly summaries will work immediately without any data migration needed

## Testing

### Test Immediate Notifications

1. Adjust an item's quantity to or below its restock threshold:
   ```php
   $item = Item::find(1);
   $item->update(['quantity_on_hand' => 5, 'restock_threshold' => 10]);
   $item->checkAndNotifyLowStock();
   ```

2. Verify notification was sent (check `storage/logs/notifications.log`)

3. Try to trigger again - should not send duplicate:
   ```php
   $item->checkAndNotifyLowStock(); // No notification sent
   ```

4. Restock the item above threshold:
   ```php
   $item->update(['quantity_on_hand' => 15]);
   $item->checkAndNotifyLowStock(); // Clears timestamp
   ```

5. Drop below threshold again - should send new notification:
   ```php
   $item->update(['quantity_on_hand' => 5]);
   $item->checkAndNotifyLowStock(); // Sends notification
   ```

### Test Weekly Summary

```bash
php artisan notifications:generate-weekly-low-stock-summary
```

This will:
- Find all low stock items
- Group by location
- Send summary to each location's managers/admins
- Display progress and summary

## Benefits

1. **Reduced Notification Fatigue**: Users no longer receive daily duplicate notifications
2. **Immediate Awareness**: Critical low stock situations are communicated instantly
3. **Consolidated Overview**: Weekly summaries provide comprehensive inventory status
4. **Better Tracking**: System tracks notification history per item
5. **Improved Logging**: Comprehensive logs for both notification types
6. **Respects Preferences**: Both notification types respect user notification preferences
7. **Scalable**: Efficient queries with proper indexing

## Backward Compatibility

- The old `notifications:generate-low-stock` command still exists but is no longer scheduled
- Can be manually run if needed for testing
- All existing notification preferences continue to work
- No breaking changes to notification preference system

