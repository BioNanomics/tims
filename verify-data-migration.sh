#!/bin/bash

echo "========================================="
echo "Data Migration Verification"
echo "========================================="
echo ""

./vendor/bin/sail artisan tinker --execute="
\$relationships = \App\Models\TrustRelationship::where('status', 'approved')->get();

echo \"Migrated Trust Relationships:\n\";
echo \"============================\n\n\";

foreach (\$relationships as \$rel) {
    echo \"Relationship #{$rel->id}: {\$rel->requesterLocation->name} ↔ {\$rel->requestedLocation->name}\n\";
    echo \"  Balance: \${\$rel->balance}\n\";
    echo \"  Requester's view: \$\" . \$rel->getBalanceForLocation(\$rel->requester_location_id) . \"\n\";
    echo \"  Requested's view: \$\" . \$rel->getBalanceForLocation(\$rel->requested_location_id) . \"\n\";
    
    if (\$rel->notes) {
        echo \"  Notes: \" . substr(\$rel->notes, 0, 50) . (strlen(\$rel->notes) > 50 ? '...' : '') . \"\n\";
    }
    
    if (\$rel->emergency_override) {
        echo \"  Emergency Override: YES\n\";
    }
    
    echo \"\n\";
}

echo \"============================\n\";
echo \"✅ Verification Complete\n\";
"

