#!/bin/bash

echo "Fixing trust_relationships migration..."
echo ""

echo "Step 1: Removing migration record from database..."
./vendor/bin/sail artisan tinker --execute="
DB::table('migrations')
  ->where('migration', '2025_12_18_032940_add_balance_and_charge_settings_to_trust_relationships_table')
  ->delete();
echo 'Migration record removed';
"

echo ""
echo "Step 2: Re-running the migration..."
./vendor/bin/sail artisan migrate --path=database/migrations/2025_12_18_032940_add_balance_and_charge_settings_to_trust_relationships_table.php --force

echo ""
echo "Step 3: Verifying columns were created..."
./vendor/bin/sail artisan tinker --execute="
\$columns = DB::select('SHOW COLUMNS FROM trust_relationships');
\$columnNames = array_column(\$columns, 'Field');
\$required = ['balance', 'requester_charge_setting', 'requested_charge_setting', 'notes', 'emergency_override'];
foreach (\$required as \$col) {
    if (in_array(\$col, \$columnNames)) {
        echo \"✓ \$col exists\n\";
    } else {
        echo \"✗ \$col MISSING\n\";
    }
}
"

echo ""
echo "Done!"

