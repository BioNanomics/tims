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
        // Disable foreign key checks to allow dropping tables with constraints
        Schema::disableForeignKeyConstraints();

        // Note: The trust_account_transaction_id column was originally created in
        // 2025_12_01_224056_create_transfers_table.php but has been removed from
        // that migration for SQLite compatibility. No column dropping needed here.

        // Drop deprecated trust_account_transactions table
        Schema::dropIfExists('trust_account_transactions');

        // Drop deprecated trust_accounts table
        Schema::dropIfExists('trust_accounts');

        // Re-enable foreign key checks
        Schema::enableForeignKeyConstraints();
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        // Recreate trust_accounts table
        Schema::create('trust_accounts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('location_id')->constrained()->onDelete('cascade');
            $table->foreignId('trusted_location_id')->constrained('locations')->onDelete('cascade');
            $table->decimal('balance', 10, 2)->default(0);
            $table->timestamps();

            $table->unique(['location_id', 'trusted_location_id']);
        });

        // Recreate trust_account_transactions table
        Schema::create('trust_account_transactions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('trust_account_id')->constrained()->onDelete('cascade');
            $table->enum('type', ['credit', 'debit']);
            $table->decimal('amount', 10, 2);
            $table->text('description');
            $table->foreignId('user_id')->constrained()->onDelete('cascade');
            $table->timestamps();
        });

        // Note: We no longer recreate the trust_account_transaction_id column on transfers
        // since it was removed from the original migration for SQLite compatibility
    }
};
