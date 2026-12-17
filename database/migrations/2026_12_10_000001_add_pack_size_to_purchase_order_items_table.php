<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Each purchase order line keeps the vendor's pack size from when the order was made, so
     * editing the item's pack size later doesn't change open orders or un-receiving.
     * quantity_ordered and quantity_received stay in single units; packs_ordered is how many
     * packs that is (quantity_ordered = packs_ordered × pack_size).
     */
    public function up(): void
    {
        Schema::table('purchase_order_items', function (Blueprint $table) {
            $table->unsignedInteger('pack_size')->default(1)->after('quantity_received');
            $table->unsignedInteger('packs_ordered')->nullable()->after('pack_size');
        });

        // Every existing line was ordered as single units.
        DB::table('purchase_order_items')->update(['packs_ordered' => DB::raw('quantity_ordered')]);
    }

    public function down(): void
    {
        Schema::table('purchase_order_items', function (Blueprint $table) {
            $table->dropColumn(['pack_size', 'packs_ordered']);
        });
    }
};
