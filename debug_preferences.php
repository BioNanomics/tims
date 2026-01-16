<?php

require __DIR__.'/vendor/autoload.php';

$app = require_once __DIR__.'/bootstrap/app.php';
$app->make(\Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use App\Models\User;
use App\Models\NotificationPreference;

$user = User::where('email', 'multi-location@tims.local')->first();

if (!$user) {
    echo "User not found. Run: php artisan migrate:fresh --seed\n";
    exit(1);
}

echo "User: {$user->name} ({$user->email})\n";
echo "Locations: " . $user->locations->pluck('name')->join(', ') . "\n\n";

$location = $user->locations->first();
if (!$location) {
    echo "No locations found for user\n";
    exit(1);
}

echo "Testing with location: {$location->name} (ID: {$location->id})\n\n";

// Check global preferences
echo "=== GLOBAL PREFERENCES ===\n";
$globalPrefs = $user->notificationPreferences()->whereNull('location_id')->get();
foreach ($globalPrefs as $pref) {
    $email = $pref->email_enabled ? 'true' : 'false';
    $inApp = $pref->in_app_enabled ? 'true' : 'false';
    echo "{$pref->notification_type}: email={$email}, in_app={$inApp}\n";
}
if ($globalPrefs->isEmpty()) {
    echo "(No global preferences set - using defaults: email=true, in_app=true)\n";
}
echo "\n";

// Check location-specific preferences
echo "=== LOCATION-SPECIFIC PREFERENCES (Location ID: {$location->id}) ===\n";
$locationPrefs = $user->notificationPreferences()->where('location_id', $location->id)->get();
foreach ($locationPrefs as $pref) {
    $email = $pref->email_enabled ? 'true' : 'false';
    $inApp = $pref->in_app_enabled ? 'true' : 'false';
    echo "{$pref->notification_type}: email={$email}, in_app={$inApp}\n";
}
if ($locationPrefs->isEmpty()) {
    echo "(No location-specific preferences - using global defaults)\n";
}
echo "\n";

// Show all preferences in database for this user
echo "=== ALL PREFERENCES IN DATABASE ===\n";
$allPrefs = NotificationPreference::where('user_id', $user->id)->get();
if ($allPrefs->isEmpty()) {
    echo "(No preferences in database)\n";
} else {
    foreach ($allPrefs as $pref) {
        $locId = $pref->location_id ?? 'NULL (global)';
        $email = $pref->email_enabled ? 'true' : 'false';
        $inApp = $pref->in_app_enabled ? 'true' : 'false';
        echo "Type: {$pref->notification_type}, Location: {$locId}, Email: {$email}, In-App: {$inApp}\n";
    }
}
echo "\n";

// Simulate what the controller does
echo "=== SIMULATING CONTROLLER LOGIC ===\n";
$locationId = $location->id;
$eligibleTypes = $user->getEligibleNotificationTypes();

$globalPrefs = $user->notificationPreferences()
    ->whereNull('location_id')
    ->get()
    ->keyBy('notification_type');

$locationPrefs = $user->notificationPreferences()
    ->where('location_id', $locationId)
    ->get()
    ->keyBy('notification_type');

foreach ($eligibleTypes as $type) {
    $locationPref = $locationPrefs->get($type);
    $globalPref = $globalPrefs->get($type);

    $globalEmailEnabled = $globalPref?->email_enabled ?? true;
    $globalInAppEnabled = $globalPref?->in_app_enabled ?? true;
    $locationEmailEnabled = $locationPref?->email_enabled ?? $globalEmailEnabled;
    $locationInAppEnabled = $locationPref?->in_app_enabled ?? $globalInAppEnabled;

    $hasEmailOverride = $locationPref !== null && $locationEmailEnabled !== $globalEmailEnabled;
    $hasInAppOverride = $locationPref !== null && $locationInAppEnabled !== $globalInAppEnabled;

    echo "\n{$type}:\n";
    echo "  Location pref exists: " . ($locationPref !== null ? 'YES' : 'NO') . "\n";
    echo "  Global email: " . ($globalEmailEnabled ? 'true' : 'false') . "\n";
    echo "  Global in-app: " . ($globalInAppEnabled ? 'true' : 'false') . "\n";
    echo "  Location email: " . ($locationEmailEnabled ? 'true' : 'false') . "\n";
    echo "  Location in-app: " . ($locationInAppEnabled ? 'true' : 'false') . "\n";
    echo "  has_email_override: " . ($hasEmailOverride ? 'TRUE' : 'FALSE') . "\n";
    echo "  has_in_app_override: " . ($hasInAppOverride ? 'TRUE' : 'FALSE') . "\n";
}

