#!/usr/bin/env php
<?php

// Run migrations directly
require __DIR__.'/vendor/autoload.php';

$app = require_once __DIR__.'/bootstrap/app.php';

$kernel = $app->make(Illuminate\Contracts\Console\Kernel::class);

$status = $kernel->call('migrate', ['--force' => true]);

echo "Migration exit code: " . $status . "\n";

// Now check the schema
$pdo = new PDO('mysql:host=127.0.0.1;port=3307;dbname=tims', 'sail', 'password');

$results = [];

// Check trust_relationships table
$stmt = $pdo->query("SHOW COLUMNS FROM trust_relationships LIKE 'balance'");
$results['trust_relationships_has_balance'] = $stmt->rowCount() > 0;

$stmt = $pdo->query("SHOW COLUMNS FROM trust_relationships LIKE 'requester_charge_setting'");
$results['trust_relationships_has_requester_charge_setting'] = $stmt->rowCount() > 0;

$stmt = $pdo->query("SHOW COLUMNS FROM trust_relationships LIKE 'requested_charge_setting'");
$results['trust_relationships_has_requested_charge_setting'] = $stmt->rowCount() > 0;

$stmt = $pdo->query("SHOW COLUMNS FROM trust_relationships LIKE 'notes'");
$results['trust_relationships_has_notes'] = $stmt->rowCount() > 0;

$stmt = $pdo->query("SHOW COLUMNS FROM trust_relationships LIKE 'emergency_override'");
$results['trust_relationships_has_emergency_override'] = $stmt->rowCount() > 0;

// Check locations table
$stmt = $pdo->query("SHOW COLUMNS FROM locations LIKE 'allow_negative_trust_balance'");
$results['locations_has_allow_negative_trust_balance'] = $stmt->rowCount() > 0;

// Check transfers table
$stmt = $pdo->query("SHOW COLUMNS FROM transfers LIKE 'trust_relationship_transaction_id'");
$results['transfers_has_trust_relationship_transaction_id'] = $stmt->rowCount() > 0;

$stmt = $pdo->query("SHOW COLUMNS FROM transfers LIKE 'charge_applied'");
$results['transfers_has_charge_applied'] = $stmt->rowCount() > 0;

$stmt = $pdo->query("SHOW COLUMNS FROM transfers LIKE 'charge_amount'");
$results['transfers_has_charge_amount'] = $stmt->rowCount() > 0;

// Check if trust_relationship_transactions table exists
$stmt = $pdo->query("SHOW TABLES LIKE 'trust_relationship_transactions'");
$results['trust_relationship_transactions_exists'] = $stmt->rowCount() > 0;

echo "\n=== VERIFICATION RESULTS ===\n";
foreach ($results as $key => $value) {
    echo $key . ": " . ($value ? "✓ YES" : "✗ NO") . "\n";
}

$allPassed = !in_array(false, $results, true);
echo "\n" . ($allPassed ? "✓ ALL CHECKS PASSED!" : "✗ SOME CHECKS FAILED") . "\n";

exit($allPassed ? 0 : 1);

