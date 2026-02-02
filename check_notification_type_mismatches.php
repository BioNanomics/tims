<?php

/**
 * Check for notification_type mismatches between database and code
 */

require __DIR__.'/vendor/autoload.php';

$app = require_once __DIR__.'/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use Illuminate\Support\Facades\DB;

echo "\n";
echo "================================================================================\n";
echo "  NOTIFICATION TYPE MISMATCH CHECKER\n";
echo "================================================================================\n\n";

// Expected notification types based on the code
$expectedTypes = [
    'low_stock_immediate' => 'LowStockNotification',
    'low_stock_summary' => 'WeeklyLowStockSummaryNotification',
    'transfer_request' => 'TransferRequestNotification',
    'transfer_approved' => 'TransferApprovedNotification',
    'transfer_rejected' => 'TransferRejectedNotification',
    'checkout_overdue' => 'CheckoutOverdueNotification',
    'access_request' => 'AccessRequestNotification',
    'trust_request' => 'TrustRequestNotification',
    'trust_balance_adjustment' => 'TrustBalanceAdjustment*Notification',
    'global_vendor_request' => 'GlobalVendorRequestNotification',
    'global_vendor_approved' => 'GlobalVendorApprovedNotification',
    'global_vendor_rejected' => 'GlobalVendorRejectedNotification',
    'member_invitation' => 'LocationMemberInvitationNotification',
    'location_join_request' => 'LocationJoinRequestNotification',
    'shopping_list_summary' => 'DailyShoppingListSummaryNotification',
    'shopping_list_urgent' => 'UrgentShoppingListItemNotification',
    'shopping_list_item_ordered' => 'ShoppingListItemOrderedNotification',
    'purchase_order_items_received' => 'PurchaseOrderItemsReceivedNotification',
];

// Get actual types from database
$actualTypes = DB::table('notification_preferences')
    ->select('notification_type', DB::raw('COUNT(*) as count'))
    ->groupBy('notification_type')
    ->orderBy('notification_type')
    ->get();

echo "1. Notification types currently in database:\n";
echo "   " . str_repeat("-", 76) . "\n";

if ($actualTypes->isEmpty()) {
    echo "   No notification preferences found in database.\n\n";
} else {
    foreach ($actualTypes as $type) {
        $isExpected = isset($expectedTypes[$type->notification_type]);
        $status = $isExpected ? "✓" : "✗";
        $note = $isExpected ? "" : " (UNEXPECTED - not used by code!)";
        
        echo "   {$status} '{$type->notification_type}' - {$type->count} preference(s){$note}\n";
    }
    echo "\n";
}

// Find mismatches
echo "2. Checking for known mismatches:\n";
echo "   " . str_repeat("-", 76) . "\n";

$mismatches = [];

// Check for 'low_stock' instead of 'low_stock_immediate'
$lowStockCount = DB::table('notification_preferences')
    ->where('notification_type', 'low_stock')
    ->count();

if ($lowStockCount > 0) {
    $mismatches[] = [
        'wrong' => 'low_stock',
        'correct' => 'low_stock_immediate',
        'count' => $lowStockCount,
    ];
    echo "   ✗ Found {$lowStockCount} preference(s) with 'low_stock'\n";
    echo "     Should be: 'low_stock_immediate'\n";
}

// Check for other potential mismatches
$potentialMismatches = [
    'transfer_approval' => 'transfer_approved',
    'transfer_reject' => 'transfer_rejected',
    'low_stock_alert' => 'low_stock_immediate',
    'overdue_checkout' => 'checkout_overdue',
];

foreach ($potentialMismatches as $wrong => $correct) {
    $count = DB::table('notification_preferences')
        ->where('notification_type', $wrong)
        ->count();
    
    if ($count > 0) {
        $mismatches[] = [
            'wrong' => $wrong,
            'correct' => $correct,
            'count' => $count,
        ];
        echo "   ✗ Found {$count} preference(s) with '{$wrong}'\n";
        echo "     Should be: '{$correct}'\n";
    }
}

if (empty($mismatches)) {
    echo "   ✓ No known mismatches found!\n";
}
echo "\n";

// Show expected types
echo "3. Expected notification types (from code):\n";
echo "   " . str_repeat("-", 76) . "\n";
foreach ($expectedTypes as $type => $class) {
    echo "   - '{$type}' ({$class})\n";
}
echo "\n";

// Summary
echo "================================================================================\n";
echo "  SUMMARY\n";
echo "================================================================================\n\n";

if (!empty($mismatches)) {
    echo "⚠️  MISMATCHES FOUND!\n\n";
    echo "The following notification types in your database don't match what the code expects:\n\n";
    
    foreach ($mismatches as $mismatch) {
        echo "  - '{$mismatch['wrong']}' → should be '{$mismatch['correct']}' ({$mismatch['count']} affected)\n";
    }
    
    echo "\nThis means users' preferences are being IGNORED because the code is checking\n";
    echo "for different notification type strings!\n\n";
    
    echo "FIX:\n";
    echo "Run this migration to fix the data:\n";
    echo "  php artisan migrate\n\n";
    
    echo "Or manually update the database:\n";
    foreach ($mismatches as $mismatch) {
        echo "  UPDATE notification_preferences SET notification_type = '{$mismatch['correct']}' WHERE notification_type = '{$mismatch['wrong']}';\n";
    }
    echo "\n";
} else {
    echo "✓ All notification types match what the code expects!\n\n";
}

echo "================================================================================\n\n";

