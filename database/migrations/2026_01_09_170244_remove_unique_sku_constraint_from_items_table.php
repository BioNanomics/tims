<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     *
     * Remove the unique constraint on (location_id, sku, deleted_at) to allow
     * duplicate SKUs within the same location. This enables multiple items
     * in a location to share the same SKU.
     */
    public function up(): void
    {
        Schema::table('items', function (Blueprint $table) {
            // Drop the unique constraint that prevents duplicate SKUs within a location
            $table->dropUnique('items_location_sku_deleted_unique');

            // Add back a regular index on sku for search performance
            $table->index('sku');
        });
    }

    /**
     * Reverse the migrations.
     *
     * Restore the unique constraint. Note: This will fail if there are
     * duplicate SKUs in the database at the time of rollback.
     */
    public function down(): void
    {
        Schema::table('items', function (Blueprint $table) {
            // Remove the regular index
            $table->dropIndex(['sku']);

            // Restore the unique constraint
            $table->unique(['location_id', 'sku', 'deleted_at'], 'items_location_sku_deleted_unique');
        });
    }
};
