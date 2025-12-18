#!/usr/bin/env php
<?php

echo "Fixing migration issues...\n\n";

// Connect to database (from inside Docker container, use 'mariadb' as host)
$pdo = new PDO('mysql:host=mariadb;port=3306;dbname=tims', 'sail', 'password');

// Drop the existing trust_relationship_transactions table
echo "Dropping existing trust_relationship_transactions table...\n";
$pdo->exec("DROP TABLE IF EXISTS trust_relationship_transactions");
echo "✓ Table dropped\n\n";

// Now run migrations
echo "Running migrations...\n";
require __DIR__.'/vendor/autoload.php';

$app = require_once __DIR__.'/bootstrap/app.php';
$kernel = $app->make(Illuminate\Contracts\Console\Kernel::class);
$status = $kernel->call('migrate', ['--force' => true]);

echo "\nMigration exit code: " . $status . "\n\n";

// Verify the schema
echo "=== VERIFICATION ===\n";

$checks = [
    'trust_relationships.balance' => "SHOW COLUMNS FROM trust_relationships LIKE 'balance'",
    'trust_relationships.requester_charge_setting' => "SHOW COLUMNS FROM trust_relationships LIKE 'requester_charge_setting'",
    'trust_relationships.requested_charge_setting' => "SHOW COLUMNS FROM trust_relationships LIKE 'requested_charge_setting'",
    'trust_relationships.notes' => "SHOW COLUMNS FROM trust_relationships LIKE 'notes'",
    'trust_relationships.emergency_override' => "SHOW COLUMNS FROM trust_relationships LIKE 'emergency_override'",
    'locations.allow_negative_trust_balance' => "SHOW COLUMNS FROM locations LIKE 'allow_negative_trust_balance'",
    'transfers.trust_relationship_transaction_id' => "SHOW COLUMNS FROM transfers LIKE 'trust_relationship_transaction_id'",
    'transfers.charge_applied' => "SHOW COLUMNS FROM transfers LIKE 'charge_applied'",
    'transfers.charge_amount' => "SHOW COLUMNS FROM transfers LIKE 'charge_amount'",
    'trust_relationship_transactions table' => "SHOW TABLES LIKE 'trust_relationship_transactions'",
];

$allPassed = true;
foreach ($checks as $name => $query) {
    $stmt = $pdo->query($query);
    $exists = $stmt->rowCount() > 0;
    echo ($exists ? "✓" : "✗") . " {$name}\n";
    if (!$exists) $allPassed = false;
}

echo "\n" . ($allPassed ? "✓✓✓ ALL MIGRATIONS SUCCESSFUL! ✓✓✓" : "✗✗✗ SOME MIGRATIONS FAILED ✗✗✗") . "\n";

exit($allPassed ? 0 : 1);

