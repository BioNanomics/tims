<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Each transfer line or trust balance change is recorded once per team (#300).
        // Transactions entered by hand have no source, so any number of them is allowed.
        Schema::table('finance_transactions', function (Blueprint $table) {
            $table->unique(['location_id', 'source_type', 'source_id'], 'finance_transactions_source_unique');
        });
    }

    public function down(): void
    {
        Schema::table('finance_transactions', function (Blueprint $table) {
            $table->dropUnique('finance_transactions_source_unique');
        });
    }
};
