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
            // Add balance column (positive = requester has credit, negative = requester owes)
            $table->decimal('balance', 10, 2)->default(0)->after('revoked_by_location_id');

            // Add charge settings for each location
            $table->enum('requester_charge_setting', ['always', 'ask', 'never'])
                ->default('ask')
                ->after('balance')
                ->comment('How requester charges requested when sending items');

            $table->enum('requested_charge_setting', ['always', 'ask', 'never'])
                ->default('ask')
                ->after('requester_charge_setting')
                ->comment('How requested charges requester when sending items');

            // Move fields from trust_accounts table
            $table->text('notes')->nullable()->after('requested_charge_setting');
            $table->boolean('emergency_override')->default(false)->after('notes');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('trust_relationships', function (Blueprint $table) {
            $table->dropColumn([
                'balance',
                'requester_charge_setting',
                'requested_charge_setting',
                'notes',
                'emergency_override',
            ]);
        });
    }
};
