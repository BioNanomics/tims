<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     *
     * Where the sending team takes this line's stock from, for source items tracked per
     * storage location. Null means the fullest non-robot locations (Item::adjustQuantity()).
     */
    public function up(): void
    {
        Schema::table('transfer_items', function (Blueprint $table) {
            $table->foreignId('source_storage_location_id')
                ->nullable()
                ->after('source_item_id')
                ->constrained('storage_locations')
                ->nullOnDelete();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('transfer_items', function (Blueprint $table) {
            $table->dropConstrainedForeignId('source_storage_location_id');
        });
    }
};
