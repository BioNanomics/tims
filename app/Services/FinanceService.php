<?php

namespace App\Services;

use App\Models\Category;
use App\Models\FinanceAccount;
use App\Models\FinanceCategory;
use App\Models\FinanceCategoryMapping;
use App\Models\Location;
use App\Models\TrustRelationship;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

/**
 * Team finances setup: the built-in REFINERY account, default finance categories and the
 * item-category mapping. Setup is created on first use, so existing teams need no backfill.
 */
class FinanceService
{
    /**
     * Make sure the team has its default finance categories and, when it has a trust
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
        $refineryId = Location::refineryId();

        if ($refineryId === null || $location->id === $refineryId) {
            return;
        }

        if ($location->financeAccounts()->where('type', FinanceAccount::TYPE_REFINERY)->exists()) {
            return;
        }

        if (! TrustRelationship::betweenLocations($location, $refineryId)->exists()) {
            return;
        }

        try {
            $location->financeAccounts()->create([
                'type' => FinanceAccount::TYPE_REFINERY,
                'name' => 'REFINERY',
                'opening_balance' => 0,
                'sort_order' => 0,
            ]);
        } catch (UniqueConstraintViolationException) {
            // Created by another request, or the team already has a manual account named
            // "REFINERY"; either way there's nothing more to do here.
        }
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
