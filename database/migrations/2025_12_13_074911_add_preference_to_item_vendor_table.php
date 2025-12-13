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
            // preference: 'preferred', 'discouraged', or null (neutral)
            $table->string('preference')->nullable()->after('product_link');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('item_vendor', function (Blueprint $table) {
            $table->dropColumn('preference');
        });
    }
};
