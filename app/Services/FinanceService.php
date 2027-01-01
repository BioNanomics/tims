<?php

namespace App\Services;

use App\Models\Category;
use App\Models\FinanceAccount;
use App\Models\FinanceBudgetLine;
use App\Models\FinanceCategory;
use App\Models\FinanceCategoryMapping;
use App\Models\FinanceTransaction;
use App\Models\Location;
use App\Models\TrustRelationship;
use App\Support\Season;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Team finances setup: the built-in REFINERY account, default finance categories and the
 * item-category mapping. Setup is created on first use, so existing teams need no backfill.
 */
class FinanceService
{
    /**
     * Make sure the team has its default finance categories and, when it has an active trust
     * relationship with The REFINERY, its REFINERY account. Safe to call on every request.
     */
    public function ensureSetup(Location $location): void
    {
        $this->ensureDefaultCategories($location);
        $this->ensureRefineryAccount($location);
    }

    private function ensureDefaultCategories(Location $location): void
    {
        if ($location->financeCategories()->exists()) {
            return;
        }

        try {
            DB::transaction(function () use ($location) {
                foreach (FinanceCategory::DEFAULTS as $index => $name) {
                    $location->financeCategories()->create([
                        'name' => $name,
                        'is_fallback' => $name === FinanceCategory::FALLBACK_NAME,
                        'sort_order' => $index,
                    ]);
                }
            });
        } catch (UniqueConstraintViolationException) {
            // Another request seeded them first.
        }
    }

    private function ensureRefineryAccount(Location $location): void
    {
        $this->refineryAccount($location);
    }

    /**
     * The team's REFINERY account, created if it has an active trust relationship with The
     * REFINERY. With $create it's created even if that ended, for money already on its ledger.
     */
    public function refineryAccount(Location $location, bool $create = false): ?FinanceAccount
    {
        $refineryId = Location::refineryId();

        if ($refineryId === null || $location->id === $refineryId) {
            return null;
        }

        $accounts = fn () => $location->financeAccounts()->where('type', FinanceAccount::TYPE_REFINERY);
        if ($account = $accounts()->first()) {
            return $account;
        }

        if (! $create && ! TrustRelationship::betweenLocations($location, $refineryId)->active()->exists()) {
            return null;
        }

        try {
            return $location->financeAccounts()->create([
                'type' => FinanceAccount::TYPE_REFINERY,
                'name' => FinanceAccount::REFINERY_NAME,
                'opening_balance' => 0,
                'sort_order' => 0,
            ]);
        } catch (UniqueConstraintViolationException) {
            // Another request created it first. Locked, so MariaDB reads the row just saved.
            return $accounts()->lockForUpdate()->first();
        }
    }

    /**
     * Remove a finance category. Its budget lines and transactions move to the team's
     * fallback ("Other") category, so nothing is lost; its item-category mappings are deleted with it.
     */
    public function removeCategory(FinanceCategory $category): FinanceCategory
    {
        return DB::transaction(function () use ($category) {
            // Locked so a line can't be added to the category between the move and the delete.
            FinanceCategory::whereKey($category->id)->lockForUpdate()->first();
            $fallback = FinanceCategory::where('location_id', $category->location_id)->where('is_fallback', true)->firstOrFail();

            FinanceBudgetLine::where('finance_category_id', $category->id)->update(['finance_category_id' => $fallback->id]);
            FinanceTransaction::where('finance_category_id', $category->id)->update(['finance_category_id' => $fallback->id]);
            $category->delete();

            return $fallback;
        });
    }

    /**
     * Remove one of the team's own accounts. Returns false, removing nothing, if it has any
     * transactions: they'd no longer say where the money went.
     */
    public function removeAccount(FinanceAccount $account): bool
    {
        return DB::transaction(function () use ($account) {
            // Locked so a transaction can't be added between the check and the delete.
            FinanceAccount::whereKey($account->id)->lockForUpdate()->first();

            if (FinanceTransaction::where('finance_account_id', $account->id)->orWhere('to_account_id', $account->id)->exists()) {
                return false;
            }

            return (bool) $account->delete();
        });
    }

    /**
     * Totals of budget lines, per finance category and overall, in dollars. `net` is what's
     * left when all of it happens: the starting balance plus income minus expenses.
     *
     * @param  Collection<int, FinanceBudgetLine>  $lines
     * @return array{totals: array{starting: float, income: float, expenses: float, net: float}, categories: array<int, array{income: float, expenses: float}>}
     */
    public function budgetSummary(Collection $lines, float $startingBalance): array
    {
        // Added up in whole cents, so there's no float drift however many lines there are.
        $total = function (Collection $lines): array {
            $cents = fn (string $type) => $lines->where('type', $type)->sum(fn (FinanceBudgetLine $line) => $line->totalCents());
            $income = $cents(FinanceBudgetLine::TYPE_INCOME);
            $expenses = $cents(FinanceBudgetLine::TYPE_EXPENSE);

            return ['income' => $income / 100, 'expenses' => $expenses / 100];
        };
        $totals = $total($lines);

        return [
            'totals' => $totals + [
                'starting' => $startingBalance,
                'net' => round($startingBalance + $totals['income'] - $totals['expenses'], 2),
            ],
            'categories' => $lines->groupBy('finance_category_id')->map($total)->all(),
        ];
    }

    /**
     * What the team had in all its accounts, REFINERY included, when the season started.
     */
    public function startingBalance(Location $location, Season $season): float
    {
        return round($location->financeAccounts()->get()->sum(fn (FinanceAccount $account) => $account->startingBalance($season)), 2);
    }

    /**
     * The finance category an item category's spending counts toward: its own mapping, else
     * the nearest mapped parent category, else the team's fallback ("Other") category.
     */
    public function financeCategoryFor(Location $location, ?Category $category): ?FinanceCategory
    {
        $this->ensureDefaultCategories($location);

        $seen = [];
        while ($category && $category->location_id === $location->id && ! isset($seen[$category->id])) {
            $seen[$category->id] = true;

            $mapping = FinanceCategoryMapping::where('category_id', $category->id)->first();
            if ($mapping) {
                return $mapping->financeCategory;
            }

            $category = $category->parent;
        }

        return $location->financeCategories()->where('is_fallback', true)->first();
    }
}
