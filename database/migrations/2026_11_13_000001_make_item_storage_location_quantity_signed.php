<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * item_storage_location.quantity must be signed: per-location stock can go below zero
     * (like items.quantity_on_hand), which MariaDB strict mode rejects for UNSIGNED.
     *
     * 2026_02_10_000001 now creates it signed; this fixes databases that ran the earlier,
     * unsigned version of that migration. On a fresh database it changes nothing.
     */
    public function up(): void
    {
        Schema::table('item_storage_location', function (Blueprint $table) {
            $table->integer('quantity')->default(0)->change();
        });
    }

    /**
     * Not reversed: going back to UNSIGNED would fail on any negative quantity.
     */
    public function down(): void
    {
        //
    }
};
