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
        // Rename the table
        Schema::rename('location_member_invitations', 'location_pending_joins');

        // Add new columns for join link requests
        Schema::table('location_pending_joins', function (Blueprint $table) {
            // Add join_token_id to track join link requests (nullable for email invitations)
            $table->foreignId('join_token_id')->nullable()->after('location_id')->constrained('location_join_tokens')->nullOnDelete();

            // Make email nullable since join link requests won't have an email initially
            $table->string('email')->nullable()->change();

            // Make invited_by_user_id nullable since join link requests are self-initiated
            $table->foreignId('invited_by_user_id')->nullable()->change();

            // Make token nullable since join link requests use the join_token instead
            $table->string('token', 64)->nullable()->change();

            // Add type column to distinguish between email invitations and join link requests
            $table->enum('type', ['email_invitation', 'join_link_request'])->default('email_invitation')->after('location_id');

            // Update status enum to include 'approved' and 'rejected' for join link requests
            $table->enum('status', ['pending', 'accepted', 'declined', 'expired', 'approved', 'rejected'])->default('pending')->change();

            // Add responded_by to track who approved/rejected the request
            $table->foreignId('responded_by_user_id')->nullable()->after('responded_at')->constrained('users')->nullOnDelete();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        // Remove new columns
        Schema::table('location_pending_joins', function (Blueprint $table) {
            $table->dropForeign(['join_token_id']);
            $table->dropColumn('join_token_id');
            $table->dropColumn('type');
            $table->dropForeign(['responded_by_user_id']);
            $table->dropColumn('responded_by_user_id');

            // Restore original column constraints
            $table->string('email')->nullable(false)->change();
            $table->foreignId('invited_by_user_id')->nullable(false)->change();
            $table->string('token', 64)->nullable(false)->change();
            $table->enum('status', ['pending', 'accepted', 'declined', 'expired'])->default('pending')->change();
        });

        // Rename the table back
        Schema::rename('location_pending_joins', 'location_member_invitations');
    }
};
