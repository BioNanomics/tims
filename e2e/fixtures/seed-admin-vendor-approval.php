<?php

/**
 * Seed test data for Admin Vendor Approval E2E tests.
 *
 * Creates a location attached to the test user (as admin), then creates
 * two vendors with pending global approval requests so the admin UI has
 * data to approve/reject. Also promotes the test user to system admin.
 *
 * Usage (local):
 *   ./vendor/bin/sail php e2e/fixtures/seed-admin-vendor-approval.php <email> seed
 *   ./vendor/bin/sail php e2e/fixtures/seed-admin-vendor-approval.php <email> clear
 *
 * Usage (CI):
 *   php e2e/fixtures/seed-admin-vendor-approval.php <email> seed
 *   php e2e/fixtures/seed-admin-vendor-approval.php <email> clear
 */

require __DIR__ . '/../../vendor/autoload.php';
$app = require __DIR__ . '/../../bootstrap/app.php';
$kernel = $app->make(Illuminate\Contracts\Console\Kernel::class);
$kernel->bootstrap();

$email  = $argv[1] ?? 'e2e@example.com';
$action = $argv[2] ?? 'seed';

$user = App\Models\User::where('email', $email)->firstOrFail();

$locationName   = 'Admin Vendor Approval E2E Location';
$vendorNames    = ['Pending Approve Vendor E2E', 'Pending Reject Vendor E2E'];

if ($action === 'clear') {
    // Revoke system admin (is_admin is not in $fillable, so use forceFill)
    $user->forceFill(['is_admin' => false])->save();

    // Remove vendors
    App\Models\Vendor::whereIn('name', $vendorNames)->delete();

    // Detach user from fixture location and delete it
    $location = App\Models\Location::where('name', $locationName)->first();
    if ($location) {
        $location->users()->detach($user->id);
        $location->delete();
    }

    echo "Cleared admin vendor approval test data for {$email}\n";
    exit(0);
}

// --- seed ---

// Clean up any previous fixture data first
App\Models\Vendor::whereIn('name', $vendorNames)->delete();
$existingLocation = App\Models\Location::where('name', $locationName)->first();
if ($existingLocation) {
    $existingLocation->users()->detach($user->id);
    $existingLocation->delete();
}

// Promote user to system admin (is_admin is not in $fillable, so use forceFill)
$user->forceFill(['is_admin' => true])->save();

// Create a location and attach the user as admin
$location = App\Models\Location::create(['name' => $locationName]);
$location->users()->attach($user->id, ['role' => 'admin']);

// Create two vendors with pending global approval
foreach ($vendorNames as $name) {
    App\Models\Vendor::create([
        'name'                          => $name,
        'website'                       => 'https://' . Illuminate\Support\Str::slug($name) . '.com',
        'location_id'                   => $location->id,
        'created_by_user_id'            => $user->id,
        'is_global'                     => false,
        'global_approval_status'        => 'pending',
        'global_approval_requested_at'  => now(),
    ]);
}

echo "Seeded admin vendor approval test data for {$email}\n";
