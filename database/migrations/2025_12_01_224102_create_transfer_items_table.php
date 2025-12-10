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
        Schema::create('transfer_items', function (Blueprint $table) {
            $table->id();

            // Transfer relationship
            $table->foreignId('transfer_id')->constrained('transfers')->onDelete('cascade');

            // Item relationships
            $table->foreignId('source_item_id')->constrained('items')->onDelete('cascade');
            $table->foreignId('destination_item_id')->nullable()->constrained('items')->onDelete('set null');

            // Quantity and merging
            $table->integer('quantity');
            $table->boolean('merged')->default(false);

            $table->timestamps();

            // Indexes
            $table->index('transfer_id');
            $table->index('source_item_id');
            $table->index('destination_item_id');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('transfer_items');
    }
};
