#!/bin/bash

echo "========================================="
echo "Trust Relationship Refactor - Phase 1"
echo "Migration Execution and Verification"
echo "========================================="
echo ""

echo "Step 1: Dropping existing trust_relationship_transactions table..."
./vendor/bin/sail artisan tinker --execute="DB::statement('DROP TABLE IF EXISTS trust_relationship_transactions'); echo 'Table dropped successfully';"
echo ""

echo "Step 2: Running migrations..."
./vendor/bin/sail artisan migrate --force
echo ""

echo "Step 3: Verifying schema changes..."
echo ""

echo "Checking trust_relationships table..."
./vendor/bin/sail artisan db:table trust_relationships --connection=mariadb | grep -E "(balance|requester_charge_setting|requested_charge_setting|notes|emergency_override)" || echo "  ⚠️  Missing columns in trust_relationships"
echo ""

echo "Checking locations table..."
./vendor/bin/sail artisan db:table locations --connection=mariadb | grep "allow_negative_trust_balance" || echo "  ⚠️  Missing allow_negative_trust_balance column"
echo ""

echo "Checking transfers table..."
./vendor/bin/sail artisan db:table transfers --connection=mariadb | grep -E "(trust_relationship_transaction_id|charge_applied|charge_amount)" || echo "  ⚠️  Missing columns in transfers"
echo ""

echo "Checking trust_relationship_transactions table..."
./vendor/bin/sail artisan db:table trust_relationship_transactions --connection=mariadb || echo "  ⚠️  trust_relationship_transactions table does not exist"
echo ""

echo "========================================="
echo "Verification Complete"
echo "========================================="
echo ""
echo "If all tables show the expected columns above,"
echo "the migrations were successful!"
echo ""

