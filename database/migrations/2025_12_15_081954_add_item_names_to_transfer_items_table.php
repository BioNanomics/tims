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
        Schema::table('transfer_items', function (Blueprint $table) {
            // Add columns to store item names at the time of transfer completion
            // This preserves historical accuracy even if items are renamed or deleted later
            $table->string('source_item_name')->nullable()->after('source_item_id');
            $table->string('destination_item_name')->nullable()->after('destination_item_id');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('transfer_items', function (Blueprint $table) {
            $table->dropColumn(['source_item_name', 'destination_item_name']);
        });
    }
};
