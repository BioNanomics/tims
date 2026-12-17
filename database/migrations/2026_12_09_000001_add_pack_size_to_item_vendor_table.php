<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * How many units the vendor sells together as one pack (e.g. 25 for a 25-pack of screws).
     * 1 means the item is sold individually, which matches every existing row.
     */
    public function up(): void
    {
        Schema::table('item_vendor', function (Blueprint $table) {
            $table->unsignedInteger('pack_size')->default(1)->after('vendor_sku');
        });
    }

    public function down(): void
    {
        Schema::table('item_vendor', function (Blueprint $table) {
            $table->dropColumn('pack_size');
        });
    }
};
