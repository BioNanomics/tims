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
            // Flag to indicate if this is a trusted transfer (auto-approved) or ad-hoc (requires dual approval)
            $table->boolean('is_trusted_transfer')->default(false)->after('notes');

            // Dual approval fields for ad-hoc transfers
            $table->timestamp('sender_approved_at')->nullable()->after('is_trusted_transfer');
            $table->foreignId('sender_approved_by_user_id')->nullable()->after('sender_approved_at')
                ->constrained('users')->onDelete('set null');
            $table->timestamp('receiver_approved_at')->nullable()->after('sender_approved_by_user_id');
            $table->foreignId('receiver_approved_by_user_id')->nullable()->after('receiver_approved_at')
                ->constrained('users')->onDelete('set null');

            // Pairing code for ad-hoc transfers (6-character alphanumeric)
            $table->string('pairing_code', 10)->nullable()->after('receiver_approved_by_user_id');
            $table->timestamp('pairing_code_expires_at')->nullable()->after('pairing_code');

            // Index for looking up transfers by pairing code
            $table->index('pairing_code');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('transfers', function (Blueprint $table) {
            $table->dropIndex(['pairing_code']);
            $table->dropForeign(['sender_approved_by_user_id']);
            $table->dropForeign(['receiver_approved_by_user_id']);
            $table->dropColumn([
                'is_trusted_transfer',
                'sender_approved_at',
                'sender_approved_by_user_id',
                'receiver_approved_at',
                'receiver_approved_by_user_id',
                'pairing_code',
                'pairing_code_expires_at',
            ]);
        });
    }
};
