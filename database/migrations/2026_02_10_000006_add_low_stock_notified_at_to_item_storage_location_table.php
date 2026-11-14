<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     *
     * Tracks the "once per low-stock episode" gate for each item/storage-location
     * threshold separately from the item-wide items.last_low_stock_notification_sent_at.
     */
    public function up(): void
    {
        Schema::table('item_storage_location', function (Blueprint $table) {
            $table->timestamp('low_stock_notified_at')->nullable()->after('restock_threshold');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('item_storage_location', function (Blueprint $table) {
            $table->dropColumn('low_stock_notified_at');
        });
    }
};
