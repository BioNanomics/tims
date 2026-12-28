<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     *
     * A return transfer sends the items of an approved transfer back to its sender after the
     * receiver cancelled it (#231). It points at the transfer it returns; null for every
     * other transfer.
     */
    public function up(): void
    {
        Schema::table('transfers', function (Blueprint $table) {
            $table->foreignId('return_of_transfer_id')->nullable()->after('notes')
                ->constrained('transfers')->nullOnDelete();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('transfers', function (Blueprint $table) {
            $table->dropConstrainedForeignId('return_of_transfer_id');
        });
    }
};
