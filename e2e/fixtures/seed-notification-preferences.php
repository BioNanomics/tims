<?php

/**
 * Seed or clear test data for notification-preferences e2e tests.
 *
 * Creates two locations with the test user as admin so the full set of
 * notification types is eligible.
 *
 * Usage (local):
 *   ./vendor/bin/sail php e2e/fixtures/seed-notification-preferences.php <email> seed
 *   ./vendor/bin/sail php e2e/fixtures/seed-notification-preferences.php <email> clear
 *
 * Usage (CI):
 *   php e2e/fixtures/seed-notification-preferences.php <email> seed
 *   php e2e/fixtures/seed-notification-preferences.php <email> clear
 */

require __DIR__ . '/../../vendor/autoload.php';
$app = require __DIR__ . '/../../bootstrap/app.php';
$kernel = $app->make(Illuminate\Contracts\Console\Kernel::class);
$kernel->bootstrap();

$email  = $argv[1] ?? 'e2e@example.com';
$action = $argv[2] ?? 'seed';

$user = App\Models\User::where('email', $email)->firstOrFail();

// Location names used by this fixture
$locationNames = ['Prefs E2E Location A', 'Prefs E2E Location B'];

if ($action === 'clear') {
    // Remove notification preferences for this user
    DB::table('notification_preferences')->where('user_id', $user->id)->delete();

    // Detach user from fixture locations and delete them
    $locationIds = App\Models\Location::whereIn('name', $locationNames)->pluck('id');
    if ($locationIds->isNotEmpty()) {
        DB::table('location_user')->where('user_id', $user->id)
            ->whereIn('location_id', $locationIds)
            ->delete();
        App\Models\Location::whereIn('id', $locationIds)->delete();
    }

    echo "Cleared notification preferences test data for {$email}\n";
    exit(0);
}

// --- seed ---

// Clean up any previous fixture data first
DB::table('notification_preferences')->where('user_id', $user->id)->delete();
$existingIds = App\Models\Location::whereIn('name', $locationNames)->pluck('id');
if ($existingIds->isNotEmpty()) {
    DB::table('location_user')->where('user_id', $user->id)
        ->whereIn('location_id', $existingIds)
        ->delete();
    App\Models\Location::whereIn('id', $existingIds)->delete();
}

// Create two locations and attach the user as admin
foreach ($locationNames as $name) {
    $location = App\Models\Location::create(['name' => $name]);
    $location->users()->attach($user->id, ['role' => 'admin']);
}

echo "Seeded 2 locations with admin role for {$email}\n";
