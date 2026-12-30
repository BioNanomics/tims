<?php

namespace App\Http\Controllers;

use App\Models\Category;
use App\Models\FinanceAccount;
use App\Models\FinanceCategory;
use App\Models\FinanceCategoryMapping;
use App\Models\Location;
use App\Services\FinanceService;
use App\Support\Season;
use Closure;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Team finances setup (#297): accounts, finance categories and the item-category mapping.
 */
class FinanceController extends Controller
{
    public function __construct(private FinanceService $finance) {}

    public function index(Location $location): Response
    {
        Gate::authorize('viewFinances', $location);

        $this->finance->ensureSetup($location);

        $refineryId = Location::refineryId();
        $accounts = $location->financeAccounts()->get()->map(function (FinanceAccount $account) use ($refineryId) {
            $relationship = $account->refineryRelationship();

            return [
                'id' => $account->id,
                'type' => $account->type,
                'name' => $account->name,
                'opening_balance' => $account->isRefinery() ? null : (float) $account->opening_balance,
                'balance' => $account->currentBalance(),
                'trust_relationship_id' => $relationship?->id,
                'refinery_location_id' => $account->isRefinery() ? $refineryId : null,
            ];
        })->sortBy(fn ($a) => $a['type'] === FinanceAccount::TYPE_REFINERY ? 0 : 1)->values();

        $mappings = FinanceCategoryMapping::where('location_id', $location->id)
            ->pluck('finance_category_id', 'category_id');

        return Inertia::render('Locations/Finances/Index', [
            'location' => $location->only(['id', 'name']),
            'season' => Season::current()->toArray(),
            'accounts' => $accounts,
            'financeCategories' => $location->financeCategories()->get(['id', 'name', 'is_fallback']),
            'itemCategories' => $this->flattenedItemCategories($location),
            'mappings' => $mappings,
            'isRefinery' => $location->isRefinery(),
            'refineryConfigured' => $refineryId !== null,
            'can' => [
                'manageFinances' => Gate::allows('manageFinances', $location),
                'viewTrustRelationships' => Gate::allows('viewTrustRelationships', $location),
            ],
        ]);
    }

    public function storeAccount(Request $request, Location $location): RedirectResponse
    {
        Gate::authorize('manageFinances', $location);

        $validated = $request->validate([
            'name' => ['required', 'string', 'max:100', $this->notReservedName(), Rule::unique('finance_accounts')->where('location_id', $location->id)],
            'opening_balance' => ['required', 'numeric', 'between:-99999999.99,99999999.99'],
        ]);

        $location->financeAccounts()->create([
            'type' => FinanceAccount::TYPE_MANUAL,
            'name' => $validated['name'],
            'opening_balance' => $validated['opening_balance'],
            'opening_balance_season' => Season::current()->startYear,
            'sort_order' => (int) $location->financeAccounts()->max('sort_order') + 1,
        ]);

        return back()->with('success', 'Account added.');
    }

    public function updateAccount(Request $request, Location $location, FinanceAccount $account): RedirectResponse
    {
        Gate::authorize('manageFinances', $location);
        $this->ensureBelongs($account->location_id, $location);

        if ($account->isRefinery()) {
            return back()->with('error', "The REFINERY account follows your team's trust balance and can't be edited.");
        }

        $validated = $request->validate([
            'name' => ['required', 'string', 'max:100', $this->notReservedName(), Rule::unique('finance_accounts')->where('location_id', $location->id)->ignore($account->id)],
            'opening_balance' => ['required', 'numeric', 'between:-99999999.99,99999999.99'],
        ]);

        $account->update($validated);

        return back()->with('success', 'Account updated.');
    }

    public function destroyAccount(Location $location, FinanceAccount $account): RedirectResponse
    {
        Gate::authorize('manageFinances', $location);
        $this->ensureBelongs($account->location_id, $location);

        if ($account->isRefinery()) {
            return back()->with('error', "The REFINERY account can't be removed.");
        }

        if (! $this->finance->removeAccount($account)) {
            return back()->with('error', "\"{$account->name}\" has transactions, so it can't be removed.");
        }

        return back()->with('success', 'Account removed.');
    }

    public function storeCategory(Request $request, Location $location): RedirectResponse
    {
        Gate::authorize('manageFinances', $location);
        $this->finance->ensureSetup($location);

        $validated = $request->validate([
            'name' => ['required', 'string', 'max:100', Rule::unique('finance_categories')->where('location_id', $location->id)],
        ]);

        $location->financeCategories()->create([
            'name' => $validated['name'],
            'sort_order' => (int) $location->financeCategories()->max('sort_order') + 1,
        ]);

        return back()->with('success', 'Category added.');
    }

    public function updateCategory(Request $request, Location $location, FinanceCategory $financeCategory): RedirectResponse
    {
        Gate::authorize('manageFinances', $location);
        $this->ensureBelongs($financeCategory->location_id, $location);

        $validated = $request->validate([
            'name' => ['required', 'string', 'max:100', Rule::unique('finance_categories')->where('location_id', $location->id)->ignore($financeCategory->id)],
        ]);

        $financeCategory->update($validated);

        return back()->with('success', 'Category renamed.');
    }

    public function destroyCategory(Location $location, FinanceCategory $financeCategory): RedirectResponse
    {
        Gate::authorize('manageFinances', $location);
        $this->ensureBelongs($financeCategory->location_id, $location);

        if ($financeCategory->is_fallback) {
            return back()->with('error', "\"{$financeCategory->name}\" catches anything that isn't mapped, so it can't be removed. You can rename it.");
        }

        $fallback = $this->finance->removeCategory($financeCategory)->name;

        return back()->with('success', "Category removed. Its budget lines and transactions moved to {$fallback}, and item categories mapped to it now use their parent's choice, or {$fallback}.");
    }

    /**
     * Save the whole item-category → finance-category mapping. A null value removes the
     * mapping, so that item category falls back to its parent's mapping or "Other".
     */
    public function updateMappings(Request $request, Location $location): RedirectResponse
    {
        Gate::authorize('manageFinances', $location);

        $validated = $request->validate([
            'mappings' => ['present', 'array'],
            'mappings.*.category_id' => ['required', 'integer', Rule::exists('categories', 'id')->where('location_id', $location->id)],
            'mappings.*.finance_category_id' => ['nullable', 'integer', Rule::exists('finance_categories', 'id')->where('location_id', $location->id)],
        ]);

        DB::transaction(function () use ($validated, $location) {
            foreach ($validated['mappings'] as $row) {
                if ($row['finance_category_id'] === null) {
                    FinanceCategoryMapping::where('location_id', $location->id)
                        ->where('category_id', $row['category_id'])
                        ->delete();

                    continue;
                }

                FinanceCategoryMapping::updateOrCreate(
                    ['category_id' => $row['category_id']],
                    ['location_id' => $location->id, 'finance_category_id' => $row['finance_category_id']],
                );
            }
        });

        return back()->with('success', 'Category mapping saved.');
    }

    /**
     * "REFINERY" belongs to the built-in account. A team's own account with that name would
     * stop the built-in one from being created once the team is connected to The REFINERY.
     */
    private function notReservedName(): Closure
    {
        return function (string $attribute, mixed $value, Closure $fail) {
            if (is_string($value) && strcasecmp(trim($value), FinanceAccount::REFINERY_NAME) === 0) {
                $fail('"REFINERY" is the name of the built-in account. Please choose another name.');
            }
        };
    }

    private function ensureBelongs(int $locationId, Location $location): void
    {
        abort_unless($locationId === $location->id, 404);
    }

    /**
     * The team's item categories in tree order, each with its depth and parent, for the
     * mapping table.
     *
     * @return array<int, array{id: int, name: string, depth: int, parent_id: int|null}>
     */
    private function flattenedItemCategories(Location $location): array
    {
        $byParent = Category::where('location_id', $location->id)
            ->orderBy('sort_order')->orderBy('name')
            ->get(['id', 'name', 'parent_id'])
            ->groupBy(fn ($c) => $c->parent_id ?? 0);

        $rows = [];
        $walk = function ($parentId, int $depth) use (&$walk, &$rows, $byParent) {
            foreach ($byParent->get($parentId, []) as $category) {
                $rows[] = ['id' => $category->id, 'name' => $category->name, 'depth' => $depth, 'parent_id' => $category->parent_id];
                if ($depth < 10) {
                    $walk($category->id, $depth + 1);
                }
            }
        };
        $walk(0, 0);

        return $rows;
    }
}
