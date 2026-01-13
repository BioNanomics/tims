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
        Schema::table('item_vendor', function (Blueprint $table) {
            // Add vendor_sku field after item_number
            // This is the vendor's internal SKU/part number, separate from their item number
            $table->string('vendor_sku')->nullable()->after('item_number');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('item_vendor', function (Blueprint $table) {
            $table->dropColumn('vendor_sku');
        });
    }
};

