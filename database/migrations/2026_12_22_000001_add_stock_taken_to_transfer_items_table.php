<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('transfer_items', function (Blueprint $table) {
            // What approval actually took from the sender for this line:
            // [{"storage_location_id": int|null, "quantity": int}, ...]. Null for lines
            // approved before this was recorded. A return puts back exactly this.
            $table->json('stock_taken')->nullable()->after('source_storage_location_id');
        });
    }

    public function down(): void
    {
        Schema::table('transfer_items', function (Blueprint $table) {
            $table->dropColumn('stock_taken');
        });
    }
};
