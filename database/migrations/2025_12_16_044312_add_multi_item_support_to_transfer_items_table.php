<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     *
     * This migration adds per-item fields to support multiple items per transfer.
     * Previously, quantity_requested, quantity_approved, and receipt configuration
     * were stored on the transfers table. Now each transfer_item has its own:
     * - quantity_requested / quantity_approved
     * - completion_option, merge_with_item_id, new_item_* fields
     */
    public function up(): void
    {
        Schema::table('transfer_items', function (Blueprint $table) {
            // Per-item quantity fields (rename existing 'quantity' to 'quantity_requested')
            // The existing 'quantity' column will be used as quantity_requested
            $table->integer('quantity_approved')->nullable()->after('quantity');

            // Per-item receipt configuration
            // completion_option: merge_suggested, merge_manual, or create_new
            $table->string('completion_option')->nullable()->after('destination_item_name');

            // If merging, which destination item to merge with
            $table->foreignId('merge_with_item_id')->nullable()->after('completion_option')
                ->constrained('items')->onDelete('set null');

            // If creating new item, the item details
            $table->string('new_item_name')->nullable()->after('merge_with_item_id');
            $table->string('new_item_sku')->nullable()->after('new_item_name');
            $table->decimal('new_item_price', 10, 2)->nullable()->after('new_item_sku');
            $table->text('new_item_notes')->nullable()->after('new_item_price');

            // Track when receipt was configured for this specific item
            $table->timestamp('receipt_configured_at')->nullable()->after('new_item_notes');
        });

        // Make source_item_id nullable to support receiver-initiated transfers
        // where the sender hasn't joined yet
        Schema::table('transfer_items', function (Blueprint $table) {
            $table->foreignId('source_item_id')->nullable()->change();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('transfer_items', function (Blueprint $table) {
            $table->dropForeign(['merge_with_item_id']);
            $table->dropColumn([
                'quantity_approved',
                'completion_option',
                'merge_with_item_id',
                'new_item_name',
                'new_item_sku',
                'new_item_price',
                'new_item_notes',
                'receipt_configured_at',
            ]);
        });
    }
};
