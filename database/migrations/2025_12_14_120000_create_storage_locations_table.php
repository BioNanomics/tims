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
        // Create the storage_locations table for hierarchical storage
        Schema::create('storage_locations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('location_id')->constrained('locations')->onDelete('cascade');
            $table->foreignId('parent_id')->nullable()->constrained('storage_locations')->onDelete('cascade');
            $table->string('name');
            $table->string('path')->nullable(); // Cached full path like "Pit > Blue Toolbox > Drawer 2"
            $table->integer('depth')->default(0); // Depth in hierarchy (0 = root)
            $table->integer('sort_order')->default(0);
            $table->timestamps();

            $table->index(['location_id', 'parent_id']);
            $table->index(['location_id', 'depth']);
        });

        // Add storage_location_mode to locations table
        // Values: 'freeform' (text only), 'hierarchy' (structured only), 'both' (either)
        Schema::table('locations', function (Blueprint $table) {
            $table->string('storage_location_mode')->default('freeform')->after('settings');
        });

        // Add storage_location_id to items table (for hierarchical storage)
        Schema::table('items', function (Blueprint $table) {
            $table->foreignId('storage_location_id')
                ->nullable()
                ->after('storage_location')
                ->constrained('storage_locations')
                ->onDelete('set null');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('items', function (Blueprint $table) {
            $table->dropConstrainedForeignId('storage_location_id');
        });

        Schema::table('locations', function (Blueprint $table) {
            $table->dropColumn('storage_location_mode');
        });

        Schema::dropIfExists('storage_locations');
    }
};

