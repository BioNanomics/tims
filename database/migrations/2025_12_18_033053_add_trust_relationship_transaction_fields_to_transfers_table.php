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
            // Link to new trust_relationship_transactions table
            $table->foreignId('trust_relationship_transaction_id')
                ->nullable()
                ->after('trust_account_transaction_id')
                ->constrained('trust_relationship_transactions')
                ->onDelete('set null');

            // Track if charge was applied and amount
            $table->boolean('charge_applied')->default(false)->after('trust_relationship_transaction_id');
            $table->decimal('charge_amount', 10, 2)->nullable()->after('charge_applied');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('transfers', function (Blueprint $table) {
            $table->dropConstrainedForeignId('trust_relationship_transaction_id');
            $table->dropColumn(['charge_applied', 'charge_amount']);
        });
    }
};
