<?php

namespace App\Http\Controllers;

use App\Models\FinanceAccount;
use App\Models\FinanceBudgetLine;
use App\Models\FinanceCategory;
use App\Models\Location;
use App\Services\FinanceService;
use App\Support\Season;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

/**
 * A team's budget for the current season, as individual lines (#298). Members can view it;
 * inventory managers and admins can edit it.
 */
class FinanceBudgetController extends Controller
{
    public function __construct(private FinanceService $finance) {}

    public function index(Location $location): Response
    {
        Gate::authorize('viewFinances', $location);

        $this->finance->ensureSetup($location);

        $season = Season::current();
        $lines = $location->financeBudgetLines()->where('season', $season->startYear)->orderBy('id')->get();
        $summary = $this->finance->budgetSummary($lines, $this->finance->startingBalance($location, $season));

        return Inertia::render('Locations/Finances/Budget', [
            'location' => $location->only(['id', 'name']),
            'season' => $season->toArray(),
            'categories' => $location->financeCategories()->get()->map(fn (FinanceCategory $category) => [
                'id' => $category->id,
                'name' => $category->name,
                'totals' => $summary['categories'][$category->id] ?? null,
            ]),
            'accounts' => $location->financeAccounts()->get()
                ->sortBy(fn (FinanceAccount $account) => $account->isRefinery() ? 0 : 1)->values()
                ->map(fn (FinanceAccount $account) => $account->only(['id', 'name'])),
            'lines' => $lines->map(fn (FinanceBudgetLine $line) => [
                'id' => $line->id,
                'type' => $line->type,
                'description' => $line->description,
                'finance_category_id' => $line->finance_category_id,
                'finance_account_id' => $line->finance_account_id,
                'quantity' => $line->quantity,
                'unit_cost' => $line->unit_cost,
                'expected_on' => $line->expected_on?->toDateString(),
                'consumable' => $line->consumable,
                'total' => $line->totalCents() / 100,
            ]),
            'totals' => $summary['totals'],
            'can' => ['manageFinances' => Gate::allows('manageFinances', $location)],
        ]);
    }

    public function store(Request $request, Location $location): RedirectResponse
    {
        Gate::authorize('manageFinances', $location);

        $season = Season::current();
        $location->financeBudgetLines()->create($this->validated($request, $location, $season) + ['season' => $season->startYear]);

        return back()->with('success', 'Budget line added.');
    }

    public function update(Request $request, Location $location, FinanceBudgetLine $budgetLine): RedirectResponse
    {
        Gate::authorize('manageFinances', $location);
        abort_unless($budgetLine->location_id === $location->id, 404);

        $budgetLine->update($this->validated($request, $location, new Season($budgetLine->season)));

        return back()->with('success', 'Budget line updated.');
    }

    public function destroy(Location $location, FinanceBudgetLine $budgetLine): RedirectResponse
    {
        Gate::authorize('manageFinances', $location);
        abort_unless($budgetLine->location_id === $location->id, 404);

        $budgetLine->delete();

        return back()->with('success', 'Budget line removed.');
    }

    /** @return array<string, mixed> */
    private function validated(Request $request, Location $location, Season $season): array
    {
        return $request->validate([
            'type' => ['required', Rule::in([FinanceBudgetLine::TYPE_INCOME, FinanceBudgetLine::TYPE_EXPENSE])],
            'description' => ['required', 'string', 'max:255'],
            'finance_category_id' => ['required', 'integer', Rule::exists('finance_categories', 'id')->where('location_id', $location->id)],
            'finance_account_id' => ['nullable', 'integer', Rule::exists('finance_accounts', 'id')->where('location_id', $location->id)],
            'quantity' => ['required', 'integer', 'between:1,100000'],
            'unit_cost' => ['required', 'numeric', 'decimal:0,4', 'between:0,9999999.9999'],
            'expected_on' => [
                'nullable',
                'date_format:Y-m-d',
                'after_or_equal:'.$season->start()->toDateString(),
                'before_or_equal:'.$season->end()->toDateString(),
            ],
            'consumable' => ['required', 'boolean'],
        ], [
            'expected_on.after_or_equal' => "The date must be in the {$season->label()} season.",
            'expected_on.before_or_equal' => "The date must be in the {$season->label()} season.",
        ], [
            'finance_category_id' => 'category',
            'finance_account_id' => 'account',
            'expected_on' => 'date',
        ]);
    }
}
