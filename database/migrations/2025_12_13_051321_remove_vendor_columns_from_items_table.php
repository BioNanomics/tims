<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        // First, migrate existing data from items table to item_vendor pivot table
        // Use database-agnostic timestamp function
        $now = now()->format('Y-m-d H:i:s');
        DB::statement("
            INSERT INTO item_vendor (item_id, vendor_id, item_number, product_link, created_at, updated_at)
            SELECT id, vendor_id, item_number, product_link, '{$now}', '{$now}'
            FROM items
            WHERE vendor_id IS NOT NULL
            AND NOT EXISTS (
                SELECT 1 FROM item_vendor WHERE item_vendor.item_id = items.id AND item_vendor.vendor_id = items.vendor_id
            )
        ");

        // Now remove the old columns
        Schema::table('items', function (Blueprint $table) {
            $table->dropForeign(['vendor_id']);
            $table->dropIndex(['location_id', 'vendor_id']);
            $table->dropIndex(['item_number']);
            $table->dropColumn(['vendor_id', 'item_number', 'product_link']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('items', function (Blueprint $table) {
            $table->foreignId('vendor_id')->nullable()->after('consumable')->constrained('vendors')->onDelete('set null');
            $table->string('item_number')->nullable()->after('name');
            $table->text('product_link')->nullable()->after('vendor_id');
            $table->index(['location_id', 'vendor_id']);
            $table->index('item_number');
        });

        // Restore data from pivot table (take first vendor for each item)
        DB::statement("
            UPDATE items
            SET vendor_id = (
                SELECT vendor_id FROM item_vendor WHERE item_vendor.item_id = items.id LIMIT 1
            ),
            item_number = (
                SELECT item_number FROM item_vendor WHERE item_vendor.item_id = items.id LIMIT 1
            ),
            product_link = (
                SELECT product_link FROM item_vendor WHERE item_vendor.item_id = items.id LIMIT 1
            )
        ");
    }
};
