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
        Schema::table('transfers', function (Blueprint $table) {
            // Receipt configuration fields - allow receiver to pre-configure how they want to receive items
            // This eliminates the need for a separate "Receive Items" step after approval

            // The completion option: merge_suggested, merge_manual, or create_new
            $table->string('completion_option')->nullable()->after('completed_at');

            // If merging, which item to merge with
            $table->foreignId('merge_with_item_id')->nullable()->constrained('items')->after('completion_option');

            // If creating new item, the item details
            $table->string('new_item_name')->nullable()->after('merge_with_item_id');
            $table->string('new_item_sku')->nullable()->after('new_item_name');
            $table->decimal('new_item_price', 10, 2)->nullable()->after('new_item_sku');
            $table->text('new_item_notes')->nullable()->after('new_item_price');

            // Track when and by whom the receipt was configured
            $table->timestamp('receipt_configured_at')->nullable()->after('new_item_notes');
            $table->foreignId('receipt_configured_by_user_id')->nullable()->constrained('users')->after('receipt_configured_at');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('transfers', function (Blueprint $table) {
            $table->dropForeign(['receipt_configured_by_user_id']);
            $table->dropForeign(['merge_with_item_id']);
            $table->dropColumn([
                'completion_option',
                'merge_with_item_id',
                'new_item_name',
                'new_item_sku',
                'new_item_price',
                'new_item_notes',
                'receipt_configured_at',
                'receipt_configured_by_user_id',
            ]);
        });
    }
};
