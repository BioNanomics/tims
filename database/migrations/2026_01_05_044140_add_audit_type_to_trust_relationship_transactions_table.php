<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        // Add 'audit' to the type enum for non-financial audit log entries
        // Use database-agnostic approach
        $driver = DB::connection()->getDriverName();

        if ($driver === 'mysql') {
            DB::statement("ALTER TABLE trust_relationship_transactions MODIFY COLUMN type ENUM('credit', 'debit', 'transfer_charge', 'audit') NOT NULL");
        }
        // SQLite doesn't support ENUM, so the column is already a string type that accepts any value
        // No migration needed for SQLite
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        // Remove 'audit' from the type enum
        $driver = DB::connection()->getDriverName();

        if ($driver === 'mysql') {
            DB::statement("ALTER TABLE trust_relationship_transactions MODIFY COLUMN type ENUM('credit', 'debit', 'transfer_charge') NOT NULL");
        }
        // SQLite doesn't support ENUM, so no migration needed
    }
};
