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
        Schema::create('item_import_sessions', function (Blueprint $table) {
            $table->id();

            // Foreign keys
            $table->foreignId('location_id')->constrained('locations')->onDelete('cascade');
            $table->foreignId('user_id')->constrained('users')->onDelete('cascade');

            // File information
            $table->string('file_path');
            $table->string('file_name');
            $table->unsignedInteger('file_size');

            // Import workflow status
            $table->enum('status', [
                'uploaded',
                'parsed',
                'mapped',
                'validated',
                'completed',
                'failed',
            ])->default('uploaded');

            // Step data (JSON)
            $table->json('column_mappings')->nullable();
            $table->json('validation_results')->nullable();
            $table->json('merge_decisions')->nullable();
            $table->json('parsed_data')->nullable(); // Cached parsed rows for performance

            // Row counts
            $table->unsignedInteger('total_rows')->default(0);
            $table->unsignedInteger('valid_rows')->default(0);
            $table->unsignedInteger('invalid_rows')->default(0);

            // Import results
            $table->unsignedInteger('created_count')->default(0);
            $table->unsignedInteger('updated_count')->default(0);
            $table->unsignedInteger('failed_count')->default(0);
            $table->json('error_log')->nullable();

            // Timestamps
            $table->timestamp('completed_at')->nullable();
            $table->timestamps();

            // Indexes
            $table->index(['location_id', 'user_id']);
            $table->index('status');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('item_import_sessions');
    }
};
