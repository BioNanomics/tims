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
        Schema::create('transfers', function (Blueprint $table) {
            $table->id();

            // Location relationships
            $table->foreignId('source_location_id')->constrained('locations')->onDelete('cascade');
            $table->foreignId('destination_location_id')->constrained('locations')->onDelete('cascade');

            // Transfer type and status
            $table->enum('transfer_type', ['permanent', 'loan'])->default('permanent');
            $table->enum('status', ['pending', 'approved', 'rejected', 'completed', 'cancelled'])->default('pending');

            // Quantities
            $table->integer('quantity_requested');
            $table->integer('quantity_approved')->nullable();

            // User tracking
            $table->foreignId('requested_by_user_id')->constrained('users')->onDelete('cascade');
            $table->foreignId('approved_by_user_id')->nullable()->constrained('users')->onDelete('set null');

            // Loan-specific fields
            $table->timestamp('expected_return_at')->nullable();
            $table->timestamp('actual_return_at')->nullable();

            // Note: trust_account_transaction_id was deprecated and removed in migration
            // 2025_12_18_051241_drop_deprecated_trust_accounts_tables.php
            // The column is no longer created to avoid SQLite compatibility issues

            // Additional info
            $table->text('notes')->nullable();

            $table->timestamps();

            // Indexes for common queries
            $table->index(['source_location_id', 'status']);
            $table->index(['destination_location_id', 'status']);
            $table->index('status');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('transfers');
    }
};
