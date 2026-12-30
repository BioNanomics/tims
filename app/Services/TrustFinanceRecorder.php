<?php

namespace App\Services;

use App\Models\Category;
use App\Models\FinanceAccount;
use App\Models\FinanceCategory;
use App\Models\FinanceTransaction;
use App\Models\Item;
use App\Models\Location;
use App\Models\Transfer;
use App\Models\TransferItem;
use App\Models\TrustRelationshipTransaction;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

/**
 * Turns a team's trust activity with The REFINERY into finance transactions (#300).
 *
 * This is the only place that writes finance transactions for trust money. Everything that
 * changes a trust balance calls it, and its source decides what is recorded:
 *  - a transfer: one transaction per permanent line, linked to that transfer line;
 *  - a balance adjustment: one transaction, linked to the trust ledger row.
 *
 * Recording the same thing again updates it instead of adding a second one. The team's own
 * choice of category and durable/consumable is kept.
 *
 * Call inside the database transaction that changes the balance, so both are saved or neither.
 */
class TrustFinanceRecorder
{
    public function __construct(private FinanceService $finance) {}

    /** Record one trust ledger row. */
    public function record(TrustRelationshipTransaction $row): void
    {
        if ($row->transfer_id !== null) {
            if ($row->transfer) {
                $this->recordTransfer($row->transfer);
            }

            return;
        }

        $this->recordAdjustment($row);
    }

    /**
     * Record an approved transfer between a team and The REFINERY: an expense per line the team
     * receives, or an income per line it sends. Uncharged transfers are recorded as $0. An
     * accepted return (TransferService::acceptReturn()) records the same lines as negative
     * amounts, which undoes the original.
     *
     * Loans are skipped: they aren't charged, and the items come back.
     */
    public function recordTransfer(Transfer $transfer): void
    {
        $original = $transfer->isReturn() ? Transfer::find($transfer->return_of_transfer_id) : $transfer;
        $team = $original ? $this->teamDealingWithRefinery($original->source_location_id, $original->destination_location_id) : null;
        if (! $team) {
            return;
        }

        $charge = $transfer->trust_relationship_transaction_id
            ? TrustRelationshipTransaction::find($transfer->trust_relationship_transaction_id)
            : null;
        $account = $this->finance->refineryAccount($team, create: $charge !== null);
        if (! $account) {
            return; // Not connected to The REFINERY.
        }

        $isPermanent = fn (TransferItem $line) => ! $line->isLoan();
        $with = ['sourceItem.categories', 'destinationItem.categories'];
        $lines = $original->transferItems()->with($with)->orderBy('id')->get();
        // A return has one line for each of the original's lines, in the same order.
        $sources = $transfer->isReturn() ? $transfer->transferItems()->orderBy('id')->get() : $lines;
        $lines = $lines->filter($isPermanent)->values();
        $sources = $sources->filter($isPermanent)->values();

        $isSender = $team->id === $original->source_location_id;
        $sign = $transfer->isReturn() ? -1 : 1;
        $date = $charge?->created_at ?? collect([$transfer->sender_approved_at, $transfer->receiver_approved_at])->filter()->max() ?? now();
        $amounts = $this->splitCharge($lines, (int) round((float) ($charge?->amount ?? 0) * 100));
        // The unit price paid is each line's own, unless the total was changed by hand.
        $atListPrice = $charge && abs((float) $charge->amount - Transfer::roundTotal((float) $lines->sum(fn (TransferItem $line) => $line->chargeableValue()))) < 0.005;

        foreach ($lines as $index => $line) {
            $source = $sources->get($index);
            if (! $source) {
                continue;
            }

            $quantity = $line->effective_quantity;
            $amount = $amounts[$index] / 100;
            $unitCost = $atListPrice ? $line->chargeableUnitPrice() : round($amount / max($quantity, 1), 4);
            $name = $line->source_item_name ?? $line->sourceItem?->name ?? 'Deleted item';

            $transaction = $this->forSource($team, $source);
            $this->sort($transaction, $team, $line, $isSender, $transfer->isReturn());
            $this->save($transaction, $account, $date, [
                'type' => $isSender ? FinanceTransaction::TYPE_INCOME : FinanceTransaction::TYPE_EXPENSE,
                'description' => Str::limit(($transfer->isReturn() ? 'Returned: ' : '').$name, 250),
                'quantity' => $quantity,
                'unit_cost' => $sign * $unitCost,
            ], $sign * $amount);
        }
    }

    /** Funding is income, and anything else that lowers the balance is an expense. */
    private function recordAdjustment(TrustRelationshipTransaction $row): void
    {
        $relationship = $row->trustRelationship;
        $team = $relationship ? $this->teamDealingWithRefinery($relationship->requester_location_id, $relationship->requested_location_id) : null;

        if (! $team || ! ($row->isCredit() || $row->isDebit())) {
            return;
        }

        // Money moved to one of the team's own accounts (#299) isn't spent, and is already recorded.
        if (FinanceTransaction::where('trust_transaction_id', $row->id)->exists()) {
            return;
        }

        $transaction = $this->forSource($team, $row);
        $transaction->finance_category_id ??= $this->finance->financeCategoryFor($team, null)?->id;
        $this->save($transaction, $this->finance->refineryAccount($team, create: true), $row->created_at, [
            'type' => $row->typeForLocation($team->id) === 'credit' ? FinanceTransaction::TYPE_INCOME : FinanceTransaction::TYPE_EXPENSE,
            'description' => Str::limit($row->description, 250),
            'quantity' => 1,
            'unit_cost' => $row->amount,
        ], (float) $row->amount);
    }

    /** The team on the other side when one of the two locations is The REFINERY, else null. */
    private function teamDealingWithRefinery(?int $oneId, ?int $otherId): ?Location
    {
        $refineryId = Location::refineryId();
        if ($refineryId === null || ! in_array($refineryId, [$oneId, $otherId], true) || $oneId === $otherId) {
            return null;
        }

        return Location::find($oneId === $refineryId ? $otherId : $oneId);
    }

    private function forSource(Location $team, TransferItem|TrustRelationshipTransaction $source): FinanceTransaction
    {
        $existing = $team->financeTransactions()->whereMorphedTo('source', $source)->first();
        if ($existing) {
            return $existing;
        }

        $transaction = $team->financeTransactions()->make();
        $transaction->source()->associate($source);

        return $transaction;
    }

    private function save(FinanceTransaction $transaction, FinanceAccount $account, CarbonInterface $date, array $values, float $amount): void
    {
        $transaction->fill($values + ['finance_account_id' => $account->id, 'occurred_on' => $date->toDateString()]);
        $transaction->amount = $amount;
        $transaction->save();
    }

    /**
     * Set the category and durable/consumable. When a received line gets its item in the team's
     * inventory, that item decides, unless the team already changed what was recorded.
     */
    private function sort(FinanceTransaction $transaction, Location $team, TransferItem $line, bool $isSender, bool $isReturn): void
    {
        if ($isReturn) {
            if ($transaction->exists) {
                return;
            }
            // Undo it in the category it was recorded in, so that category's total is right.
            $original = $team->financeTransactions()->whereMorphedTo('source', $line)->first();
            if ($original) {
                $transaction->finance_category_id = $original->finance_category_id;
                $transaction->consumable = $original->consumable;

                return;
            }
        }

        $sent = $line->sourceItem;
        $first = [
            'finance_category_id' => ($isSender ? $this->categoryOfItem($team, $sent) : $this->categoryOfReceived($team, $sent))?->id,
            'consumable' => $sent ? $sent->consumable : true,
        ];

        $received = $isSender ? null : $line->destinationItem;
        $final = $received?->location_id === $team->id
            ? ['finance_category_id' => $this->categoryOfItem($team, $received)?->id, 'consumable' => $received->consumable]
            : $first;

        foreach ($final as $field => $value) {
            if (! $transaction->exists || $transaction->{$field} === $first[$field]) {
                $transaction->{$field} = $value;
            }
        }
    }

    private function categoryOfItem(Location $team, ?Item $item): ?FinanceCategory
    {
        return $this->firstMapped($team, $item ? $item->categories->sortBy('id') : collect());
    }

    /** Before the team has its own item: the team's item categories named like the sender's. */
    private function categoryOfReceived(Location $team, ?Item $sent): ?FinanceCategory
    {
        return $this->firstMapped($team, $sent ? Category::matchingAt($team->id, $sent->categories->sortBy('id')) : collect());
    }

    /** @param  Collection<int, Category>  $categories */
    private function firstMapped(Location $team, Collection $categories): ?FinanceCategory
    {
        $found = $categories->map(fn (Category $category) => $this->finance->financeCategoryFor($team, $category))->filter();

        return $found->first(fn (FinanceCategory $category) => ! $category->is_fallback)
            ?? $this->finance->financeCategoryFor($team, null);
    }

    /**
     * Split a charge over its lines by value, in cents that add up to exactly the charge, so
     * rounding or a price agreed by hand can't make the account differ from the trust balance.
     *
     * @param  Collection<int, TransferItem>  $lines
     * @return array<int, int>
     */
    private function splitCharge(Collection $lines, int $cents): array
    {
        $weights = $lines->map(fn (TransferItem $line) => $line->chargeableValue());
        if ($weights->sum() <= 0) {
            $weights = $lines->map(fn (TransferItem $line) => max($line->effective_quantity, 1)); // Unpriced items.
        }
        $total = $weights->sum();

        $shares = $weights->map(fn (float|int $weight) => round($cents * $weight / $total, 6));
        $split = $shares->map(fn (float $share) => (int) floor($share))->all();
        $left = $cents - array_sum($split);
        foreach ($shares->map(fn (float $share) => $share - floor($share))->sortDesc()->keys()->take($left) as $index) {
            $split[$index]++;
        }

        return $split;
    }
}
