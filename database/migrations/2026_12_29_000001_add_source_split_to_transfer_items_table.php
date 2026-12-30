<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('transfer_items', function (Blueprint $table) {
            // When the sender takes one line from several storage locations:
            // [{"storage_location_id": int, "quantity": int}, ...], adding up to the line's
            // quantity. source_storage_location_id is null then.
            $table->json('source_split')->nullable()->after('source_storage_location_id');
        });
    }

    public function down(): void
    {
        Schema::table('transfer_items', function (Blueprint $table) {
            $table->dropColumn('source_split');
        });
    }
};
