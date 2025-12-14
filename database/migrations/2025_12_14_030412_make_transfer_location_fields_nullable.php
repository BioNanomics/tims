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
        Schema::table('transfers', function (Blueprint $table) {
            // Drop existing foreign key constraints
            $table->dropForeign(['source_location_id']);
            $table->dropForeign(['destination_location_id']);

            // Make columns nullable
            $table->foreignId('source_location_id')->nullable()->change();
            $table->foreignId('destination_location_id')->nullable()->change();

            // Re-add foreign key constraints with nullable support
            $table->foreign('source_location_id')
                ->references('id')
                ->on('locations')
                ->onDelete('cascade');
            $table->foreign('destination_location_id')
                ->references('id')
                ->on('locations')
                ->onDelete('cascade');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('transfers', function (Blueprint $table) {
            // Drop existing foreign key constraints
            $table->dropForeign(['source_location_id']);
            $table->dropForeign(['destination_location_id']);

            // Make columns required again
            $table->foreignId('source_location_id')->nullable(false)->change();
            $table->foreignId('destination_location_id')->nullable(false)->change();

            // Re-add foreign key constraints
            $table->foreign('source_location_id')
                ->references('id')
                ->on('locations')
                ->onDelete('cascade');
            $table->foreign('destination_location_id')
                ->references('id')
                ->on('locations')
                ->onDelete('cascade');
        });
    }
};
