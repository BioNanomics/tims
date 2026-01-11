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
        Schema::table('trust_relationship_invitation_tokens', function (Blueprint $table) {
            $table->unsignedInteger('max_uses')->nullable()->default(null)->change();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('trust_relationship_invitation_tokens', function (Blueprint $table) {
            $table->unsignedInteger('max_uses')->default(1)->change();
        });
    }
};
