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
        Schema::table('trust_relationships', function (Blueprint $table) {
            $table->foreignId('invitation_token_id')
                ->nullable()
                ->after('requested_location_id')
                ->constrained('trust_relationship_invitation_tokens')
                ->nullOnDelete();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('trust_relationships', function (Blueprint $table) {
            $table->dropForeign(['invitation_token_id']);
            $table->dropColumn('invitation_token_id');
        });
    }
};
