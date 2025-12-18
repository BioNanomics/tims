#!/usr/bin/env php
<?php

require __DIR__.'/vendor/autoload.php';

$app = require_once __DIR__.'/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

echo "Checking database schema...\n\n";

// Check trust_relationships table
echo "=== trust_relationships table ===\n";
if (Schema::hasTable('trust_relationships')) {
    $columns = Schema::getColumnListing('trust_relationships');
    echo "Columns: " . implode(', ', $columns) . "\n";
    
    $hasBalance = in_array('balance', $columns);
    $hasRequesterCharge = in_array('requester_charge_setting', $columns);
    $hasRequestedCharge = in_array('requested_charge_setting', $columns);
    
    echo "Has balance column: " . ($hasBalance ? 'YES' : 'NO') . "\n";
    echo "Has requester_charge_setting: " . ($hasRequesterCharge ? 'YES' : 'NO') . "\n";
    echo "Has requested_charge_setting: " . ($hasRequestedCharge ? 'YES' : 'NO') . "\n";
} else {
    echo "Table does not exist!\n";
}

echo "\n=== trust_relationship_transactions table ===\n";
if (Schema::hasTable('trust_relationship_transactions')) {
    $columns = Schema::getColumnListing('trust_relationship_transactions');
    echo "Columns: " . implode(', ', $columns) . "\n";
    echo "Table exists: YES\n";
} else {
    echo "Table does not exist!\n";
}

echo "\n=== locations table ===\n";
if (Schema::hasTable('locations')) {
    $columns = Schema::getColumnListing('locations');
    $hasAllowNegative = in_array('allow_negative_trust_balance', $columns);
    echo "Has allow_negative_trust_balance: " . ($hasAllowNegative ? 'YES' : 'NO') . "\n";
} else {
    echo "Table does not exist!\n";
}

echo "\n=== transfers table ===\n";
if (Schema::hasTable('transfers')) {
    $columns = Schema::getColumnListing('transfers');
    $hasTrTransaction = in_array('trust_relationship_transaction_id', $columns);
    $hasChargeApplied = in_array('charge_applied', $columns);
    $hasChargeAmount = in_array('charge_amount', $columns);
    
    echo "Has trust_relationship_transaction_id: " . ($hasTrTransaction ? 'YES' : 'NO') . "\n";
    echo "Has charge_applied: " . ($hasChargeApplied ? 'YES' : 'NO') . "\n";
    echo "Has charge_amount: " . ($hasChargeAmount ? 'YES' : 'NO') . "\n";
} else {
    echo "Table does not exist!\n";
}

echo "\n=== Migration Status ===\n";
$migrations = DB::table('migrations')
    ->where('migration', 'like', '%2025_12_18%')
    ->orderBy('id')
    ->get();

foreach ($migrations as $migration) {
    echo "- {$migration->migration} (batch {$migration->batch})\n";
}

echo "\nDone!\n";

