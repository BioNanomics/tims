# Transfer Cancellation Inventory Fix Guide

## Overview

This guide helps you diagnose and fix inventory discrepancies caused by cancelled transfers that didn't properly release inventory back to the source location.

## Problem Description

When a transfer is cancelled, the inventory should be automatically released back to the source location's available inventory. However, in some cases, this may not happen correctly, causing inventory accuracy issues.

## Solution: Artisan Commands

Two new Artisan commands have been created to help diagnose and fix this issue:

1. **`transfers:diagnose-cancelled-inventory`** - Identifies inventory discrepancies
2. **`transfers:fix-cancelled-inventory`** - Corrects the identified discrepancies

---

## Step 1: Diagnose the Issue

### Command

```bash
php artisan transfers:diagnose-cancelled-inventory
```

### Options

- `--days=30` - Number of days to look back for cancelled transfers (default: 30)
- `--item-id=123` - Check a specific item ID only

### Examples

```bash
# Check last 30 days (default)
php artisan transfers:diagnose-cancelled-inventory

# Check last 7 days only
php artisan transfers:diagnose-cancelled-inventory --days=7

# Check a specific item
php artisan transfers:diagnose-cancelled-inventory --item-id=42

# Check last 60 days for a specific item
php artisan transfers:diagnose-cancelled-inventory --days=60 --item-id=42
```

### What It Does

1. Finds all cancelled transfers in the specified time period
2. For each transfer, checks if the source item's inventory is correct
3. Calculates what the available quantity SHOULD be
4. Reports any discrepancies found

### Sample Output

```
=== Cancelled Transfer Inventory Diagnostic ===

Step 1: Finding cancelled transfers from the last 30 days...
Found 5 cancelled transfer(s)

Step 2: Analyzing inventory impact...

Transfer #123:
  Status: cancelled
  Quantity Approved: 10
  Created: 2026-01-15 10:30:00
  Cancelled: 2026-01-20 14:45:00
  Source: Central Supply
  Destination: Team Alpha
  Item: Swerve Drive Module (ID: 42)
    Quantity on Hand: 20
    Checked Out: 5
    Pending Transfers: 10
    Available: 5
    Active Pending/Approved Transfers: 0
    Expected Available: 15
  ❌ DISCREPANCY FOUND!
     Actual Available: 5
     Expected Available: 15
     Difference: -10

=== SUMMARY ===
Found 1 item(s) with inventory discrepancies!

To fix these issues, run:
  php artisan transfers:fix-cancelled-inventory --dry-run

+---------------+---------+---------------------+--------------+--------------+-----------------+------------+
| Transfer ID   | Item ID | Item Name           | Qty Approved | Actual Avail | Expected Avail  | Difference |
+---------------+---------+---------------------+--------------+--------------+-----------------+------------+
| 123           | 42      | Swerve Drive Module | 10           | 5            | 15              | -10        |
+---------------+---------+---------------------+--------------+--------------+-----------------+------------+
```

---

## Step 2: Fix the Issue (Dry Run First)

### Command

```bash
php artisan transfers:fix-cancelled-inventory --dry-run
```

### Options

- `--dry-run` - Preview changes without applying them (RECOMMENDED FIRST)
- `--days=30` - Number of days to look back (default: 30)
- `--item-id=123` - Fix a specific item only
- `--user-id=1` - User ID to attribute the correction to (default: 1)

### Examples

```bash
# DRY RUN - Preview what will be fixed (ALWAYS RUN THIS FIRST)
php artisan transfers:fix-cancelled-inventory --dry-run

# DRY RUN - Check specific item
php artisan transfers:fix-cancelled-inventory --dry-run --item-id=42

# LIVE - Actually apply the fixes (after reviewing dry run)
php artisan transfers:fix-cancelled-inventory

# LIVE - Fix with specific user attribution
php artisan transfers:fix-cancelled-inventory --user-id=5
```

### What It Does

1. Finds all cancelled transfers with inventory discrepancies
2. Calculates the correct inventory adjustment needed
3. **In dry-run mode**: Shows what WOULD be changed
4. **In live mode**: 
   - Adjusts the item's `quantity_on_hand`
   - Creates an `ItemHistory` log entry for audit trail
   - Asks for confirmation before proceeding

### Sample Output (Dry Run)

```
=== Fix Cancelled Transfer Inventory (DRY RUN) ===

Step 1: Finding cancelled transfers from the last 30 days...
Found 5 cancelled transfer(s)

Step 2: Identifying inventory discrepancies...
Found 1 item(s) with inventory discrepancies

Step 3: Items to be corrected:
+---------------+---------+---------------------+--------------+-----------------+------------+
| Transfer ID   | Item ID | Item Name           | Current Avail| Expected Avail  | Adjustment |
+---------------+---------+---------------------+--------------+-----------------+------------+
| 123           | 42      | Swerve Drive Module | 5            | 15              | +10        |
+---------------+---------+---------------------+--------------+-----------------+------------+

DRY RUN MODE - No changes will be made
To apply these changes, run without --dry-run flag
```

### Sample Output (Live Mode)

```
=== Fix Cancelled Transfer Inventory (LIVE) ===

[... same as dry run ...]

Do you want to proceed with these corrections? (yes/no) [no]:
> yes

Step 4: Applying corrections...
  ✅ Corrected item #42 (Swerve Drive Module): +10

=== SUMMARY ===
Successfully corrected: 1
Failed: 0

✅ Correction complete!
Run the diagnostic command again to verify:
  php artisan transfers:diagnose-cancelled-inventory
```

---

## Step 3: Verify the Fix

After running the fix command, verify that the issue is resolved:

```bash
php artisan transfers:diagnose-cancelled-inventory
```

You should see:

```
✅ No inventory discrepancies found!
All cancelled transfers have properly released their inventory.
```

---

## Running in Laravel Forge

### Via SSH

1. SSH into your server via Forge
2. Navigate to your application directory:
   ```bash
   cd /home/forge/your-site-name
   ```
3. Run the commands as shown above

### Via Forge Scheduler (One-Time)

1. Go to your site in Forge
2. Click "Scheduler"
3. Add a new scheduled job:
   - **Command**: `php artisan transfers:diagnose-cancelled-inventory`
   - **Frequency**: Custom (run once)
4. View the output in the scheduler logs

### Via Forge Commands

1. Go to your site in Forge
2. Click "Commands"
3. Enter the command in the text box
4. Click "Run Command"
5. View the output

---

## Safety Features

### Built-in Safeguards

1. **Dry Run Mode**: Always preview changes before applying
2. **Confirmation Prompt**: Asks for confirmation before making changes
3. **Transaction Safety**: Uses database transactions (rolls back on error)
4. **Audit Trail**: Creates ItemHistory entries for all corrections
5. **User Attribution**: Tracks who ran the correction

### What Gets Logged

Every correction creates an `ItemHistory` entry with:
- Action type: `quantity_adjustment`
- User who ran the command
- Quantity adjusted
- Reason: "System correction: Released inventory from cancelled transfer #123"
- Metadata including transfer ID, previous/new available quantities

---

## Troubleshooting

### "No cancelled transfers found"

- Try increasing the `--days` parameter
- Check if transfers are actually cancelled in the database

### "User ID X not found"

- Specify a valid user ID with `--user-id=1` (use an admin user)

### "Failed to correct item"

- Check the error message
- Verify database connectivity
- Check Laravel logs: `storage/logs/laravel.log`

---

## Prevention

To prevent this issue from happening again, consider:

1. Always verify inventory after cancelling transfers
2. Run the diagnostic command periodically (weekly/monthly)
3. Monitor the `ItemHistory` table for unexpected adjustments

---

## Support

If you encounter issues:

1. Run the diagnostic command and save the output
2. Check `storage/logs/laravel.log` for errors
3. Contact support with the diagnostic output and any error messages

