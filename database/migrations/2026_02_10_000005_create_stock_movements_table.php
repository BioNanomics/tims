<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     *
     * One row per change to an item's quantity at a storage location. Columns are
     * structured (not JSON) so a reporting module can aggregate them in SQL, e.g.
     * "cost of parts put on Robot A this season". unit_cost is the item's cost at the
     * time of the movement, since items.cost only holds the current value.
     */
    public function up(): void
    {
        Schema::create('stock_movements', function (Blueprint $table) {
            $table->id();
            $table->foreignId('location_id')->constrained('locations')->cascadeOnDelete();
            $table->foreignId('item_id')->constrained('items')->cascadeOnDelete();
            $table->foreignId('from_storage_location_id')->nullable()->constrained('storage_locations')->nullOnDelete();
            $table->foreignId('to_storage_location_id')->nullable()->constrained('storage_locations')->nullOnDelete();
            $table->unsignedInteger('quantity');
            $table->decimal('unit_cost', 10, 2)->nullable();
            $table->string('type'); // move | adjustment
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('reason')->nullable();
            $table->timestamp('created_at');

            $table->index(['location_id', 'created_at']);
            $table->index(['item_id', 'created_at']);
            $table->index('from_storage_location_id');
            $table->index('to_storage_location_id');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('stock_movements');
    }
};
