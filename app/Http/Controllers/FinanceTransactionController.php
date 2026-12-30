<?php

namespace App\Http\Controllers;

use App\Models\FinanceAccount;
use App\Models\FinanceTransaction;
use App\Models\Location;
use App\Models\TransferItem;
use App\Models\TrustRelationshipTransaction;
use App\Services\FinanceService;
use App\Services\FinanceTransactionService;
use App\Support\Season;
use Carbon\CarbonImmutable;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/**
 * A team's money in, out, and between its accounts (#299). Members can view it; inventory
 * managers and admins can edit it.
 */
class FinanceTransactionController extends Controller
{
    private const PER_PAGE = 50;

    public function __construct(private FinanceService $finance, private FinanceTransactionService $transactions) {}

    public function index(Request $request, Location $location): Response|RedirectResponse
    {
        Gate::authorize('viewFinances', $location);

        $this->finance->ensureSetup($location);

        $filters = $request->validate([
            'account' => ['nullable', 'integer'],
            'category' => ['nullable', 'integer'],
            'source' => ['nullable', Rule::in(['manual', 'automatic'])],
        ]);
        $season = Season::current();
        $canManage = Gate::allows('manageFinances', $location);
        $canViewTransfers = Gate::allows('viewTransfers', $location);
        $canViewTrust = Gate::allows('viewTrustRelationships', $location);

        $accounts = $location->financeAccounts()->get()->sortBy(fn (FinanceAccount $account) => $account->isRefinery() ? 0 : 1)->values();
        $refinery = $accounts->first(fn (FinanceAccount $account) => $account->isRefinery());

        $transactions = $location->financeTransactions()
            ->with(['financeAccount', 'trustRequest', 'source'])
            ->whereBetween('occurred_on', [$season->start()->toDateString(), $season->end()->toDateString()])
            ->when($filters['account'] ?? null, fn ($query, $id) => $query->where(
                fn ($q) => $q->where('finance_account_id', $id)->orWhere('to_account_id', $id)
            ))
            ->when($filters['category'] ?? null, fn ($query, $id) => $query->where('finance_category_id', $id))
            ->when($filters['source'] ?? null, fn ($query, $source) => $source === 'manual'
                ? $query->whereNull('source_type')
                : $query->whereNotNull('source_type'))
            ->orderByDesc('occurred_on')->orderByDesc('id')
            ->paginate(self::PER_PAGE)
            ->withQueryString()
            ->through(fn (FinanceTransaction $transaction) => [
                'id' => $transaction->id,
                'type' => $transaction->type,
                'description' => $transaction->description,
                'finance_account_id' => $transaction->finance_account_id,
                'to_account_id' => $transaction->to_account_id,
                'finance_category_id' => $transaction->finance_category_id,
                'quantity' => $transaction->quantity,
                'unit_cost' => $transaction->unit_cost,
                'amount' => (float) $transaction->amount,
                'occurred_on' => $transaction->occurred_on->toDateString(),
                'consumable' => $transaction->consumable,
                'automatic' => $transaction->isAutomatic(),
                'source' => match (true) {
                    $canViewTransfers && $transaction->source instanceof TransferItem => [
                        'label' => "Transfer #{$transaction->source->transfer_id}",
                        'url' => route('locations.transfers.show', [$location, $transaction->source->transfer_id]),
                    ],
                    $canViewTrust && $transaction->source instanceof TrustRelationshipTransaction => [
                        'label' => 'Trust balance change',
                        'url' => route('locations.trust-relationships.show', [$location, $transaction->source->trust_relationship_id]),
                    ],
                    default => null,
                },
                'refinery_status' => $transaction->refineryStatus(),
                'editable' => $transaction->isEditable(),
                'deletable' => $transaction->isDeletable(),
            ]);

        // Removing the last row on a page would otherwise show an empty list with no page links.
        if ($transactions->currentPage() > $transactions->lastPage()) {
            $request->session()->reflash();

            return redirect()->to($transactions->url($transactions->lastPage()));
        }

        return Inertia::render('Locations/Finances/Transactions', [
            'location' => $location->only(['id', 'name']),
            'season' => $season->toArray(),
            'accounts' => $accounts->map(fn (FinanceAccount $account) => $account->only(['id', 'name', 'type']) + ['balance' => $account->currentBalance()]),
            'categories' => $location->financeCategories()->get(['id', 'name']),
            'transactions' => $transactions,
            'filters' => [
                'account' => isset($filters['account']) ? (int) $filters['account'] : null,
                'category' => isset($filters['category']) ? (int) $filters['category'] : null,
                'source' => $filters['source'] ?? null,
            ],
            'refineryDebits' => $canManage && $refinery
                ? $this->transactions->unlinkedRefineryDebits($location, $refinery)->map(fn (TrustRelationshipTransaction $row) => [
                    'id' => $row->id,
                    'amount' => (float) $row->amount,
                    'date' => $row->created_at->toDateString(),
                    'description' => $row->description,
                ])
                : [],
            'can' => [
                'manageFinances' => $canManage,
                'requestRefineryMove' => Gate::allows('manageTrustRelationshipSettings', $location),
            ],
        ]);
    }

    public function store(Request $request, Location $location): RedirectResponse
    {
        Gate::authorize('manageFinances', $location);

        return DB::transaction(function () use ($request, $location) {
            $data = $this->validated($request, $location, Season::current());
            $from = $location->financeAccounts()->findOrFail($data['finance_account_id']);

            if (! $from->isRefinery()) {
                $location->financeTransactions()->create($data + ['created_by_user_id' => $request->user()->id]);

                return back()->with('success', $data['type'] === FinanceTransaction::TYPE_MOVE ? 'Move added.' : 'Transaction added.');
            }

            $to = $location->financeAccounts()->findOrFail($data['to_account_id']);

            if ($debitId = $request->integer('trust_transaction_id')) {
                $this->transactions->linkRefineryMove($location, $from, $to, $request->user(), $data, $debitId);

                return back()->with('success', 'Move added. Your trust balance was already lowered, so it stays the same.');
            }

            // The same rule as asking for a trust balance change on the trust page.
            if (Gate::denies('manageTrustRelationshipSettings', $location)) {
                throw ValidationException::withMessages(['finance_account_id' => 'Only a team admin can ask The REFINERY to approve a move out of this account.']);
            }

            $this->transactions->requestRefineryMove($location, $from, $to, $request->user(), $data);

            return back()->with('success', 'Sent to The REFINERY. Both balances change once they approve the move.');
        });
    }

    public function update(Request $request, Location $location, FinanceTransaction $transaction): RedirectResponse
    {
        Gate::authorize('manageFinances', $location);
        abort_unless($transaction->location_id === $location->id, 404);

        // Automatic transactions follow their source; only how they're sorted can change.
        if ($transaction->isAutomatic()) {
            if ($transaction->type === FinanceTransaction::TYPE_MOVE) {
                return back()->with('error', "This move can't be edited.");
            }

            $transaction->update($request->validate([
                'finance_category_id' => ['required', 'integer', Rule::exists('finance_categories', 'id')->where('location_id', $location->id)],
                'consumable' => ['required', 'boolean'],
            ], [], ['finance_category_id' => 'category']));

            return back()->with('success', 'Transaction updated.');
        }

        if (! $transaction->isEditable()) {
            return back()->with('error', "A move out of the REFINERY account can't be edited.");
        }

        return DB::transaction(function () use ($request, $location, $transaction) {
            $data = $this->validated($request, $location, Season::forDate($transaction->occurred_on));

            if ($location->financeAccounts()->findOrFail($data['finance_account_id'])->isRefinery()) {
                throw ValidationException::withMessages(['finance_account_id' => 'To move money out of the REFINERY account, add a new move.']);
            }

            $transaction->update($data);

            return back()->with('success', 'Transaction updated.');
        });
    }

    public function destroy(Location $location, FinanceTransaction $transaction): RedirectResponse
    {
        Gate::authorize('manageFinances', $location);
        abort_unless($transaction->location_id === $location->id, 404);

        if (! $transaction->isDeletable()) {
            return back()->with('error', $transaction->isAutomatic()
                ? "TIMS recorded this transaction, so it can't be removed."
                : "A move sent to The REFINERY can't be removed.");
        }

        $this->transactions->remove($transaction);

        return back()->with('success', 'Transaction removed.');
    }

    /**
     * Must run inside a transaction: the accounts are locked, so none can be removed before the
     * new row is saved.
     *
     * @return array<string, mixed>
     */
    private function validated(Request $request, Location $location, Season $season): array
    {
        $accounts = $location->financeAccounts()->lockForUpdate()->get();
        $manual = $accounts->reject(fn (FinanceAccount $account) => $account->isRefinery())->pluck('id');
        $isMove = $request->input('type') === FinanceTransaction::TYPE_MOVE;
        $latest = CarbonImmutable::now()->min($season->end())->toDateString();

        $data = $request->validate([
            'type' => ['required', Rule::in([FinanceTransaction::TYPE_INCOME, FinanceTransaction::TYPE_EXPENSE, FinanceTransaction::TYPE_MOVE])],
            'description' => ['required', 'string', 'max:255'],
            // Income and expenses would make the REFINERY account differ from the trust balance.
            'finance_account_id' => ['required', 'integer', Rule::in($isMove ? $accounts->pluck('id') : $manual)],
            'to_account_id' => $isMove ? ['required', 'integer', 'different:finance_account_id', Rule::in($manual)] : ['exclude'],
            'finance_category_id' => $isMove ? ['exclude'] : ['required', 'integer', Rule::exists('finance_categories', 'id')->where('location_id', $location->id)],
            'quantity' => $isMove ? ['exclude'] : ['required', 'integer', 'between:1,100000'],
            'unit_cost' => $isMove
                ? ['required', 'numeric', 'decimal:0,2', 'between:0.01,9999999.99']
                : ['required', 'numeric', 'decimal:0,4', 'between:0,9999999.9999'],
            'occurred_on' => ['required', 'date_format:Y-m-d', 'after_or_equal:'.$season->start()->toDateString(), 'before_or_equal:'.$latest],
            'consumable' => $isMove ? ['exclude'] : ['required', 'boolean'],
        ], [
            'finance_account_id.in' => $isMove
                ? 'Choose one of your team\'s accounts.'
                : "Income and expenses can't be added to the REFINERY account. Choose one of your team's own accounts.",
            'to_account_id.in' => "Choose one of your team's own accounts. Money can't be moved into the REFINERY account.",
            'to_account_id.different' => 'Choose two different accounts.',
            'occurred_on.after_or_equal' => "The date must be in the {$season->label()} season.",
            'occurred_on.before_or_equal' => "The date can't be in the future. Plan it in the budget instead.",
        ], [
            'finance_account_id' => 'account',
            'to_account_id' => 'account',
            'finance_category_id' => 'category',
            'unit_cost' => $isMove ? 'amount' : 'unit cost',
            'occurred_on' => 'date',
        ]);

        // Set the fields the type doesn't use, so changing a transaction's type clears them.
        return $data + ($isMove
            ? ['finance_category_id' => null, 'quantity' => 1, 'consumable' => true]
            : ['to_account_id' => null]);
    }
}
