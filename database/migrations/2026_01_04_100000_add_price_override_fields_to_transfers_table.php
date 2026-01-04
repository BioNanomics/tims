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
        Schema::table('transfers', function (Blueprint $table) {
            // Price override fields
            $table->decimal('calculated_charge_amount', 10, 2)->nullable()->after('charge_amount');
            $table->decimal('override_charge_amount', 10, 2)->nullable()->after('calculated_charge_amount');
            $table->boolean('price_overridden')->default(false)->after('override_charge_amount');
            $table->foreignId('price_overridden_by_user_id')
                ->nullable()
                ->after('price_overridden')
                ->constrained('users')
                ->onDelete('set null');
            $table->timestamp('price_overridden_at')->nullable()->after('price_overridden_by_user_id');

            // Receiver approval for price override (for receiver-initiated transfers)
            $table->boolean('price_override_approved')->nullable()->after('price_overridden_at');
            $table->foreignId('price_override_approved_by_user_id')
                ->nullable()
                ->after('price_override_approved')
                ->constrained('users')
                ->onDelete('set null');
            $table->timestamp('price_override_approved_at')->nullable()->after('price_override_approved_by_user_id');

            // Track if receiver needs to approve price override
            $table->boolean('awaiting_price_override_approval')->default(false)->after('price_override_approved_at');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('transfers', function (Blueprint $table) {
            // Drop foreign keys first
            $table->dropConstrainedForeignId('price_overridden_by_user_id');
            $table->dropConstrainedForeignId('price_override_approved_by_user_id');

            // Drop columns
            $table->dropColumn([
                'calculated_charge_amount',
                'override_charge_amount',
                'price_overridden',
                'price_overridden_at',
                'price_override_approved',
                'price_override_approved_at',
                'awaiting_price_override_approval',
            ]);
        });
    }
};

