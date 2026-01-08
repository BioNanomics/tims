<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('item_checkouts', function (Blueprint $table) {
            // Link to transfer_items for loan transfers that create checkout records
            $table->foreignId('transfer_item_id')
                ->nullable()
                ->after('borrowing_location_id')
                ->constrained('transfer_items')
                ->nullOnDelete();

            // Add index for efficient lookups
            $table->index(['transfer_item_id']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('item_checkouts', function (Blueprint $table) {
            $table->dropForeign(['transfer_item_id']);
            $table->dropColumn('transfer_item_id');
        });
    }
};
