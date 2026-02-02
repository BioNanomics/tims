<?php

/**
 * Investigation script to check actual notification preferences in the database
 * and find why users are receiving notifications they disabled.
 */

require __DIR__.'/vendor/autoload.php';

$app = require_once __DIR__.'/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use App\Models\NotificationPreference;
use App\Models\User;
use Illuminate\Support\Facades\DB;

echo "\n";
echo "================================================================================\n";
echo "  INVESTIGATION: Notification Preferences for transfer_approved\n";
echo "================================================================================\n\n";

// 1. Show all transfer_approved preferences
echo "1. ALL transfer_approved preferences in database:\n";
echo "   " . str_repeat("-", 76) . "\n";

$preferences = NotificationPreference::where('notification_type', 'transfer_approved')
    ->orderBy('user_id')
    ->orderBy('location_id')
    ->get();

if ($preferences->isEmpty()) {
    echo "   ⚠️  NO preferences found for transfer_approved!\n";
    echo "   This means ALL users will receive notifications (default behavior).\n\n";
} else {
    echo "   Found {$preferences->count()} preference(s):\n\n";
    
    foreach ($preferences as $pref) {
        $user = User::find($pref->user_id);
        echo "   Preference ID: {$pref->id}\n";
        echo "   - User: {$user->name} ({$user->email}) [ID: {$pref->user_id}]\n";
        echo "   - Location: " . ($pref->location_id ? "ID {$pref->location_id}" : "GLOBAL") . "\n";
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
    ->where('notification_type', 'transfer_approved')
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
            ->where('notification_type', 'transfer_approved')
            ->get();
        
        echo "   User: {$user->name} ({$user->email}) [ID: {$userPref->user_id}]\n";
        echo "   Has {$userPref->pref_count} preferences:\n";
        
        foreach ($userPreferences as $p) {
            echo "     - " . ($p->location_id ? "Location {$p->location_id}" : "GLOBAL");
            echo " | Email: " . ($p->email_enabled ? "ON" : "OFF");
            echo " | In-app: " . ($p->in_app_enabled ? "ON" : "OFF") . "\n";
        }
        echo "\n";
    }
}

// 3. Check recent notifications sent
echo "3. Recent transfer_approved notifications sent (last 10):\n";
echo "   " . str_repeat("-", 76) . "\n";

$recentNotifications = DB::table('notifications')
    ->where('type', 'App\\Notifications\\TransferApprovedNotification')
    ->orderBy('created_at', 'desc')
    ->limit(10)
    ->get();

if ($recentNotifications->isEmpty()) {
    echo "   No transfer_approved notifications found in database.\n\n";
} else {
    echo "   Found {$recentNotifications->count()} recent notification(s):\n\n";
    
    foreach ($recentNotifications as $notif) {
        $user = User::find($notif->notifiable_id);
        $data = json_decode($notif->data, true);
        
        echo "   Notification ID: {$notif->id}\n";
        echo "   - Sent to: {$user->name} ({$user->email}) [ID: {$notif->notifiable_id}]\n";
        echo "   - Transfer ID: " . ($data['transfer_id'] ?? 'unknown') . "\n";
        echo "   - Created: {$notif->created_at}\n";
        echo "   - Read: " . ($notif->read_at ? "Yes ({$notif->read_at})" : "No") . "\n";
        echo "\n";
    }
}

// 4. Check for email notifications sent (if mail log exists)
echo "4. Checking for sent emails in mail log:\n";
echo "   " . str_repeat("-", 76) . "\n";
echo "   Note: This requires checking your mail logs or mail service dashboard.\n";
echo "   Laravel doesn't store sent emails in the database by default.\n\n";

// 5. Summary and recommendations
echo "================================================================================\n";
echo "  SUMMARY & NEXT STEPS\n";
echo "================================================================================\n\n";

if ($preferences->isEmpty()) {
    echo "⚠️  ISSUE FOUND: No preferences exist for transfer_approved!\n\n";
    echo "This means:\n";
    echo "- All users will receive notifications by default\n";
    echo "- Even if users think they disabled it, the preference wasn't saved\n\n";
    echo "Recommendation:\n";
    echo "- Check your notification settings UI to ensure it's saving preferences correctly\n";
    echo "- Verify the form is submitting the correct notification_type string\n\n";
} else {
    $disabledCount = $preferences->where('email_enabled', false)->where('in_app_enabled', false)->count();
    
    if ($disabledCount > 0) {
        echo "✓ Found {$disabledCount} preference(s) with notifications disabled.\n\n";
        echo "Since our test passed, the issue might be:\n";
        echo "1. Queue workers using stale data (restart queue workers)\n";
        echo "2. Notifications sent before preferences were disabled\n";
        echo "3. Location context mismatch (check the debug logs)\n\n";
        echo "Next steps:\n";
        echo "- Restart queue workers: php artisan queue:restart\n";
        echo "- Check logs: tail -f storage/logs/laravel.log | grep NotificationPreference\n";
        echo "- Trigger a new transfer approval and watch the logs\n\n";
    }
}

echo "================================================================================\n\n";

