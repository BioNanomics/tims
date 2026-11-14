<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     *
     * Where the receiving team wants this line's stock to go: one of the merge target's
     * storage locations (for items tracked per location), or the storage location to tag
     * on a newly created item.
     */
    public function up(): void
    {
        Schema::table('transfer_items', function (Blueprint $table) {
            $table->foreignId('destination_storage_location_id')
                ->nullable()
                ->after('merge_with_item_id')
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
            $table->dropConstrainedForeignId('destination_storage_location_id');
        });
    }
};
