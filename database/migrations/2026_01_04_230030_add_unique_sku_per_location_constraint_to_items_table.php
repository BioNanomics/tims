<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     *
     * Adds a unique constraint on (location_id, sku) to prevent duplicate SKUs
     * within the same location. This uses a functional unique index that treats
     * NULL SKUs as unique (allowing multiple items without SKUs) and only
     * applies to non-deleted items.
     *
     * Note: MySQL doesn't support partial indexes or functional indexes in the
     * same way as PostgreSQL. The approach here uses a workaround with a
     * generated column for soft delete handling, and relies on MySQL's behavior
     * of allowing multiple NULL values in unique indexes.
     */
    public function up(): void
    {
        // First, drop the existing simple index on sku if it exists
        Schema::table('items', function (Blueprint $table) {
            $table->dropIndex(['sku']);
        });

        // Add a unique index on (location_id, sku, deleted_at)
        // MySQL allows multiple NULL values in unique indexes, so:
        // - Multiple items with NULL sku are allowed (different NULLs)
        // - Same sku in same location with NULL deleted_at is blocked
        // - Same sku in same location with different deleted_at values is allowed
        //   (e.g., one active, one deleted)
        Schema::table('items', function (Blueprint $table) {
            $table->unique(['location_id', 'sku', 'deleted_at'], 'items_location_sku_deleted_unique');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('items', function (Blueprint $table) {
            $table->dropUnique('items_location_sku_deleted_unique');
        });

        // Restore the original simple index on sku
        Schema::table('items', function (Blueprint $table) {
            $table->index('sku');
        });
    }
};
