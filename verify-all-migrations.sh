#!/bin/bash

echo "========================================="
echo "COMPLETE MIGRATION VERIFICATION"
echo "========================================="
echo ""

./vendor/bin/sail artisan tinker --execute="
echo \"=== trust_relationships table ===\";
\$columns = DB::select('SHOW COLUMNS FROM trust_relationships');
\$columnNames = array_column(\$columns, 'Field');
\$required = ['balance', 'requester_charge_setting', 'requested_charge_setting', 'notes', 'emergency_override'];
foreach (\$required as \$col) {
    echo (in_array(\$col, \$columnNames) ? '✓' : '✗') . \" \$col\n\";
}

echo \"\n=== locations table ===\";
\$columns = DB::select('SHOW COLUMNS FROM locations');
\$columnNames = array_column(\$columns, 'Field');
echo (in_array('allow_negative_trust_balance', \$columnNames) ? '✓' : '✗') . \" allow_negative_trust_balance\n\";

echo \"\n=== transfers table ===\";
\$columns = DB::select('SHOW COLUMNS FROM transfers');
\$columnNames = array_column(\$columns, 'Field');
\$required = ['trust_relationship_transaction_id', 'charge_applied', 'charge_amount'];
foreach (\$required as \$col) {
    echo (in_array(\$col, \$columnNames) ? '✓' : '✗') . \" \$col\n\";
}

echo \"\n=== trust_relationship_transactions table ===\";
\$tables = DB::select('SHOW TABLES LIKE \'trust_relationship_transactions\'');
if (count(\$tables) > 0) {
    echo \"✓ Table exists\n\";
    \$columns = DB::select('SHOW COLUMNS FROM trust_relationship_transactions');
    \$columnNames = array_column(\$columns, 'Field');
    \$required = ['id', 'trust_relationship_id', 'amount', 'type', 'balance_after', 'description', 'transfer_id', 'performed_by_user_id', 'performed_by_location_id', 'created_at'];
    foreach (\$required as \$col) {
        echo (in_array(\$col, \$columnNames) ? '  ✓' : '  ✗') . \" \$col\n\";
    }
} else {
    echo \"✗ Table does NOT exist\n\";
}

echo \"\n=========================================\";
echo \"VERIFICATION COMPLETE\";
echo \"=========================================\";
"

