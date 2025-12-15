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
            // Rename pairing_code to join_token and increase length to 64 characters for URL-safe tokens
            $table->string('pairing_code', 64)->nullable()->change();
        });

        // Rename the column
        Schema::table('transfers', function (Blueprint $table) {
            $table->renameColumn('pairing_code', 'join_token');
            $table->renameColumn('pairing_code_expires_at', 'join_token_expires_at');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('transfers', function (Blueprint $table) {
            $table->renameColumn('join_token', 'pairing_code');
            $table->renameColumn('join_token_expires_at', 'pairing_code_expires_at');
        });

        Schema::table('transfers', function (Blueprint $table) {
            $table->string('pairing_code', 10)->nullable()->change();
        });
    }
};
