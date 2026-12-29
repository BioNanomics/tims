<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // A team's money accounts. The 'refinery' account is the team's trust relationship
        // with The REFINERY: its balance is always read from that relationship, never stored.
        Schema::create('finance_accounts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('location_id')->constrained()->cascadeOnDelete();
            $table->string('type', 20); // refinery | manual
            $table->string('name');
            $table->decimal('opening_balance', 12, 2)->default(0);
            // Season (start year) the opening balance is as of, e.g. 2026 = Aug 1, 2026.
            $table->unsignedSmallInteger('opening_balance_season')->nullable();
            $table->unsignedInteger('sort_order')->default(0);
            $table->timestamps();

            $table->unique(['location_id', 'name']);
            $table->index(['location_id', 'type']);
        });

        Schema::create('finance_categories', function (Blueprint $table) {
            $table->id();
            $table->foreignId('location_id')->constrained()->cascadeOnDelete();
            $table->string('name');
            // The "Other" category unmapped item categories fall back to. One per team; it can be
            // renamed but not deleted.
            $table->boolean('is_fallback')->default(false);
            $table->unsignedInteger('sort_order')->default(0);
            $table->timestamps();

            $table->unique(['location_id', 'name']);
        });

        // Which finance category an item category's spending counts toward, per team.
        Schema::create('finance_category_mappings', function (Blueprint $table) {
            $table->id();
            $table->foreignId('location_id')->constrained()->cascadeOnDelete();
            $table->foreignId('category_id')->unique()->constrained()->cascadeOnDelete();
            $table->foreignId('finance_category_id')->constrained()->cascadeOnDelete();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('finance_category_mappings');
        Schema::dropIfExists('finance_categories');
        Schema::dropIfExists('finance_accounts');
    }
};
