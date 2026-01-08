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
            // Nullable - only set for cross-location checkouts
            $table->foreignId('borrowing_location_id')
                ->nullable()
                ->after('user_id')
                ->constrained('locations')
                ->nullOnDelete();

            // Add index for querying cross-location checkouts
            $table->index(['borrowing_location_id', 'returned_at']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('item_checkouts', function (Blueprint $table) {
            $table->dropForeign(['borrowing_location_id']);
            $table->dropIndex(['item_checkouts_borrowing_location_id_returned_at_index']);
            $table->dropColumn('borrowing_location_id');
        });
    }
};
