<?php

/**
 * Seed or clear test data for trust-relationship e2e tests.
 *
 * Creates two locations owned by different users so we can test the full
 * trust-relationship lifecycle: send request, view pending, approve/reject,
 * view details, and revoke — all from two different browser contexts.
 *
 * Usage (local):
 *   ./vendor/bin/sail php e2e/fixtures/seed-trust-relationships.php seed
 *   ./vendor/bin/sail php e2e/fixtures/seed-trust-relationships.php clear
 *
 * Returns (seed): JSON with location IDs and user credentials.
 */

require __DIR__ . '/../../vendor/autoload.php';
$app = require __DIR__ . '/../../bootstrap/app.php';
$kernel = $app->make(Illuminate\Contracts\Console\Kernel::class);
$kernel->bootstrap();

use App\Models\Location;
use App\Models\TrustRelationship;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;

$action = $argv[1] ?? 'seed';

// ---------------------------------------------------------------------------
// Constants
// ---------------------------------------------------------------------------

$LOC_A_NAME  = 'Trust E2E Lab Alpha';
$LOC_B_NAME  = 'Trust E2E Lab Beta';
$USER_A_EMAIL = 'trust-e2e-alpha@tims.local';
$USER_B_EMAIL = 'trust-e2e-beta@tims.local';

// ---------------------------------------------------------------------------
// Clear — remove test locations, users, and relationships
// ---------------------------------------------------------------------------

$locA = Location::where('name', $LOC_A_NAME)->first();
$locB = Location::where('name', $LOC_B_NAME)->first();

$locationIds = array_filter([$locA?->id, $locB?->id]);

if (count($locationIds) > 0) {
    TrustRelationship::whereIn('requester_location_id', $locationIds)
        ->orWhereIn('requested_location_id', $locationIds)
        ->delete();

    DB::table('location_user')->whereIn('location_id', $locationIds)->delete();
}

if ($locA) {
    $locA->delete();
}
if ($locB) {
    $locB->delete();
}

// Remove test users
User::where('email', $USER_A_EMAIL)->delete();
User::where('email', $USER_B_EMAIL)->delete();

if ($action === 'clear') {
    echo json_encode(['status' => 'cleared']) . "\n";
    exit(0);
}

// ---------------------------------------------------------------------------
// Seed
// ---------------------------------------------------------------------------

// 1. Create two test users (email_verified_at is not mass-assignable)
$userA = User::create([
    'name'     => 'Trust E2E Alpha Admin',
    'email'    => $USER_A_EMAIL,
    'password' => Hash::make('password'),
]);
$userA->forceFill(['email_verified_at' => now()])->save();

$userB = User::create([
    'name'     => 'Trust E2E Beta Admin',
    'email'    => $USER_B_EMAIL,
    'password' => Hash::make('password'),
]);
$userB->forceFill(['email_verified_at' => now()])->save();

// 2. Create two locations
$locA = Location::create([
    'name'        => $LOC_A_NAME,
    'description' => 'Auto-created for e2e trust relationship tests (requester)',
]);

$locB = Location::create([
    'name'        => $LOC_B_NAME,
    'description' => 'Auto-created for e2e trust relationship tests (target)',
]);

// 3. Attach users as admins
$locA->users()->attach($userA->id, ['role' => 'admin']);
$locB->users()->attach($userB->id, ['role' => 'admin']);

echo json_encode([
    'status'         => 'seeded',
    'location_a_id'  => $locA->id,
    'location_b_id'  => $locB->id,
    'user_a_email'   => $USER_A_EMAIL,
    'user_b_email'   => $USER_B_EMAIL,
]) . "\n";
