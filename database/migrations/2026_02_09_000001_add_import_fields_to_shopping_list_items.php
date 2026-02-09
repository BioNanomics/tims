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
        Schema::table('shopping_list_items', function (Blueprint $table) {
            $table->string('import_session_id')->nullable()->after('added_by');
            $table->string('bom_sku')->nullable()->after('import_session_id');
            $table->text('bom_description')->nullable()->after('bom_sku');
            
            $table->index('bom_sku');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('shopping_list_items', function (Blueprint $table) {
            $table->dropIndex(['bom_sku']);
            $table->dropColumn(['import_session_id', 'bom_sku', 'bom_description']);
        });
    }
};

