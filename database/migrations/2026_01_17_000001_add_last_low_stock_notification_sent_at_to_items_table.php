<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     *
     * Adds a timestamp to track when the last low stock notification was sent
     * for each item. This prevents duplicate immediate notifications for the
     * same low-stock episode.
     */
    public function up(): void
    {
        Schema::table('items', function (Blueprint $table) {
            // Track when the last low stock notification was sent
            // This is reset to NULL when the item is restocked above threshold
            $table->timestamp('last_low_stock_notification_sent_at')
                ->nullable()
                ->after('restock_threshold');
            
            // Add index for efficient queries
            $table->index('last_low_stock_notification_sent_at');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('items', function (Blueprint $table) {
            $table->dropIndex(['last_low_stock_notification_sent_at']);
            $table->dropColumn('last_low_stock_notification_sent_at');
        });
    }
};

