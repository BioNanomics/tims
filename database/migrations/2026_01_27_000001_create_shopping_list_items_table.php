<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('shopping_list_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('location_id')->constrained('locations')->onDelete('cascade');
            $table->foreignId('item_id')->nullable()->constrained('items')->onDelete('cascade');
            $table->string('item_name');
            $table->integer('quantity')->default(1);
            $table->text('notes')->nullable();
            $table->string('product_url', 500)->nullable();
            $table->foreignId('vendor_id')->nullable()->constrained('vendors')->onDelete('set null');
            $table->foreignId('added_by')->constrained('users')->onDelete('cascade');
            $table->timestamps();

            // Indexes for common queries
            $table->index('location_id');
            $table->index('item_id');
            $table->index('vendor_id');
            $table->index('added_by');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('shopping_list_items');
    }
};

