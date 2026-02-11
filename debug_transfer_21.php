<?php

require __DIR__.'/vendor/autoload.php';

$app = require_once __DIR__.'/bootstrap/app.php';

// Override database connection to use SQLite for development
putenv('DB_CONNECTION=sqlite');
putenv('DB_DATABASE=' . __DIR__ . '/database/database.sqlite');

$app->make(\Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use App\Models\Transfer;
use App\Models\TrustRelationship;

$transferId = 21;
$transfer = Transfer::find($transferId);

if (!$transfer) {
    echo "Transfer #{$transferId} not found\n";
    exit(1);
}

echo "=== TRANSFER #{$transferId} ===\n";
echo "ID: {$transfer->id}\n";
echo "Source Location ID: {$transfer->source_location_id}\n";
echo "Destination Location ID: {$transfer->destination_location_id}\n";
echo "Is Trusted Transfer: " . ($transfer->is_trusted_transfer ? 'true' : 'false') . "\n";
echo "Requested By User ID: {$transfer->requested_by_user_id}\n";
echo "Is Receiver Initiated: " . ($transfer->isReceiverInitiated() ? 'true' : 'false') . "\n";
echo "Status: {$transfer->status}\n";
echo "Charge Applied: " . ($transfer->charge_applied ? 'true' : 'false') . "\n";
echo "Calculated Charge Amount: " . ($transfer->calculated_charge_amount ?? 'null') . "\n";
echo "\n";

echo "=== TRUST RELATIONSHIP ===\n";
$trustRelationship = TrustRelationship::where(function ($q) use ($transfer) {
    $q->where('requester_location_id', $transfer->source_location_id)
      ->where('requested_location_id', $transfer->destination_location_id);
})->orWhere(function ($q) use ($transfer) {
    $q->where('requester_location_id', $transfer->destination_location_id)
      ->where('requested_location_id', $transfer->source_location_id);
})->where('status', 'approved')->whereNull('revoked_at')->first();

if ($trustRelationship) {
    echo "Trust Relationship ID: {$trustRelationship->id}\n";
    echo "Requester Location ID: {$trustRelationship->requester_location_id}\n";
    echo "Requested Location ID: {$trustRelationship->requested_location_id}\n";
    echo "Requester Charge Setting: {$trustRelationship->requester_charge_setting}\n";
    echo "Requested Charge Setting: {$trustRelationship->requested_charge_setting}\n";
    echo "\n";
    
    try {
        $senderChargeSetting = $trustRelationship->getChargeSettingForSender($transfer->source_location_id);
        echo "Sender Charge Setting (for source location {$transfer->source_location_id}): {$senderChargeSetting}\n";
    } catch (\Exception $e) {
        echo "ERROR getting sender charge setting: " . $e->getMessage() . "\n";
    }
} else {
    echo "No trust relationship found!\n";
    echo "This is a problem - the transfer is marked as trusted but no trust relationship exists.\n";
}

echo "\n";
echo "=== EXPECTED FRONTEND PROPS ===\n";
echo "transfer.is_trusted_transfer: " . ($transfer->is_trusted_transfer ? 'true' : 'false') . "\n";
echo "senderChargeSetting: " . ($trustRelationship ? $trustRelationship->getChargeSettingForSender($transfer->source_location_id) : 'null') . "\n";
echo "\n";
echo "=== DIALOG SHOULD APPEAR? ===\n";
$shouldShowDialog = $transfer->is_trusted_transfer && 
                    $trustRelationship && 
                    $trustRelationship->getChargeSettingForSender($transfer->source_location_id) === 'ask';
echo "Condition: transfer.is_trusted_transfer && senderChargeSetting === 'ask'\n";
echo "Result: " . ($shouldShowDialog ? 'YES - Dialog should appear' : 'NO - Dialog will NOT appear') . "\n";

if (!$shouldShowDialog) {
    echo "\n=== WHY DIALOG IS NOT APPEARING ===\n";
    if (!$transfer->is_trusted_transfer) {
        echo "- transfer.is_trusted_transfer is FALSE\n";
    }
    if (!$trustRelationship) {
        echo "- No trust relationship found\n";
    } elseif ($trustRelationship->getChargeSettingForSender($transfer->source_location_id) !== 'ask') {
        echo "- senderChargeSetting is '{$trustRelationship->getChargeSettingForSender($transfer->source_location_id)}' (not 'ask')\n";
    }
}

