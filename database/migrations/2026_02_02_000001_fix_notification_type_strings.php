<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Run the migrations.
     *
     * Fix notification_type strings to match what the code expects.
     * 
     * Issue: Some preferences were created with 'low_stock' but the code
     * checks for 'low_stock_immediate', causing preferences to be ignored.
     */
    public function up(): void
    {
        // Update 'low_stock' to 'low_stock_immediate'
        DB::table('notification_preferences')
            ->where('notification_type', 'low_stock')
            ->update(['notification_type' => 'low_stock_immediate']);

        echo "Updated notification_type from 'low_stock' to 'low_stock_immediate'\n";

        // Check for any other potential mismatches
        $types = DB::table('notification_preferences')
            ->select('notification_type')
            ->distinct()
            ->pluck('notification_type');

        echo "Current notification types in database:\n";
        foreach ($types as $type) {
            echo "  - {$type}\n";
        }

        // Expected types based on the code
        $expectedTypes = [
            'low_stock_immediate',
            'low_stock_summary',
            'transfer_request',
            'transfer_approved',
            'transfer_rejected',
            'checkout_overdue',
            'access_request',
            'trust_request',
            'trust_balance_adjustment',
            'global_vendor_request',
            'global_vendor_approved',
            'global_vendor_rejected',
            'member_invitation',
            'location_join_request',
            'shopping_list_summary',
            'shopping_list_urgent',
            'shopping_list_item_ordered',
        ];

        echo "\nExpected notification types:\n";
        foreach ($expectedTypes as $type) {
            echo "  - {$type}\n";
        }

        // Find any types that don't match expected
        $unexpected = $types->diff($expectedTypes);
        if ($unexpected->isNotEmpty()) {
            echo "\n⚠️  WARNING: Found unexpected notification types:\n";
            foreach ($unexpected as $type) {
                echo "  - {$type}\n";
            }
            echo "\nThese may need to be updated manually.\n";
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        // Revert 'low_stock_immediate' back to 'low_stock'
        DB::table('notification_preferences')
            ->where('notification_type', 'low_stock_immediate')
            ->update(['notification_type' => 'low_stock']);
    }
};

