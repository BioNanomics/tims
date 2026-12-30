<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Money in, out, or moved between a team's accounts (#299). A move is one row.
        Schema::create('finance_transactions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('location_id')->constrained()->cascadeOnDelete();
            $table->string('type', 10); // income | expense | move
            // Where the money came from or went to; for a move, where it came from.
            // An account with transactions can't be removed (FinanceService::removeAccount()).
            $table->foreignId('finance_account_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('to_account_id')->nullable()->constrained('finance_accounts')->nullOnDelete(); // moves only
            // Null for moves. FinanceService::removeCategory() moves the rest to "Other".
            $table->foreignId('finance_category_id')->nullable()->constrained()->nullOnDelete();
            $table->string('description');
            $table->unsignedInteger('quantity')->default(1);
            $table->decimal('unit_cost', 12, 4);
            // Quantity × unit cost to the cent, set by the model, so balances can be summed in SQL.
            $table->decimal('amount', 16, 2);
            $table->date('occurred_on');
            $table->boolean('consumable')->default(true);
            // What created an automatic transaction (#300, #301). Null = entered by hand.
            $table->nullableMorphs('source');
            // Moves out of the REFINERY account only: the request The REFINERY answers, and the
            // trust ledger row that lowered the balance. The move counts once it has that row.
            $table->foreignId('trust_request_id')->nullable()->unique()
                ->constrained('trust_balance_adjustment_requests')->nullOnDelete();
            $table->foreignId('trust_transaction_id')->nullable()->unique()
                ->constrained('trust_relationship_transactions')->nullOnDelete();
            $table->foreignId('created_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['location_id', 'occurred_on']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('finance_transactions');
    }
};
