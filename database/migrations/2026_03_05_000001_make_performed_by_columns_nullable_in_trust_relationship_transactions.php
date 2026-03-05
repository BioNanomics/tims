<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Make performed_by_user_id and performed_by_location_id nullable with SET NULL on delete.
     *
     * Previously these had ON DELETE CASCADE, meaning that when a user or location was
     * hard-deleted (forceDelete), all trust relationship transactions they performed would
     * also be cascade-deleted. This caused complete transaction history loss, even when
     * the trust relationship itself remained active.
     *
     * Changing to nullable with ON DELETE SET NULL preserves the audit trail even after
     * the associated user or location is removed.
     */
    public function up(): void
    {
        Schema::table('trust_relationship_transactions', function (Blueprint $table) {
            // Drop existing foreign key constraints
            $table->dropForeign(['performed_by_user_id']);
            $table->dropForeign(['performed_by_location_id']);

            // Make columns nullable to preserve transactions when users/locations are deleted
            $table->foreignId('performed_by_user_id')->nullable()->change();
            $table->foreignId('performed_by_location_id')->nullable()->change();

            // Re-add foreign keys with SET NULL on delete to preserve transaction history
            $table->foreign('performed_by_user_id')
                ->references('id')
                ->on('users')
                ->onDelete('set null');
            $table->foreign('performed_by_location_id')
                ->references('id')
                ->on('locations')
                ->onDelete('set null');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('trust_relationship_transactions', function (Blueprint $table) {
            // Drop SET NULL foreign key constraints
            $table->dropForeign(['performed_by_user_id']);
            $table->dropForeign(['performed_by_location_id']);

            // Restore NOT NULL constraint
            $table->foreignId('performed_by_user_id')->nullable(false)->change();
            $table->foreignId('performed_by_location_id')->nullable(false)->change();

            // Re-add foreign keys with CASCADE on delete
            $table->foreign('performed_by_user_id')
                ->references('id')
                ->on('users')
                ->onDelete('cascade');
            $table->foreign('performed_by_location_id')
                ->references('id')
                ->on('locations')
                ->onDelete('cascade');
        });
    }
};
