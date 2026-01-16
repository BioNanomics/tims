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
        Schema::table('location_user', function (Blueprint $table) {
            // Add is_favorite column to allow users to mark locations as favorites
            $table->boolean('is_favorite')->default(false)->after('role');
            
            // Add index for efficient querying of favorite locations
            $table->index(['user_id', 'is_favorite']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('location_user', function (Blueprint $table) {
            $table->dropIndex(['user_id', 'is_favorite']);
            $table->dropColumn('is_favorite');
        });
    }
};

