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
        Schema::table('location_member_audit_logs', function (Blueprint $table) {
            $table->enum('action', [
                'role_changed',
                'suspended',
                'unsuspended',
                'invited',
                'invitation_accepted',
                'invitation_declined',
                'join_request_created',
                'join_request_approved',
                'join_request_denied',
                'member_added',
                'member_removed',
                'join_link_created',
                'join_link_revoked',
                'ownership_transferred',
            ])->change();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('location_member_audit_logs', function (Blueprint $table) {
            $table->enum('action', [
                'role_changed',
                'suspended',
                'unsuspended',
                'invited',
                'invitation_accepted',
                'invitation_declined',
                'join_request_created',
                'join_request_approved',
                'join_request_denied',
                'member_added',
                'member_removed',
                'join_link_created',
                'join_link_revoked',
            ])->change();
        });
    }
};
