#!/bin/bash

# Test script for the new two-tier low stock notification system

echo "=========================================="
echo "Low Stock Notification System Test"
echo "=========================================="
echo ""

# Check if artisan is available
if [ ! -f "artisan" ]; then
    echo "Error: artisan file not found. Please run this script from the project root."
    exit 1
fi

# 1. Check for low stock items
echo "1. Checking for low stock items..."
LOW_STOCK_COUNT=$(php artisan tinker --execute="echo App\Models\Item::whereColumn('quantity_on_hand', '<=', 'restock_threshold')->whereNotNull('restock_threshold')->count();" 2>/dev/null | tail -n 1)
echo "   Low stock items found: $LOW_STOCK_COUNT"
echo ""

# 2. Check items with notification timestamps
echo "2. Checking items with notification timestamps..."
NOTIFIED_COUNT=$(php artisan tinker --execute="echo App\Models\Item::whereNotNull('last_low_stock_notification_sent_at')->count();" 2>/dev/null | tail -n 1)
echo "   Items with notification timestamps: $NOTIFIED_COUNT"
echo ""

# 3. Test weekly summary command
echo "3. Testing weekly low stock summary command..."
echo "   Running: php artisan notifications:generate-weekly-low-stock-summary"
php artisan notifications:generate-weekly-low-stock-summary
echo ""

# 4. Check scheduled tasks
echo "4. Checking scheduled tasks..."
echo "   Running: php artisan schedule:list"
php artisan schedule:list | grep -i "low\|stock"
echo ""

# 5. Verify migration status
echo "5. Checking migration status..."
MIGRATION_STATUS=$(php artisan migrate:status | grep "add_last_low_stock_notification_sent_at_to_items_table" || echo "Not found")
if [ "$MIGRATION_STATUS" = "Not found" ]; then
    echo "   ⚠️  Migration not run yet. Run: php artisan migrate"
else
    echo "   ✓ Migration applied: $MIGRATION_STATUS"
fi
echo ""

# 6. Check notification log
echo "6. Checking notification log..."
if [ -f "storage/logs/notifications.log" ]; then
    echo "   Recent low stock notifications:"
    tail -n 20 storage/logs/notifications.log | grep -i "low stock" || echo "   No recent low stock notifications found"
else
    echo "   ⚠️  Notification log file not found"
fi
echo ""

# 7. Summary
echo "=========================================="
echo "Test Summary"
echo "=========================================="
echo "Low stock items: $LOW_STOCK_COUNT"
echo "Items with notification timestamps: $NOTIFIED_COUNT"
echo ""
echo "Next steps:"
echo "1. Run migration if not applied: php artisan migrate"
echo "2. Test immediate notification by adjusting an item's quantity"
echo "3. Test weekly summary: php artisan notifications:generate-weekly-low-stock-summary"
echo "4. Check logs: tail -f storage/logs/notifications.log"
echo ""

