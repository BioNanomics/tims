<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     *
     * Transfer-level receipt settings (the single-item join/approve flows) store the
     * receiving team's chosen storage location here; per-line settings use
     * transfer_items.destination_storage_location_id and take precedence.
     */
    public function up(): void
    {
        Schema::table('transfers', function (Blueprint $table) {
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
        Schema::table('transfers', function (Blueprint $table) {
            $table->dropConstrainedForeignId('destination_storage_location_id');
        });
    }
};
