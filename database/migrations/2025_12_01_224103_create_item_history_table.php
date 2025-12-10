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
        Schema::create('item_history', function (Blueprint $table) {
            $table->id();

            // Item and location relationships
            $table->foreignId('item_id')->constrained('items')->onDelete('cascade');
            $table->foreignId('location_id')->constrained('locations')->onDelete('cascade');

            // Event tracking
            $table->string('event_type'); // created, updated, transferred, merged, adjusted, checked_out, checked_in
            $table->foreignId('user_id')->nullable()->constrained('users')->onDelete('set null');

            // Quantity change tracking
            $table->integer('quantity_change')->nullable();

            // Additional context
            $table->text('notes')->nullable();
            $table->json('metadata')->nullable(); // For storing additional event-specific data

            $table->timestamp('created_at');

            // Indexes for common queries
            $table->index('item_id');
            $table->index('location_id');
            $table->index('event_type');
            $table->index('created_at');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('item_history');
    }
};
