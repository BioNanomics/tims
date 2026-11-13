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
        Schema::table('item_storage_location', function (Blueprint $table) {
            // Signed: per-location stock can go below zero (e.g. confirmed negative adjustments),
            // like items.quantity_on_hand. MariaDB strict mode rejects negatives in UNSIGNED.
            $table->integer('quantity')->default(0)->after('storage_location_id');
            $table->unsignedInteger('restock_threshold')->nullable()->after('quantity');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('item_storage_location', function (Blueprint $table) {
            $table->dropColumn(['quantity', 'restock_threshold']);
        });
    }
};
