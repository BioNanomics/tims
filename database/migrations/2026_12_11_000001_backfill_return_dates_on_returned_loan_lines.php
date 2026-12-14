<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Loans returned before #332 was fixed had their checkouts marked returned, but the
 * return date was written to transfers.actual_return_at, a column dropped in
 * 2026_01_04_000001, so it went nowhere. Their loan lines (transfer_items) still have
 * no actual_return_at, so they look unreturned: "Mark as Returned" still shows and would
 * remove the borrower's stock again, and they count as open or overdue loans.
 *
 * For each loan line whose checkouts are all returned, set actual_return_at to the latest
 * checkout return. Lines with an open checkout, or with no checkouts to go by, are left
 * alone. Running it again changes nothing.
 */
return new class extends Migration
{
    public function up(): void
    {
        $returnedLines = DB::table('transfer_items')
            ->where('transfer_type', 'loan')
            ->whereNull('actual_return_at')
            ->whereExists(fn ($query) => $query->select(DB::raw(1))
                ->from('item_checkouts')
                ->whereColumn('item_checkouts.transfer_item_id', 'transfer_items.id'))
            ->whereNotExists(fn ($query) => $query->select(DB::raw(1))
                ->from('item_checkouts')
                ->whereColumn('item_checkouts.transfer_item_id', 'transfer_items.id')
                ->whereNull('item_checkouts.returned_at'))
            ->pluck('id');

        foreach ($returnedLines as $transferItemId) {
            $returnedAt = DB::table('item_checkouts')
                ->where('transfer_item_id', $transferItemId)
                ->max('returned_at');

            DB::table('transfer_items')
                ->where('id', $transferItemId)
                ->whereNull('actual_return_at')
                ->update(['actual_return_at' => $returnedAt]);
        }
    }

    /**
     * Not reversible: the backfilled dates can't be told apart from real ones, and
     * clearing them would make returned loans look unreturned again.
     */
    public function down(): void
    {
        //
    }
};
