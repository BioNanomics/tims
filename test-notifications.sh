#!/bin/bash

# Test Notification System
# This script helps verify that the notification system is working correctly

echo "=========================================="
echo "TIMS Notification System Test"
echo "=========================================="
echo ""

# Check if queue worker is running
echo "1. Checking if queue worker is running..."
if pgrep -f "queue:work" > /dev/null; then
    echo "   ✓ Queue worker is running"
else
    echo "   ✗ Queue worker is NOT running"
    echo "   → Start it with: ./start-queue.sh"
    echo ""
fi

# Check database connection
echo ""
echo "2. Checking database connection..."
php artisan db:show > /dev/null 2>&1
if [ $? -eq 0 ]; then
    echo "   ✓ Database connection successful"
else
    echo "   ✗ Database connection failed"
    echo "   → Check your .env file"
    echo ""
fi

# Check for pending jobs
echo ""
echo "3. Checking queue status..."
PENDING_JOBS=$(php artisan tinker --execute="echo DB::table('jobs')->count();" 2>/dev/null | tail -n 1)
FAILED_JOBS=$(php artisan tinker --execute="echo DB::table('failed_jobs')->count();" 2>/dev/null | tail -n 1)

echo "   Pending jobs: $PENDING_JOBS"
echo "   Failed jobs: $FAILED_JOBS"

if [ "$FAILED_JOBS" -gt 0 ]; then
    echo "   ⚠ You have failed jobs. View them with: php artisan queue:failed"
fi

# Check for low stock items
echo ""
echo "4. Checking for low stock items..."
LOW_STOCK_COUNT=$(php artisan tinker --execute="echo App\Models\Item::whereColumn('quantity_on_hand', '<=', 'restock_threshold')->count();" 2>/dev/null | tail -n 1)
echo "   Low stock items found: $LOW_STOCK_COUNT"

if [ "$LOW_STOCK_COUNT" -gt 0 ]; then
    echo "   → Generate weekly summary with: php artisan notifications:generate-weekly-low-stock-summary"
    echo "   → Immediate notifications are sent automatically when items go low on stock"
fi

# Summary
echo ""
echo "=========================================="
echo "Test Summary"
echo "=========================================="
echo ""
echo "Next steps:"
echo "1. If queue worker is not running: ./start-queue.sh"
echo "2. Test weekly summary: php artisan notifications:generate-weekly-low-stock-summary"
echo "3. Test immediate notifications by adjusting an item's quantity"
echo "4. Check notifications in the app (bell icon)"
echo ""
echo "For more help, see:"
echo "- LOW_STOCK_NOTIFICATION_REFACTOR.md"
echo "- NOTIFICATION_QUICKSTART.md"
echo "- NOTIFICATIONS.md"
echo ""

