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
            // Add auto-approve settings for incoming transfers
            // Each location can choose to auto-approve incoming transfers from the other party
            $table->boolean('requester_auto_approve_incoming')
                ->default(false)
                ->after('requested_charge_setting')
                ->comment('Whether requester auto-approves incoming transfers from requested');

            $table->boolean('requested_auto_approve_incoming')
                ->default(false)
                ->after('requester_auto_approve_incoming')
                ->comment('Whether requested auto-approves incoming transfers from requester');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('trust_relationships', function (Blueprint $table) {
            $table->dropColumn([
                'requester_auto_approve_incoming',
                'requested_auto_approve_incoming',
            ]);
        });
    }
};
