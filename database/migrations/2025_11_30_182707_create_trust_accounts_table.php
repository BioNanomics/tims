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
        Schema::create('trust_accounts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('location_id')->constrained('locations')->onDelete('cascade');
            $table->foreignId('trusted_location_id')->constrained('locations')->onDelete('cascade');
            $table->decimal('balance', 10, 2)->default(0);
            $table->boolean('emergency_override')->default(false);
            $table->text('notes')->nullable();
            $table->timestamps();

            // Each location can only have one trust account with another location
            $table->unique(['location_id', 'trusted_location_id']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('trust_accounts');
    }
};
