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
        // Drop the vendor_relationships table as it's no longer needed
        Schema::dropIfExists('vendor_relationships');
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        // Recreate the vendor_relationships table for rollback
        Schema::create('vendor_relationships', function (Blueprint $table) {
            $table->id();
            $table->foreignId('location_id')->constrained('locations')->onDelete('cascade');
            $table->foreignId('vendor_id')->constrained('vendors')->onDelete('cascade');
            $table->string('account_number')->nullable();
            $table->decimal('discount_rate', 5, 2)->nullable();
            $table->string('payment_terms')->nullable();
            $table->string('contact_name')->nullable();
            $table->string('contact_email')->nullable();
            $table->string('contact_phone')->nullable();
            $table->text('notes')->nullable();
            $table->timestamps();

            $table->unique(['location_id', 'vendor_id']);
        });
    }
};

