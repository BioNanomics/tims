<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     *
     * This migration removes the per-transfer transfer_type, expected_return_at,
     * and actual_return_at fields from the transfers table, as these have been
     * superseded by per-item fields in the transfer_items table.
     */
    public function up(): void
    {
        Schema::table('transfers', function (Blueprint $table) {
            $table->dropColumn([
                'transfer_type',
                'expected_return_at',
                'actual_return_at',
            ]);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('transfers', function (Blueprint $table) {
            // Restore the columns in reverse order
            $table->enum('transfer_type', ['permanent', 'loan'])->default('permanent')->after('destination_location_id');
            $table->timestamp('expected_return_at')->nullable()->after('approved_by_user_id');
            $table->timestamp('actual_return_at')->nullable()->after('expected_return_at');
        });
    }
};

