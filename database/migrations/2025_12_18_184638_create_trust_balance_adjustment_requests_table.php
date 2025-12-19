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
        Schema::create('trust_balance_adjustment_requests', function (Blueprint $table) {
            $table->id();

            // Link to trust relationship
            $table->foreignId('trust_relationship_id')
                ->constrained('trust_relationships')
                ->onDelete('cascade');

            // Adjustment details
            $table->decimal('amount', 10, 2);
            $table->enum('type', ['credit', 'debit']);
            $table->text('description');

            // Who requested this adjustment
            $table->foreignId('requested_by_user_id')
                ->constrained('users')
                ->onDelete('cascade');
            $table->foreignId('requested_by_location_id')
                ->constrained('locations')
                ->onDelete('cascade')
                ->name('tbar_requested_by_location_fk'); // Shortened constraint name

            // Approval status
            $table->enum('status', ['pending', 'approved', 'rejected'])->default('pending');
            $table->foreignId('responded_by_user_id')
                ->nullable()
                ->constrained('users')
                ->onDelete('set null')
                ->name('tbar_responded_by_user_fk'); // Shortened constraint name
            $table->timestamp('responded_at')->nullable();

            $table->timestamps();

            // Indexes for common queries
            $table->index(['trust_relationship_id', 'status'], 'tbar_trust_rel_status_idx');
            $table->index(['requested_by_location_id', 'status'], 'tbar_req_location_status_idx');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('trust_balance_adjustment_requests');
    }
};
