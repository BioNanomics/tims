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
        Schema::create('location_member_audit_logs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('location_id')->constrained()->cascadeOnDelete();
            $table->foreignId('target_user_id')->nullable()->constrained('users')->nullOnDelete(); // The user being affected
            $table->foreignId('actor_user_id')->constrained('users')->cascadeOnDelete(); // The user performing the action
            $table->enum('action', [
                'role_changed',
                'suspended',
                'unsuspended',
                'invited',
                'invitation_accepted',
                'invitation_declined',
                'join_request_approved',
                'join_request_denied',
                'member_added',
                'member_removed',
                'join_link_created',
                'join_link_revoked',
            ]);
            $table->json('old_value')->nullable(); // e.g., old role
            $table->json('new_value')->nullable(); // e.g., new role
            $table->json('metadata')->nullable(); // Additional context
            $table->timestamp('created_at');

            $table->index(['location_id', 'created_at']);
            $table->index(['target_user_id', 'created_at']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('location_member_audit_logs');
    }
};
