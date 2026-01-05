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
            // Each location can independently grant inventory browsing to their partner
            $table->boolean('requester_allow_inventory_browsing')
                ->default(false)
                ->after('requested_auto_approve_incoming')
                ->comment('Whether requester allows requested to browse their inventory');

            $table->boolean('requested_allow_inventory_browsing')
                ->default(false)
                ->after('requester_allow_inventory_browsing')
                ->comment('Whether requested allows requester to browse their inventory');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('trust_relationships', function (Blueprint $table) {
            $table->dropColumn([
                'requester_allow_inventory_browsing',
                'requested_allow_inventory_browsing',
            ]);
        });
    }
};
