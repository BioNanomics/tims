<?php

/**
 * Seed or clear test data for Location Member Invitations e2e tests.
 *
 * Creates a location with the e2e user as admin, plus:
 *   - A pending email invitation (for a user who has an account)
 *   - A pending email invitation (for a user who does NOT have an account)
 *   - An "Invitee" user who is NOT a member (for accepting invitations)
 *   - An expired invitation (for expired-token tests)
 *
 * Usage (local):
 *   ./vendor/bin/sail php e2e/fixtures/seed-member-invitations.php <email> seed
 *   ./vendor/bin/sail php e2e/fixtures/seed-member-invitations.php <email> clear
 *
 * Usage (CI):
 *   php e2e/fixtures/seed-member-invitations.php <email> seed
 *   php e2e/fixtures/seed-member-invitations.php <email> clear
 *
 * Returns (seed): JSON with location_id, invitee_email, pending_token,
 *                 expired_token, no_account_token, no_account_email.
 */

require __DIR__ . '/../../vendor/autoload.php';
$app = require __DIR__ . '/../../bootstrap/app.php';
$kernel = $app->make(Illuminate\Contracts\Console\Kernel::class);
$kernel->bootstrap();

use App\Models\Location;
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
$existingLocation = Location::where('name', 'Invitations E2E Lab')->first();
if ($existingLocation) {
    DB::table('location_pending_joins')->where('location_id', $existingLocation->id)->delete();
    DB::table('location_member_audit_logs')->where('location_id', $existingLocation->id)->delete();
    DB::table('location_user')->where('location_id', $existingLocation->id)->delete();
    $existingLocation->delete();
}

// Remove helper users (clear related data first)
$helperEmails = [
    'invite-accepter@tims.local',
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
    'name'        => 'Invitations E2E Lab',
    'description' => 'Auto-created for e2e member invitation tests',
]);

$location->users()->attach($user->id, ['role' => 'admin']);

// 2. Create the invitee user (has an account, NOT a member)
$invitee = User::create([
    'name'     => 'Invite Accepter',
    'email'    => 'invite-accepter@tims.local',
    'password' => Hash::make('Password123!'),
]);
$invitee->email_verified_at = now();
$invitee->save();

// 3. Create a pending invitation for the invitee (existing user)
$pendingInvitation = LocationPendingJoin::create([
    'location_id'        => $location->id,
    'type'               => 'email_invitation',
    'email'              => $invitee->email,
    'token'              => LocationPendingJoin::generateToken(),
    'invited_by_user_id' => $user->id,
    'user_id'            => $invitee->id,
    'role'               => 'member',
    'custom_message'     => 'Welcome to our inventory lab!',
    'expires_at'         => now()->addDays(7),
]);

// 4. Create an expired invitation (for expired-token tests)
$expiredInvitation = LocationPendingJoin::create([
    'location_id'        => $location->id,
    'type'               => 'email_invitation',
    'email'              => 'expired-invite@tims.local',
    'token'              => LocationPendingJoin::generateToken(),
    'invited_by_user_id' => $user->id,
    'user_id'            => null,
    'role'               => 'member',
    'custom_message'     => null,
    'expires_at'         => now()->subDays(1),
]);

// 5. Create a pending invitation for a non-existent user (no account)
$noAccountInvitation = LocationPendingJoin::create([
    'location_id'        => $location->id,
    'type'               => 'email_invitation',
    'email'              => 'no-account-invitee@tims.local',
    'token'              => LocationPendingJoin::generateToken(),
    'invited_by_user_id' => $user->id,
    'user_id'            => null,
    'role'               => 'inventory_manager',
    'custom_message'     => null,
    'expires_at'         => now()->addDays(7),
]);

echo json_encode([
    'status'           => 'seeded',
    'location_id'      => $location->id,
    'invitee_email'    => $invitee->email,
    'pending_token'    => $pendingInvitation->token,
    'expired_token'    => $expiredInvitation->token,
    'no_account_token' => $noAccountInvitation->token,
    'no_account_email' => 'no-account-invitee@tims.local',
]) . "\n";
