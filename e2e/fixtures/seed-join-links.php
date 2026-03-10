<?php

/**
 * Seed or clear test data for Location Join Links e2e tests.
 *
 * Creates a location with the e2e user as admin, plus:
 *   - An active join token (7-day expiry, unlimited uses, "member" role)
 *   - An expired join token (for invalid-token tests)
 *   - "Join Joiner" user who is NOT a member (for join-via-link tests)
 *
 * Usage (local):
 *   ./vendor/bin/sail php e2e/fixtures/seed-join-links.php <email> seed
 *   ./vendor/bin/sail php e2e/fixtures/seed-join-links.php <email> clear
 *
 * Usage (CI):
 *   php e2e/fixtures/seed-join-links.php <email> seed
 *   php e2e/fixtures/seed-join-links.php <email> clear
 *
 * Returns (seed): JSON with location_id, active_token, expired_token, joiner_email.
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
$existingLocation = Location::where('name', 'Join Links E2E Lab')->first();
if ($existingLocation) {
    DB::table('location_pending_joins')->where('location_id', $existingLocation->id)->delete();
    DB::table('location_join_tokens')->where('location_id', $existingLocation->id)->delete();
    DB::table('location_member_audit_logs')->where('location_id', $existingLocation->id)->delete();
    DB::table('location_user')->where('location_id', $existingLocation->id)->delete();
    $existingLocation->delete();
}

// Remove helper users (clear related data first)
$helperEmails = [
    'join-joiner@tims.local',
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
    'name'        => 'Join Links E2E Lab',
    'description' => 'Auto-created for e2e join-links tests',
]);

$location->users()->attach($user->id, ['role' => 'admin']);

// 2. Create a user who is NOT a member (will use join link)
$joiner = User::create([
    'name'     => 'Join Joiner',
    'email'    => 'join-joiner@tims.local',
    'password' => Hash::make('Password123!'),
]);
// email_verified_at is not fillable — set it explicitly
$joiner->email_verified_at = now();
$joiner->save();

// 3. Create an active join token
$activeToken = LocationJoinToken::create([
    'location_id'        => $location->id,
    'created_by_user_id' => $user->id,
    'token'              => bin2hex(random_bytes(32)),
    'default_role'       => 'member',
    'expires_at'         => now()->addDays(7),
    'max_uses'           => null,
    'uses_count'         => 0,
    'is_active'          => true,
]);

// 4. Create an expired join token (for invalid/expired token tests)
$expiredToken = LocationJoinToken::create([
    'location_id'        => $location->id,
    'created_by_user_id' => $user->id,
    'token'              => bin2hex(random_bytes(32)),
    'default_role'       => 'member',
    'expires_at'         => now()->subDays(1),
    'max_uses'           => null,
    'uses_count'         => 0,
    'is_active'          => true,
]);

echo json_encode([
    'status'        => 'seeded',
    'location_id'   => $location->id,
    'active_token'  => $activeToken->token,
    'expired_token' => $expiredToken->token,
    'joiner_email'  => $joiner->email,
]) . "\n";
