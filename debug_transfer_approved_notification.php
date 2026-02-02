<?php

/**
 * Debug script to test TransferApprovedNotification with disabled preferences
 * 
 * This script simulates the exact scenario where a user has disabled
 * transfer_approved notifications globally, but is still receiving them.
 */

require __DIR__.'/vendor/autoload.php';

$app = require_once __DIR__.'/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use App\Models\Location;
use App\Models\NotificationPreference;
use App\Models\Transfer;
use App\Models\User;
use App\Notifications\TransferApprovedNotification;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

echo "\n";
echo "================================================================================\n";
echo "  DEBUG: TransferApprovedNotification with Disabled Preference\n";
echo "================================================================================\n\n";

// Start a database transaction so we can rollback everything
DB::beginTransaction();

try {
    // Step 1: Create a test user
    echo "Step 1: Creating test user...\n";
    $user = User::create([
        'name' => 'Debug Test Manager',
        'email' => 'debug.test.' . time() . '@example.com',
        'password' => bcrypt('password'),
    ]);
    echo "  ✓ Created user: {$user->email} (ID: {$user->id})\n\n";

    // Step 2: Create locations
    echo "Step 2: Creating locations...\n";
    $sourceLocation = Location::create([
        'name' => 'Debug Source Lab ' . time(),
        'type' => 'lab',
    ]);
    $destLocation = Location::create([
        'name' => 'Debug Dest Lab ' . time(),
        'type' => 'lab',
    ]);
    echo "  ✓ Source location: {$sourceLocation->name} (ID: {$sourceLocation->id})\n";
    echo "  ✓ Destination location: {$destLocation->name} (ID: {$destLocation->id})\n\n";

    // Step 3: Attach user as admin to source location
    echo "Step 3: Attaching user to source location...\n";
    $sourceLocation->users()->attach($user->id, ['role' => 'admin']);
    echo "  ✓ User attached as admin\n\n";

    // Step 4: Create GLOBAL preference to DISABLE notifications
    echo "Step 4: Creating GLOBAL preference to DISABLE transfer_approved...\n";
    $preference = NotificationPreference::create([
        'user_id' => $user->id,
        'location_id' => null, // Global preference
        'notification_type' => 'transfer_approved',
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
        ->where('notification_type', 'transfer_approved')
        ->first();
    
    if (!$savedPref) {
        echo "  ✗ ERROR: Preference not found in database!\n";
        exit(1);
    }
    echo "  ✓ Preference exists in database\n";
    echo "  ✓ Email enabled: " . ($savedPref->email_enabled ? 'true' : 'FALSE') . "\n";
    echo "  ✓ In-app enabled: " . ($savedPref->in_app_enabled ? 'true' : 'FALSE') . "\n\n";

    // Step 6: Create an approved transfer
    echo "Step 6: Creating approved transfer...\n";
    $transfer = Transfer::create([
        'source_location_id' => $sourceLocation->id,
        'destination_location_id' => $destLocation->id,
        'status' => 'approved',
        'quantity_requested' => 10,
        'quantity_approved' => 10,
        'requested_by_user_id' => $user->id,
        'approved_by_user_id' => $user->id,
    ]);
    echo "  ✓ Transfer created (ID: {$transfer->id})\n\n";

    // Step 7: Test shouldNotify() directly
    echo "Step 7: Testing NotificationPreference::shouldNotify() directly...\n";
    $shouldNotifyInApp = NotificationPreference::shouldNotify($user, 'transfer_approved', $sourceLocation, 'in_app');
    $shouldNotifyEmail = NotificationPreference::shouldNotify($user, 'transfer_approved', $sourceLocation, 'email');
    
    echo "  Result for in-app: " . ($shouldNotifyInApp ? 'YES (WRONG!)' : 'NO (correct)') . "\n";
    echo "  Result for email: " . ($shouldNotifyEmail ? 'YES (WRONG!)' : 'NO (correct)') . "\n\n";

    if ($shouldNotifyInApp || $shouldNotifyEmail) {
        echo "  ⚠️  WARNING: shouldNotify() returned true when it should be false!\n\n";
    }

    // Step 8: Test notification via() method
    echo "Step 8: Testing TransferApprovedNotification::via() method...\n";
    $notification = new TransferApprovedNotification($transfer);
    $channels = $notification->via($user);
    
    echo "  Channels returned: ";
    if (empty($channels)) {
        echo "NONE (empty array) ✓ CORRECT\n";
    } else {
        echo implode(', ', $channels) . " ✗ WRONG - should be empty!\n";
    }
    echo "  Channels count: " . count($channels) . "\n\n";

    // Step 9: Check the logs
    echo "Step 9: Check the notification logs for detailed debug info\n";
    echo "  Run: tail -f storage/logs/laravel.log | grep 'NotificationPreference\\|TransferApproved'\n\n";

    // Summary
    echo "================================================================================\n";
    echo "  SUMMARY\n";
    echo "================================================================================\n\n";
    echo "Expected behavior:\n";
    echo "  - shouldNotify() should return FALSE for both channels\n";
    echo "  - via() should return an empty array []\n";
    echo "  - No notification should be sent\n\n";
    
    echo "Actual results:\n";
    echo "  - shouldNotify(in-app): " . ($shouldNotifyInApp ? 'TRUE ✗' : 'FALSE ✓') . "\n";
    echo "  - shouldNotify(email): " . ($shouldNotifyEmail ? 'TRUE ✗' : 'FALSE ✓') . "\n";
    echo "  - via() channels: " . (empty($channels) ? 'empty ✓' : 'NOT empty ✗') . "\n\n";

    if (!$shouldNotifyInApp && !$shouldNotifyEmail && empty($channels)) {
        echo "✓ ALL TESTS PASSED - Preferences are being respected!\n\n";
    } else {
        echo "✗ TESTS FAILED - Preferences are NOT being respected!\n";
        echo "  This explains why users are receiving notifications they disabled.\n\n";
    }

} catch (\Exception $e) {
    echo "\n✗ ERROR: {$e->getMessage()}\n";
    echo "  File: {$e->getFile()}:{$e->getLine()}\n\n";
    echo "Stack trace:\n{$e->getTraceAsString()}\n\n";
} finally {
    // Rollback the transaction to clean up test data
    DB::rollBack();
    echo "Test data rolled back (not saved to database)\n\n";
}

echo "================================================================================\n\n";

