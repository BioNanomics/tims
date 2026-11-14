<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     *
     * The source item's unit price when the transfer's charge amount was calculated (trusted
     * transfer creation), or when the charge was applied for transfers without one, so the
     * charge can be split across lines later even if item prices change. Null for loan lines,
     * uncharged ad-hoc transfers, and transfers created before this column existed.
     */
    public function up(): void
    {
        Schema::table('transfer_items', function (Blueprint $table) {
            $table->decimal('charged_unit_price', 10, 2)->nullable()->after('quantity_approved');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('transfer_items', function (Blueprint $table) {
            $table->dropColumn('charged_unit_price');
        });
    }
};
