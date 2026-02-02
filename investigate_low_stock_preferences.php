<?php

/**
 * Investigation script to check actual notification preferences in the database
 * for low_stock_immediate notifications.
 */

require __DIR__.'/vendor/autoload.php';

$app = require_once __DIR__.'/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use App\Models\NotificationPreference;
use App\Models\User;
use Illuminate\Support\Facades\DB;

echo "\n";
echo "================================================================================\n";
echo "  INVESTIGATION: Notification Preferences for low_stock_immediate\n";
echo "================================================================================\n\n";

// 1. Show all low_stock_immediate preferences
echo "1. ALL low_stock_immediate preferences in database:\n";
echo "   " . str_repeat("-", 76) . "\n";

$preferences = NotificationPreference::where('notification_type', 'low_stock_immediate')
    ->orderBy('user_id')
    ->orderBy('location_id')
    ->get();

if ($preferences->isEmpty()) {
    echo "   ⚠️  NO preferences found for low_stock_immediate!\n";
    echo "   This means ALL users will receive notifications (default behavior).\n\n";
} else {
    echo "   Found {$preferences->count()} preference(s):\n\n";
    
    foreach ($preferences as $pref) {
        $user = User::find($pref->user_id);
        $locationName = $pref->location_id ? \App\Models\Location::find($pref->location_id)?->name : null;
        
        echo "   Preference ID: {$pref->id}\n";
        echo "   - User: {$user->name} ({$user->email}) [ID: {$pref->user_id}]\n";
        echo "   - Location: " . ($pref->location_id ? "ID {$pref->location_id} ({$locationName})" : "GLOBAL") . "\n";
        echo "   - Email: " . ($pref->email_enabled ? "✓ ENABLED" : "✗ DISABLED") . "\n";
        echo "   - In-app: " . ($pref->in_app_enabled ? "✓ ENABLED" : "✗ DISABLED") . "\n";
        echo "   - Created: {$pref->created_at}\n";
        echo "   - Updated: {$pref->updated_at}\n";
        echo "\n";
    }
}

// 2. Check for users with BOTH global and location-specific preferences
echo "2. Checking for conflicting preferences (both global and location-specific):\n";
echo "   " . str_repeat("-", 76) . "\n";

$usersWithMultiplePrefs = DB::table('notification_preferences')
    ->select('user_id', DB::raw('COUNT(*) as pref_count'))
    ->where('notification_type', 'low_stock_immediate')
    ->groupBy('user_id')
    ->having('pref_count', '>', 1)
    ->get();

if ($usersWithMultiplePrefs->isEmpty()) {
    echo "   ✓ No conflicting preferences found.\n\n";
} else {
    echo "   ⚠️  Found {$usersWithMultiplePrefs->count()} user(s) with multiple preferences:\n\n";
    
    foreach ($usersWithMultiplePrefs as $userPref) {
        $user = User::find($userPref->user_id);
        $userPreferences = NotificationPreference::where('user_id', $userPref->user_id)
            ->where('notification_type', 'low_stock_immediate')
            ->get();
        
        echo "   User: {$user->name} ({$user->email}) [ID: {$userPref->user_id}]\n";
        echo "   Has {$userPref->pref_count} preferences:\n";
        
        foreach ($userPreferences as $p) {
            $locName = $p->location_id ? \App\Models\Location::find($p->location_id)?->name : 'GLOBAL';
            echo "     - " . ($p->location_id ? "Location {$p->location_id} ({$locName})" : "GLOBAL");
            echo " | Email: " . ($p->email_enabled ? "ON" : "OFF");
            echo " | In-app: " . ($p->in_app_enabled ? "ON" : "OFF") . "\n";
        }
        echo "\n";
    }
}

// 3. Check recent notifications sent
echo "3. Recent low_stock_immediate notifications sent (last 10):\n";
echo "   " . str_repeat("-", 76) . "\n";

$recentNotifications = DB::table('notifications')
    ->where('type', 'App\\Notifications\\LowStockNotification')
    ->orderBy('created_at', 'desc')
    ->limit(10)
    ->get();

if ($recentNotifications->isEmpty()) {
    echo "   No low_stock notifications found in database.\n\n";
} else {
    echo "   Found {$recentNotifications->count()} recent notification(s):\n\n";
    
    foreach ($recentNotifications as $notif) {
        $user = User::find($notif->notifiable_id);
        $data = json_decode($notif->data, true);
        
        echo "   Notification ID: {$notif->id}\n";
        echo "   - Sent to: {$user->name} ({$user->email}) [ID: {$notif->notifiable_id}]\n";
        echo "   - Item: " . ($data['item_name'] ?? 'unknown') . "\n";
        echo "   - Location: " . ($data['location_name'] ?? 'unknown') . "\n";
        echo "   - Current Stock: " . ($data['current_quantity'] ?? 'unknown') . "\n";
        echo "   - Threshold: " . ($data['threshold'] ?? 'unknown') . "\n";
        echo "   - Created: {$notif->created_at}\n";
        echo "   - Read: " . ($notif->read_at ? "Yes ({$notif->read_at})" : "No") . "\n";
        echo "\n";
    }
}

// 4. Check for items currently below threshold
echo "4. Items currently below low stock threshold:\n";
echo "   " . str_repeat("-", 76) . "\n";

$lowStockItems = DB::table('items')
    ->whereRaw('quantity <= low_stock_threshold')
    ->where('low_stock_threshold', '>', 0)
    ->orderBy('location_id')
    ->limit(10)
    ->get();

if ($lowStockItems->isEmpty()) {
    echo "   ✓ No items currently below threshold.\n\n";
} else {
    echo "   Found {$lowStockItems->count()} item(s) below threshold:\n\n";
    
    foreach ($lowStockItems as $item) {
        $location = \App\Models\Location::find($item->location_id);
        echo "   Item: {$item->name}\n";
        echo "   - Location: {$location->name} [ID: {$item->location_id}]\n";
        echo "   - Current Quantity: {$item->quantity}\n";
        echo "   - Threshold: {$item->low_stock_threshold}\n";
        echo "   - Last notified: " . ($item->low_stock_notified_at ?? 'Never') . "\n";
        echo "\n";
    }
}

// 5. Summary and recommendations
echo "================================================================================\n";
echo "  SUMMARY & NEXT STEPS\n";
echo "================================================================================\n\n";

if ($preferences->isEmpty()) {
    echo "⚠️  ISSUE FOUND: No preferences exist for low_stock_immediate!\n\n";
    echo "This means:\n";
    echo "- All users will receive notifications by default\n";
    echo "- Even if users think they disabled it, the preference wasn't saved\n\n";
    echo "Recommendation:\n";
    echo "- Check your notification settings UI to ensure it's saving preferences correctly\n";
    echo "- Verify the form is submitting notification_type='low_stock_immediate'\n";
    echo "- Check if the UI might be using a different string (e.g., 'low_stock')\n\n";
} else {
    $disabledCount = $preferences->where('email_enabled', false)->where('in_app_enabled', false)->count();
    $partiallyDisabledCount = $preferences->filter(function($p) {
        return ($p->email_enabled === false && $p->in_app_enabled === true) ||
               ($p->email_enabled === true && $p->in_app_enabled === false);
    })->count();
    
    echo "Preference Statistics:\n";
    echo "- Total preferences: {$preferences->count()}\n";
    echo "- Fully disabled (both channels): {$disabledCount}\n";
    echo "- Partially disabled (one channel): {$partiallyDisabledCount}\n";
    echo "- Global preferences: " . $preferences->whereNull('location_id')->count() . "\n";
    echo "- Location-specific: " . $preferences->whereNotNull('location_id')->count() . "\n\n";
    
    if ($disabledCount > 0) {
        echo "✓ Found {$disabledCount} preference(s) with notifications fully disabled.\n\n";
        echo "If users are still receiving notifications:\n";
        echo "1. Restart queue workers: php artisan queue:restart\n";
        echo "2. Check the LowStockNotification class for fallback logic\n";
        echo "3. Check logs: tail -f storage/logs/laravel.log | grep 'low_stock\\|LowStock'\n";
        echo "4. Verify the notification is using the correct location context\n\n";
    }
}

echo "Additional checks:\n";
echo "- Review app/Notifications/LowStockNotification.php for any fallback logic\n";
echo "- Check app/Console/Commands/GenerateLowStockNotifications.php dispatch logic\n";
echo "- Verify notification_type string matches exactly: 'low_stock_immediate'\n\n";

echo "================================================================================\n\n";

