<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     *
     * This migration moves transfer_type and expected_return_at from the transfers
     * table to transfer_items table, allowing each item in a transfer to have its
     * own transfer type (permanent/loan) and expected return date.
     */
    public function up(): void
    {
        Schema::table('transfer_items', function (Blueprint $table) {
            // Per-item transfer type: permanent or loan
            $table->string('transfer_type')->default('permanent')->after('quantity_approved');

            // Per-item expected return date (for loans)
            $table->timestamp('expected_return_at')->nullable()->after('transfer_type');

            // Per-item actual return date (for loans that have been returned)
            $table->timestamp('actual_return_at')->nullable()->after('expected_return_at');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('transfer_items', function (Blueprint $table) {
            $table->dropColumn([
                'transfer_type',
                'expected_return_at',
                'actual_return_at',
            ]);
        });
    }
};
