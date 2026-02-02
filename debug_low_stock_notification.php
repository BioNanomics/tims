<?php

/**
 * Debug script to test LowStockNotification with disabled preferences
 */

require __DIR__.'/vendor/autoload.php';

$app = require_once __DIR__.'/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use App\Models\Item;
use App\Models\Location;
use App\Models\NotificationPreference;
use App\Models\User;
use App\Notifications\LowStockNotification;
use Illuminate\Support\Facades\DB;

echo "\n";
echo "================================================================================\n";
echo "  DEBUG: LowStockNotification with Disabled Preference\n";
echo "================================================================================\n\n";

DB::beginTransaction();

try {
    // Step 1: Create a test user
    echo "Step 1: Creating test user...\n";
    $user = User::create([
        'name' => 'Debug Low Stock Manager',
        'email' => 'debug.lowstock.' . time() . '@example.com',
        'password' => bcrypt('password'),
    ]);
    echo "  ✓ Created user: {$user->email} (ID: {$user->id})\n\n";

    // Step 2: Create location
    echo "Step 2: Creating location...\n";
    $location = Location::create([
        'name' => 'Debug Low Stock Lab ' . time(),
        'type' => 'lab',
    ]);
    echo "  ✓ Location: {$location->name} (ID: {$location->id})\n\n";

    // Step 3: Attach user as inventory manager
    echo "Step 3: Attaching user to location...\n";
    $location->users()->attach($user->id, ['role' => 'inventory_manager']);
    echo "  ✓ User attached as inventory_manager\n\n";

    // Step 4: Create GLOBAL preference to DISABLE low_stock_immediate
    echo "Step 4: Creating GLOBAL preference to DISABLE low_stock_immediate...\n";
    $preference = NotificationPreference::create([
        'user_id' => $user->id,
        'location_id' => null, // Global preference
        'notification_type' => 'low_stock_immediate',
        'email_enabled' => false,
        'in_app_enabled' => false,
    ]);
    echo "  ✓ Preference created:\n";
    echo "    - User ID: {$preference->user_id}\n";
    echo "    - Location ID: " . ($preference->location_id ?? 'NULL (global)') . "\n";
    echo "    - Notification Type: {$preference->notification_type}\n";
    echo "    - Email Enabled: " . ($preference->email_enabled ? 'true' : 'FALSE') . "\n";
    echo "    - In-app Enabled: " . ($preference->in_app_enabled ? 'true' : 'FALSE') . "\n\n";

    // Step 5: Verify preference was saved
    echo "Step 5: Verifying preference in database...\n";
    $savedPref = NotificationPreference::where('user_id', $user->id)
        ->whereNull('location_id')
        ->where('notification_type', 'low_stock_immediate')
        ->first();
    
    if (!$savedPref) {
        echo "  ✗ ERROR: Preference not found in database!\n";
        exit(1);
    }
    echo "  ✓ Preference exists in database\n";
    echo "  ✓ Email enabled: " . ($savedPref->email_enabled ? 'true' : 'FALSE') . "\n";
    echo "  ✓ In-app enabled: " . ($savedPref->in_app_enabled ? 'true' : 'FALSE') . "\n\n";

    // Step 6: Create a low stock item
    echo "Step 6: Creating low stock item...\n";
    $item = Item::create([
        'location_id' => $location->id,
        'name' => 'Debug Test Item',
        'sku' => 'DEBUG-' . time(),
        'quantity' => 5,
        'low_stock_threshold' => 10,
        'price' => 10.00,
    ]);
    echo "  ✓ Item created (ID: {$item->id})\n";
    echo "    - Current quantity: {$item->quantity}\n";
    echo "    - Threshold: {$item->low_stock_threshold}\n";
    echo "    - Below threshold: YES\n\n";

    // Step 7: Test shouldNotify() directly
    echo "Step 7: Testing NotificationPreference::shouldNotify() directly...\n";
    $shouldNotifyInApp = NotificationPreference::shouldNotify($user, 'low_stock_immediate', $location, 'in_app');
    $shouldNotifyEmail = NotificationPreference::shouldNotify($user, 'low_stock_immediate', $location, 'email');
    
    echo "  Result for in-app: " . ($shouldNotifyInApp ? 'YES (WRONG!)' : 'NO (correct)') . "\n";
    echo "  Result for email: " . ($shouldNotifyEmail ? 'YES (WRONG!)' : 'NO (correct)') . "\n\n";

    if ($shouldNotifyInApp || $shouldNotifyEmail) {
        echo "  ⚠️  WARNING: shouldNotify() returned true when it should be false!\n\n";
    }

    // Step 8: Test notification via() method
    echo "Step 8: Testing LowStockNotification::via() method...\n";
    $notification = new LowStockNotification($item);
    $channels = $notification->via($user);
    
    echo "  Channels returned: ";
    if (empty($channels)) {
        echo "NONE (empty array) ✓ CORRECT\n";
    } else {
        echo implode(', ', $channels) . " ✗ WRONG - should be empty!\n";
    }
    echo "  Channels count: " . count($channels) . "\n\n";

    // Step 9: Test with location-specific preference
    echo "Step 9: Testing with location-specific preference...\n";
    
    // Create a location-specific preference that ENABLES notifications
    $locationPref = NotificationPreference::create([
        'user_id' => $user->id,
        'location_id' => $location->id,
        'notification_type' => 'low_stock_immediate',
        'email_enabled' => true,
        'in_app_enabled' => true,
    ]);
    echo "  ✓ Created location-specific preference (ENABLED)\n";
    
    $shouldNotifyInAppLoc = NotificationPreference::shouldNotify($user, 'low_stock_immediate', $location, 'in_app');
    $shouldNotifyEmailLoc = NotificationPreference::shouldNotify($user, 'low_stock_immediate', $location, 'email');
    
    echo "  Result for in-app (with location pref): " . ($shouldNotifyInAppLoc ? 'YES (correct - location overrides global)' : 'NO') . "\n";
    echo "  Result for email (with location pref): " . ($shouldNotifyEmailLoc ? 'YES (correct - location overrides global)' : 'NO') . "\n\n";

    // Summary
    echo "================================================================================\n";
    echo "  SUMMARY\n";
    echo "================================================================================\n\n";
    echo "Test 1: Global preference DISABLED\n";
    echo "  - shouldNotify(in-app): " . ($shouldNotifyInApp ? 'TRUE ✗' : 'FALSE ✓') . "\n";
    echo "  - shouldNotify(email): " . ($shouldNotifyEmail ? 'TRUE ✗' : 'FALSE ✓') . "\n";
    echo "  - via() channels: " . (empty($channels) ? 'empty ✓' : 'NOT empty ✗') . "\n\n";

    echo "Test 2: Location-specific preference ENABLED (overrides global)\n";
    echo "  - shouldNotify(in-app): " . ($shouldNotifyInAppLoc ? 'TRUE ✓' : 'FALSE ✗') . "\n";
    echo "  - shouldNotify(email): " . ($shouldNotifyEmailLoc ? 'TRUE ✓' : 'FALSE ✗') . "\n\n";

    if (!$shouldNotifyInApp && !$shouldNotifyEmail && empty($channels) && $shouldNotifyInAppLoc && $shouldNotifyEmailLoc) {
        echo "✓ ALL TESTS PASSED - Preferences are being respected correctly!\n";
        echo "  - Global disabled preferences work\n";
        echo "  - Location-specific preferences override global\n\n";
    } else {
        echo "✗ SOME TESTS FAILED - Check the results above\n\n";
    }

} catch (\Exception $e) {
    echo "\n✗ ERROR: {$e->getMessage()}\n";
    echo "  File: {$e->getFile()}:{$e->getLine()}\n\n";
} finally {
    DB::rollBack();
    echo "Test data rolled back (not saved to database)\n\n";
}

echo "================================================================================\n\n";

