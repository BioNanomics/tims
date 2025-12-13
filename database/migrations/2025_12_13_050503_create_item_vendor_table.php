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
        Schema::create('item_vendor', function (Blueprint $table) {
            $table->id();
            $table->foreignId('item_id')->constrained('items')->onDelete('cascade');
            $table->foreignId('vendor_id')->constrained('vendors')->onDelete('cascade');
            $table->string('item_number')->nullable(); // Vendor's specific SKU/part number for this item
            $table->text('product_link')->nullable(); // URL to vendor's product page for this item
            $table->timestamps();

            // An item can only have one association per vendor
            $table->unique(['item_id', 'vendor_id']);

            // Index for quick vendor lookups
            $table->index('vendor_id');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('item_vendor');
    }
};
