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
        Schema::table('item_checkouts', function (Blueprint $table) {
            // Tracking-only checkouts are displayed for visibility but don't
            // reduce available_quantity. Used for destination items in loan
            // transfers where the borrowed items should remain fully available.
            $table->boolean('is_tracking_only')->default(false)->after('notes');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('item_checkouts', function (Blueprint $table) {
            $table->dropColumn('is_tracking_only');
        });
    }
};
