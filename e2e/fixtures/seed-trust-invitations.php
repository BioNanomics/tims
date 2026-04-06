<?php

/**
 * Seed or clear test data for trust-invitation e2e tests.
 *
 * Creates a location with the e2e user as admin so they can request trust
 * via an invitation token. Also cleans up any tokens/relationships created
 * by previous runs.
 *
 * Usage (local):
 *   ./vendor/bin/sail php e2e/fixtures/seed-trust-invitations.php <email> seed
 *   ./vendor/bin/sail php e2e/fixtures/seed-trust-invitations.php <email> clear
 *
 * Returns (seed): JSON with location_id for the spec to use.
 */

require __DIR__ . '/../../vendor/autoload.php';
$app = require __DIR__ . '/../../bootstrap/app.php';
$kernel = $app->make(Illuminate\Contracts\Console\Kernel::class);
$kernel->bootstrap();

use App\Models\Location;
use App\Models\TrustRelationship;
use App\Models\TrustRelationshipInvitationToken;
use App\Models\User;
use Illuminate\Support\Facades\DB;

$email  = $argv[1] ?? 'e2e@example.com';
$action = $argv[2] ?? 'seed';

$user = User::where('email', $email)->firstOrFail();

// ---------------------------------------------------------------------------
// Clear — remove the test location, invitation tokens, and relationships
// ---------------------------------------------------------------------------

// Remove relationships involving the e2e test location
$existingLocation = Location::where('name', 'Trust Invitation E2E Lab')->first();
if ($existingLocation) {
    // Remove trust relationships where this location is involved
    TrustRelationship::where('requester_location_id', $existingLocation->id)
        ->orWhere('requested_location_id', $existingLocation->id)
        ->delete();

    // Remove invitation tokens for this location
    TrustRelationshipInvitationToken::where('location_id', $existingLocation->id)->delete();

    DB::table('location_user')->where('location_id', $existingLocation->id)->delete();
    $existingLocation->delete();
}

// Also clean up any stale invitation tokens on Central Supply (location 1)
// that were created by previous e2e runs (identified by the e2e user)
TrustRelationshipInvitationToken::where('location_id', 1)
    ->where('created_by_user_id', $user->id)
    ->delete();

if ($action === 'clear') {
    echo json_encode(['status' => 'cleared']) . "\n";
    exit(0);
}

// ---------------------------------------------------------------------------
// Seed
// ---------------------------------------------------------------------------

// 1. Create a location for the e2e user so they can accept invitations
$location = Location::create([
    'name'        => 'Trust Invitation E2E Lab',
    'description' => 'Auto-created for e2e trust invitation tests',
]);

$location->users()->attach($user->id, [
    'role' => 'admin',
]);

// 2. Also attach the e2e user as admin to Central Supply (location 1)
//    so they can generate invitation tokens from there
$centralSupply = Location::find(1);
if ($centralSupply && !$centralSupply->users()->where('user_id', $user->id)->exists()) {
    $centralSupply->users()->attach($user->id, [
        'role' => 'admin',
    ]);
}

echo json_encode([
    'status'      => 'seeded',
    'location_id' => $location->id,
]) . "\n";
