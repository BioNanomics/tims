<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Stock is counted in single units, so cheap hardware has real per-unit prices below a cent
 * (a $5.50 bag of 100 screws is $0.055 each). Every per-unit amount gets 4 decimals; totals
 * (charges, balances, transactions) are real money moving and stay at 2.
 */
return new class extends Migration
{
    private const COLUMNS = [
        'items' => ['price', 'cost'],
        'purchase_order_items' => ['unit_cost'],
        'stock_movements' => ['unit_cost'],
        'transfer_items' => ['charged_unit_price', 'new_item_price'],
        'transfers' => ['new_item_price'],
    ];

    public function up(): void
    {
        $this->resize(12, 4);
    }

    /** Rounds any sub-cent prices saved since back to the cent. */
    public function down(): void
    {
        $this->resize(10, 2);
    }

    private function resize(int $total, int $places): void
    {
        foreach (self::COLUMNS as $table => $columns) {
            Schema::table($table, function (Blueprint $blueprint) use ($columns, $total, $places) {
                foreach ($columns as $column) {
                    $blueprint->decimal($column, $total, $places)->nullable()->change();
                }
            });
        }
    }
};
