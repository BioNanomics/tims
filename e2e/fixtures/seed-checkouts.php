<?php

/**
 * Seed or clear test data for item-checkout e2e tests.
 *
 * Creates a location with a durable item and an active checkout so the
 * e2e spec can test the checkouts index, checkout, and check-in flows.
 *
 * Usage (local):
 *   ./vendor/bin/sail php e2e/fixtures/seed-checkouts.php <email> seed
 *   ./vendor/bin/sail php e2e/fixtures/seed-checkouts.php <email> clear
 *
 * Usage (CI):
 *   php e2e/fixtures/seed-checkouts.php <email> seed
 *   php e2e/fixtures/seed-checkouts.php <email> clear
 *
 * Returns (seed): JSON with location_id and item_id for the spec to use.
 */

require __DIR__ . '/../../vendor/autoload.php';
$app = require __DIR__ . '/../../bootstrap/app.php';
$kernel = $app->make(Illuminate\Contracts\Console\Kernel::class);
$kernel->bootstrap();

use App\Models\Item;
use App\Models\ItemCheckout;
use App\Models\Location;
use App\Models\User;
use Illuminate\Support\Facades\DB;

$email  = $argv[1] ?? 'e2e@example.com';
$action = $argv[2] ?? 'seed';

$user = User::where('email', $email)->firstOrFail();

// ---------------------------------------------------------------------------
// Clear — remove the test location (cascades to items, checkouts, history)
// ---------------------------------------------------------------------------
$existingLocation = Location::where('name', 'Checkout E2E Lab')->first();
if ($existingLocation) {
    // Delete item checkouts tied to items in this location
    $itemIds = $existingLocation->items()->pluck('id');
    DB::table('item_checkouts')->whereIn('item_id', $itemIds)->delete();
    DB::table('item_history')->whereIn('item_id', $itemIds)->delete();
    $existingLocation->items()->delete();
    // Remove pivot / membership
    DB::table('location_user')->where('location_id', $existingLocation->id)->delete();
    $existingLocation->delete();
}

if ($action === 'clear') {
    echo json_encode(['status' => 'cleared']) . "\n";
    exit(0);
}

// ---------------------------------------------------------------------------
// Seed
// ---------------------------------------------------------------------------

// 1. Create a location and attach the user as admin
$location = Location::create([
    'name'        => 'Checkout E2E Lab',
    'description' => 'Auto-created for e2e checkout tests',
]);

$location->users()->attach($user->id, [
    'role' => 'admin',
]);

// 2. Create a durable item with quantity 10
$item = Item::create([
    'location_id'     => $location->id,
    'name'            => 'E2E Durable Widget',
    'quantity_on_hand' => 10,
    'is_consumable'   => false,
]);

// 3. Create one active checkout (qty 2) so the index page is non-empty
ItemCheckout::create([
    'item_id'            => $item->id,
    'user_id'            => $user->id,
    'quantity'           => 2,
    'checked_out_at'     => now()->subHour(),
    'expected_return_at' => now()->addDays(7),
    'notes'              => 'Seeded checkout for e2e tests',
]);

echo json_encode([
    'status'      => 'seeded',
    'location_id' => $location->id,
    'item_id'     => $item->id,
]) . "\n";
