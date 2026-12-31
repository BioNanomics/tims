<?php

namespace App\Models;

use App\Support\Season;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One of a team's money accounts: the built-in REFINERY account or one the team added
 * (FIRST, School, ...).
 */
class FinanceAccount extends Model
{
    public const TYPE_REFINERY = 'refinery';

    public const TYPE_MANUAL = 'manual';

    /** Reserved for the built-in account; a team can't use it for its own. */
    public const REFINERY_NAME = 'REFINERY';

    protected $fillable = [
        'location_id',
        'type',
        'name',
        'opening_balance',
        'opening_balance_season',
        'sort_order',
    ];

    protected $casts = [
        'opening_balance' => 'decimal:2',
        'opening_balance_season' => 'integer',
        'sort_order' => 'integer',
    ];

    public function location(): BelongsTo
    {
        return $this->belongsTo(Location::class);
    }

    public function isRefinery(): bool
    {
        return $this->type === self::TYPE_REFINERY;
    }

    /**
     * What the account held when the season started, before anything that happened on Aug 1. A
     * manual account stores it. The REFINERY account's is today's trust balance with every
     * change since then undone, so it's right even where the older history is incomplete.
     */
    public function startingBalance(Season $season): float
    {
        if (! $this->isRefinery()) {
            return (float) $this->opening_balance;
        }

        $relationship = $this->refineryRelationship();
        if (! $relationship) {
            return 0.0;
        }

        // Every amount is from the side of the location that made the change: credits and
        // transfer charges raise its balance, debits lower it. Audit rows change nothing.
        $changed = (float) $relationship->transactions()
            ->where('created_at', '>=', $season->start())
            ->whereIn('type', ['credit', 'transfer_charge', 'debit'])
            ->selectRaw("SUM(CASE WHEN type = 'debit' THEN -amount ELSE amount END * CASE WHEN performed_by_location_id = ? THEN 1 ELSE -1 END) as changed", [$this->location_id])
            ->value('changed');

        return round($relationship->getBalanceForLocation($this->location_id) - $changed, 2) + 0.0;
    }

    /**
     * The team's trust relationship with The REFINERY, which this account mirrors.
     * Null for manual accounts, or when the relationship doesn't exist. The active one wins
     * if there are two rows (one per direction); a revoked one still has its balance.
     */
    public function refineryRelationship(): ?TrustRelationship
    {
        $refineryId = Location::refineryId();

        if (! $this->isRefinery() || $refineryId === null) {
            return null;
        }

        $relationships = TrustRelationship::betweenLocations($this->location_id, $refineryId)->orderBy('id')->get();

        return $relationships->first(fn (TrustRelationship $r) => $r->isActive()) ?? $relationships->first();
    }

    /**
     * Current balance. The REFINERY account is always the trust relationship's balance from
     * the team's side and is never stored. A manual account is its opening balance plus or
     * minus its transactions.
     */
    public function currentBalance(): float
    {
        if ($this->isRefinery()) {
            $relationship = $this->refineryRelationship();

            // Adding 0.0 turns -0.0 (a zero balance read from the other side) into 0.0, so it
            // doesn't show as "-$0.00".
            return $relationship ? $relationship->getBalanceForLocation($this->location_id) + 0.0 : 0.0;
        }

        $counted = fn () => FinanceTransaction::where('location_id', $this->location_id)->counted();
        $out = $counted()->where('finance_account_id', $this->id);

        return round(
            (float) $this->opening_balance
            + (float) (clone $out)->where('type', FinanceTransaction::TYPE_INCOME)->sum('amount')
            - (float) $out->where('type', '!=', FinanceTransaction::TYPE_INCOME)->sum('amount')
            + (float) $counted()->where('to_account_id', $this->id)->sum('amount'),
            2
        ) + 0.0;
    }
}
