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
        Schema::table('vendors', function (Blueprint $table) {
            // Approval status: null (not requested), pending, approved, rejected
            $table->string('global_approval_status')->nullable()->after('is_global');

            // When the global status was requested
            $table->timestamp('global_approval_requested_at')->nullable()->after('global_approval_status');

            // Who reviewed the request (system admin)
            $table->foreignId('global_approval_reviewed_by')
                ->nullable()
                ->after('global_approval_requested_at')
                ->constrained('users')
                ->nullOnDelete();

            // When the request was reviewed
            $table->timestamp('global_approval_reviewed_at')->nullable()->after('global_approval_reviewed_by');

            // Optional rejection reason / approval notes
            $table->text('global_approval_notes')->nullable()->after('global_approval_reviewed_at');

            // Index for efficient querying of pending requests
            $table->index('global_approval_status');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('vendors', function (Blueprint $table) {
            $table->dropForeign(['global_approval_reviewed_by']);
            $table->dropIndex(['global_approval_status']);

            $table->dropColumn([
                'global_approval_status',
                'global_approval_requested_at',
                'global_approval_reviewed_by',
                'global_approval_reviewed_at',
                'global_approval_notes',
            ]);
        });
    }
};
