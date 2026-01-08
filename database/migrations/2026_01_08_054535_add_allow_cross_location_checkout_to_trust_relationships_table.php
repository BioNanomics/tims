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
        Schema::table('trust_relationships', function (Blueprint $table) {
            // Add per-direction settings for cross-location checkout (like allow_inventory_browsing)
            $table->boolean('requester_allow_cross_location_checkout')
                ->default(false)
                ->after('requester_allow_inventory_browsing');
            $table->boolean('requested_allow_cross_location_checkout')
                ->default(false)
                ->after('requested_allow_inventory_browsing');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('trust_relationships', function (Blueprint $table) {
            $table->dropColumn([
                'requester_allow_cross_location_checkout',
                'requested_allow_cross_location_checkout',
            ]);
        });
    }
};
