<?php

/**
 * Seed or clear test data for Location Members e2e tests.
 *
 * Creates a location with the e2e user as admin, plus:
 *   - "Alice Member" attached as a member (for role-change / suspend / remove tests)
 *   - "Charlie Addable" who exists but is NOT a member (for add-member tests)
 *   - "Bob Requester" with a pending join-link request (for approve tests)
 *   - "Dana Requester" with a pending join-link request (for reject tests)
 *
 * Usage (local):
 *   ./vendor/bin/sail php e2e/fixtures/seed-location-members.php <email> seed
 *   ./vendor/bin/sail php e2e/fixtures/seed-location-members.php <email> clear
 *
 * Usage (CI):
 *   php e2e/fixtures/seed-location-members.php <email> seed
 *   php e2e/fixtures/seed-location-members.php <email> clear
 *
 * Returns (seed): JSON with location_id for the spec to use.
 */

require __DIR__ . '/../../vendor/autoload.php';
$app = require __DIR__ . '/../../bootstrap/app.php';
$kernel = $app->make(Illuminate\Contracts\Console\Kernel::class);
$kernel->bootstrap();

use App\Models\Location;
use App\Models\LocationJoinToken;
use App\Models\LocationPendingJoin;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;

$email  = $argv[1] ?? 'e2e@example.com';
$action = $argv[2] ?? 'seed';

$user = User::where('email', $email)->firstOrFail();

// ---------------------------------------------------------------------------
// Clear — remove the test location and helper users
// ---------------------------------------------------------------------------
$existingLocation = Location::where('name', 'Members E2E Lab')->first();
if ($existingLocation) {
    // Remove pending joins, join tokens, audit logs, then location
    DB::table('location_pending_joins')->where('location_id', $existingLocation->id)->delete();
    DB::table('location_join_tokens')->where('location_id', $existingLocation->id)->delete();
    DB::table('location_member_audit_logs')->where('location_id', $existingLocation->id)->delete();
    DB::table('location_user')->where('location_id', $existingLocation->id)->delete();
    $existingLocation->delete();
}

// Remove helper users (clear related data first)
$helperEmails = [
    'member-alice@tims.local',
    'member-charlie@tims.local',
    'join-bob@tims.local',
    'join-dana@tims.local',
];
$helperIds = User::whereIn('email', $helperEmails)->pluck('id');

if ($helperIds->isNotEmpty()) {
    DB::table('location_user')->whereIn('user_id', $helperIds)->delete();
    DB::table('location_pending_joins')->whereIn('user_id', $helperIds)->delete();
    DB::table('notifications')->whereIn('notifiable_id', $helperIds)->delete();
    User::whereIn('id', $helperIds)->forceDelete();
}

if ($action === 'clear') {
    echo json_encode(['status' => 'cleared']) . "\n";
    exit(0);
}

// ---------------------------------------------------------------------------
// Seed
// ---------------------------------------------------------------------------

// 1. Create location, attach e2e user as admin
$location = Location::create([
    'name'        => 'Members E2E Lab',
    'description' => 'Auto-created for e2e location-members tests',
]);

$location->users()->attach($user->id, ['role' => 'admin']);

// 2. Create helper users
$alice = User::create([
    'name'              => 'Alice Member',
    'email'             => 'member-alice@tims.local',
    'password'          => Hash::make('Password123!'),
    'email_verified_at' => now(),
]);

$charlie = User::create([
    'name'              => 'Charlie Addable',
    'email'             => 'member-charlie@tims.local',
    'password'          => Hash::make('Password123!'),
    'email_verified_at' => now(),
]);

$bob = User::create([
    'name'              => 'Bob Requester',
    'email'             => 'join-bob@tims.local',
    'password'          => Hash::make('Password123!'),
    'email_verified_at' => now(),
]);

$dana = User::create([
    'name'              => 'Dana Requester',
    'email'             => 'join-dana@tims.local',
    'password'          => Hash::make('Password123!'),
    'email_verified_at' => now(),
]);

// 3. Attach Alice as a member
$location->users()->attach($alice->id, ['role' => 'member']);

// 4. Create a join token (needed for join-link requests)
$joinToken = LocationJoinToken::create([
    'location_id'        => $location->id,
    'created_by_user_id' => $user->id,
    'token'              => bin2hex(random_bytes(32)),
    'default_role'       => 'member',
    'expires_at'         => now()->addDays(7),
    'max_uses'           => null,
    'uses_count'         => 0,
    'is_active'          => true,
]);

// 5. Create pending join-link requests from Bob and Dana
LocationPendingJoin::create([
    'location_id'        => $location->id,
    'join_token_id'      => $joinToken->id,
    'type'               => 'join_link_request',
    'user_id'            => $bob->id,
    'status'             => 'pending',
    'role'               => 'member',
    'expires_at'         => now()->addDays(7),
]);

LocationPendingJoin::create([
    'location_id'        => $location->id,
    'join_token_id'      => $joinToken->id,
    'type'               => 'join_link_request',
    'user_id'            => $dana->id,
    'status'             => 'pending',
    'role'               => 'member',
    'expires_at'         => now()->addDays(7),
]);

echo json_encode([
    'status'      => 'seeded',
    'location_id' => $location->id,
]) . "\n";
