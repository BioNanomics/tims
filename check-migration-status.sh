#!/bin/bash

echo "Checking migration status..."
echo ""

./vendor/bin/sail artisan migrate:status | grep "2025_12_18"

echo ""
echo "Checking if columns actually exist in database..."
echo ""

./vendor/bin/sail mariadb -e "DESCRIBE trust_relationships;" tims | grep -E "(balance|charge_setting|notes|emergency)"

