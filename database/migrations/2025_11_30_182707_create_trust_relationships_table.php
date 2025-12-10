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
        Schema::create('trust_relationships', function (Blueprint $table) {
            $table->id();
            $table->foreignId('requester_location_id')->constrained('locations')->onDelete('cascade');
            $table->foreignId('requested_location_id')->constrained('locations')->onDelete('cascade');
            $table->enum('status', ['pending', 'approved', 'rejected', 'revoked'])->default('pending');
            $table->timestamp('requested_at')->useCurrent();
            $table->timestamp('responded_at')->nullable();
            $table->timestamp('revoked_at')->nullable();
            $table->foreignId('revoked_by_location_id')->nullable()->constrained('locations')->onDelete('set null');
            $table->timestamps();

            // Prevent duplicate trust relationships
            $table->unique(['requester_location_id', 'requested_location_id'], 'trust_rel_unique');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('trust_relationships');
    }
};
