<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // One planned income or expense in a team's season budget (#298). Category and season
        // totals are always added up from these lines, never stored.
        Schema::create('finance_budget_lines', function (Blueprint $table) {
            $table->id();
            $table->foreignId('location_id')->constrained()->cascadeOnDelete();
            $table->unsignedSmallInteger('season'); // start year, e.g. 2026 = Aug 1, 2026 to Jul 31, 2027
            // FinanceService::removeCategory() moves the lines to "Other" before a category goes.
            $table->foreignId('finance_category_id')->constrained()->cascadeOnDelete();
            // Null = not decided yet, or the account was removed.
            $table->foreignId('finance_account_id')->nullable()->constrained()->nullOnDelete();
            $table->string('type', 10); // income | expense
            $table->string('description');
            $table->unsignedInteger('quantity')->default(1);
            $table->decimal('unit_cost', 12, 4);
            $table->date('expected_on')->nullable();
            // Same meaning as items.consumable; only used for expenses.
            $table->boolean('consumable')->default(true);
            $table->timestamps();

            $table->index(['location_id', 'season']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('finance_budget_lines');
    }
};
