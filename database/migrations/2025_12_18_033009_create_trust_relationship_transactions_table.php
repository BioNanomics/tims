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
        Schema::create('trust_relationship_transactions', function (Blueprint $table) {
            $table->id();

            // Link to trust relationship
            $table->foreignId('trust_relationship_id')
                ->constrained('trust_relationships')
                ->onDelete('cascade');

            // Transaction details
            $table->decimal('amount', 10, 2);
            $table->enum('type', ['credit', 'debit', 'transfer_charge', 'audit']);
            $table->decimal('balance_after', 10, 2)->comment('Snapshot of balance after this transaction');

            // Required description for audit trail
            $table->text('description');

            // Optional link to transfer if this was a transfer charge
            $table->foreignId('transfer_id')
                ->nullable()
                ->constrained('transfers')
                ->onDelete('set null');

            // Who performed this transaction
            $table->foreignId('performed_by_user_id')
                ->constrained('users')
                ->onDelete('cascade');

            // Which location initiated this transaction
            $table->foreignId('performed_by_location_id')
                ->constrained('locations')
                ->onDelete('cascade');

            // Timestamp
            $table->timestamp('created_at')->useCurrent();

            // Indexes for common queries (with custom names to avoid length issues)
            $table->index(['trust_relationship_id', 'created_at'], 'tr_trans_rel_created_idx');
            $table->index(['trust_relationship_id', 'type'], 'tr_trans_rel_type_idx');
            $table->index('transfer_id', 'tr_trans_transfer_idx');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('trust_relationship_transactions');
    }
};
