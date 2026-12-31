<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * A shopping list line can come from a trusted location instead of a vendor (#222).
     */
    public function up(): void
    {
        Schema::table('shopping_list_items', function (Blueprint $table) {
            $table->foreignId('trusted_location_id')->nullable()->after('vendor_id')
                ->constrained('locations')->nullOnDelete();
            // The item at the trusted location, not one of this team's own items (item_id).
            $table->foreignId('trusted_item_id')->nullable()->after('trusted_location_id')
                ->constrained('items')->nullOnDelete();

            // One line per trusted item on each team's list.
            $table->unique(['location_id', 'trusted_item_id']);
        });
    }

    public function down(): void
    {
        Schema::table('shopping_list_items', function (Blueprint $table) {
            $table->dropForeign(['trusted_item_id']);
            $table->dropForeign(['trusted_location_id']);
            $table->dropUnique(['location_id', 'trusted_item_id']);
            $table->dropColumn(['trusted_item_id', 'trusted_location_id']);
        });
    }
};
