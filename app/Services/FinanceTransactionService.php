<?php

namespace App\Services;

use App\Models\FinanceAccount;
use App\Models\FinanceTransaction;
use App\Models\Location;
use App\Models\TrustBalanceAdjustmentRequest;
use App\Models\TrustRelationshipTransaction;
use App\Models\User;
use App\Notifications\TrustBalanceAdjustmentRequestNotification;
use App\Support\Season;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Money moved out of the REFINERY account (#299). That account always equals the team's trust
 * balance, so each of these moves is tied to the trust ledger row that lowered the balance.
 */
class FinanceTransactionService
{
    public function __construct(private TrustFinanceRecorder $recorder) {}

    /**
     * Ask The REFINERY to approve a move to one of the team's own accounts. It uses a normal
     * trust balance adjustment request; neither balance changes until that is approved.
     */
    public function requestRefineryMove(Location $location, FinanceAccount $refinery, FinanceAccount $to, User $user, array $data): FinanceTransaction
    {
        $relationship = $refinery->refineryRelationship();
        if (! $relationship?->isActive()) {
            throw ValidationException::withMessages(['finance_account_id' => "Your team isn't connected to The REFINERY, so money can't be moved out of this account."]);
        }

        [$transaction, $request] = DB::transaction(function () use ($location, $refinery, $to, $user, $data, $relationship) {
            $request = TrustBalanceAdjustmentRequest::create([
                'trust_relationship_id' => $relationship->id,
                'amount' => $data['unit_cost'],
                'type' => 'debit',
                'description' => Str::limit("Move to {$to->name}: {$data['description']}", 490),
                'requested_by_user_id' => $user->id,
                'requested_by_location_id' => $location->id,
                'status' => 'pending',
            ]);

            return [$this->createRefineryMove($location, $refinery, $to, $user, $data + ['trust_request_id' => $request->id]), $request];
        });

        DB::afterCommit(fn () => NotificationService::notifyLocationManagers($request->getCounterpartyLocation(), new TrustBalanceAdjustmentRequestNotification($request)));

        return $transaction;
    }

    /**
     * Record a move whose trust balance change already happened. The amount and date come from
     * that ledger row, and the trust balance isn't touched again.
     */
    public function linkRefineryMove(Location $location, FinanceAccount $refinery, FinanceAccount $to, User $user, array $data, int $trustTransactionId): FinanceTransaction
    {
        $debit = $this->unlinkedRefineryDebits($location, $refinery)->firstWhere('id', $trustTransactionId);
        $taken = ValidationException::withMessages(['trust_transaction_id' => "This balance change isn't available. It may already be recorded as a move."]);

        if (! $debit) {
            throw $taken;
        }

        try {
            return DB::transaction(function () use ($location, $refinery, $to, $user, $data, $debit) {
                // It was recorded as an expense when the balance changed; the move replaces that.
                $location->financeTransactions()->whereMorphedTo('source', $debit)->delete();

                return $this->createRefineryMove($location, $refinery, $to, $user, [
                    'description' => $data['description'],
                    'unit_cost' => $debit->amount,
                    'occurred_on' => $debit->created_at->toDateString(),
                    'trust_transaction_id' => $debit->id,
                ]);
            });
        } catch (UniqueConstraintViolationException) {
            throw $taken; // Someone else linked it at the same moment.
        }
    }

    /**
     * Remove a transaction. If it was a move linked to an earlier trust balance change, that
     * change is recorded as an expense again, because the REFINERY account still paid it.
     */
    public function remove(FinanceTransaction $transaction): void
    {
        DB::transaction(function () use ($transaction) {
            $ledgerRow = $transaction->trustTransaction;
            $transaction->delete();

            if ($ledgerRow) {
                $this->recorder->record($ledgerRow);
            }
        });
    }

    /**
     * This season's changes that lowered the team's trust balance with The REFINERY, other than
     * transfer charges, and that aren't recorded as a move yet.
     *
     * @return Collection<int, TrustRelationshipTransaction>
     */
    public function unlinkedRefineryDebits(Location $location, FinanceAccount $refinery): Collection
    {
        $relationship = $refinery->refineryRelationship();
        if (! $relationship) {
            return collect();
        }

        $season = Season::current();

        return TrustRelationshipTransaction::where('trust_relationship_id', $relationship->id)
            ->whereIn('type', ['credit', 'debit'])
            ->whereNull('transfer_id')
            ->whereBetween('created_at', [$season->start(), $season->end()])
            ->whereNotIn('id', FinanceTransaction::whereNotNull('trust_transaction_id')->select('trust_transaction_id'))
            ->latest('id')
            ->get()
            ->filter(fn (TrustRelationshipTransaction $row) => $row->typeForLocation($location->id) === 'debit')
            ->values();
    }

    private function createRefineryMove(Location $location, FinanceAccount $refinery, FinanceAccount $to, User $user, array $data): FinanceTransaction
    {
        return $location->financeTransactions()->create([
            'type' => FinanceTransaction::TYPE_MOVE,
            'finance_account_id' => $refinery->id,
            'to_account_id' => $to->id,
            'quantity' => 1,
            'created_by_user_id' => $user->id,
        ] + $data);
    }
}
