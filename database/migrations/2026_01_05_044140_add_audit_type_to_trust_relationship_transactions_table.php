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
        // Add 'audit' to the type enum for non-financial audit log entries
        \DB::statement("ALTER TABLE trust_relationship_transactions MODIFY COLUMN type ENUM('credit', 'debit', 'transfer_charge', 'audit') NOT NULL");
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        // Remove 'audit' from the type enum
        \DB::statement("ALTER TABLE trust_relationship_transactions MODIFY COLUMN type ENUM('credit', 'debit', 'transfer_charge') NOT NULL");
    }
};
