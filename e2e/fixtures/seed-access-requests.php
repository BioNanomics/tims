<?php

/**
 * Seed or clear test data for access-request e2e tests.
 *
 * Creates a location with the e2e user as admin, plus two other users
 * who have pending access requests so the spec can test index, approve,
 * and reject flows.
 *
 * Usage (local):
 *   ./vendor/bin/sail php e2e/fixtures/seed-access-requests.php <email> seed
 *   ./vendor/bin/sail php e2e/fixtures/seed-access-requests.php <email> clear
 *
 * Usage (CI):
 *   php e2e/fixtures/seed-access-requests.php <email> seed
 *   php e2e/fixtures/seed-access-requests.php <email> clear
 *
 * Returns (seed): JSON with location_id for the spec to use.
 */

require __DIR__ . '/../../vendor/autoload.php';
$app = require __DIR__ . '/../../bootstrap/app.php';
$kernel = $app->make(Illuminate\Contracts\Console\Kernel::class);
$kernel->bootstrap();

use App\Models\AccessRequest;
use App\Models\Location;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;

$email  = $argv[1] ?? 'e2e@example.com';
$action = $argv[2] ?? 'seed';

$user = User::where('email', $email)->firstOrFail();

// ---------------------------------------------------------------------------
// Clear — remove the test location and requester users
// ---------------------------------------------------------------------------
$existingLocation = Location::where('name', 'Access Request E2E Lab')->first();
if ($existingLocation) {
    AccessRequest::where('location_id', $existingLocation->id)->delete();
    DB::table('location_user')->where('location_id', $existingLocation->id)->delete();
    $existingLocation->delete();
}

// Remove test requester users (clear any related data first)
$requesterEmails = ['requester-one@tims.local', 'requester-two@tims.local'];
$requesterIds = User::whereIn('email', $requesterEmails)->pluck('id');

if ($requesterIds->isNotEmpty()) {
    DB::table('location_user')->whereIn('user_id', $requesterIds)->delete();
    DB::table('access_requests')->whereIn('user_id', $requesterIds)->delete();
    DB::table('notifications')->whereIn('notifiable_id', $requesterIds)->delete();
    // forceDelete to bypass SoftDeletes
    User::whereIn('id', $requesterIds)->forceDelete();
}

if ($action === 'clear') {
    echo json_encode(['status' => 'cleared']) . "\n";
    exit(0);
}

// ---------------------------------------------------------------------------
// Seed
// ---------------------------------------------------------------------------

// 1. Create a location and attach the e2e user as admin
$location = Location::create([
    'name'        => 'Access Request E2E Lab',
    'description' => 'Auto-created for e2e access request tests',
]);

$location->users()->attach($user->id, [
    'role' => 'admin',
]);

// 2. Create (or reuse) two requester users
$requesterOne = User::firstOrCreate(
    ['email' => 'requester-one@tims.local'],
    [
        'name'              => 'Alice Requester',
        'password'          => Hash::make('Password123!'),
        'email_verified_at' => now(),
    ]
);

$requesterTwo = User::firstOrCreate(
    ['email' => 'requester-two@tims.local'],
    [
        'name'              => 'Bob Requester',
        'password'          => Hash::make('Password123!'),
        'email_verified_at' => now(),
    ]
);

// 3. Create pending access requests from both users
AccessRequest::create([
    'user_id'     => $requesterOne->id,
    'location_id' => $location->id,
    'status'      => 'pending',
    'message'     => 'Hi, I would like to join this lab for research purposes.',
]);

AccessRequest::create([
    'user_id'     => $requesterTwo->id,
    'location_id' => $location->id,
    'status'      => 'pending',
    'message'     => null,
]);

echo json_encode([
    'status'      => 'seeded',
    'location_id' => $location->id,
]) . "\n";
