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
        Schema::create('trust_relationship_invitation_tokens', function (Blueprint $table) {
            $table->id();
            $table->foreignId('location_id')->constrained()->cascadeOnDelete();
            $table->string('token', 64)->unique(); // URL-safe token
            $table->foreignId('created_by_user_id')->constrained('users')->cascadeOnDelete();
            $table->timestamp('expires_at');
            $table->unsignedInteger('max_uses')->default(1); // Default single-use
            $table->unsignedInteger('uses_count')->default(0);
            $table->boolean('is_active')->default(true); // Can be revoked without deleting
            $table->timestamps();

            $table->index(['token', 'expires_at', 'is_active'], 'trust_inv_tokens_lookup_idx');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('trust_relationship_invitation_tokens');
    }
};
