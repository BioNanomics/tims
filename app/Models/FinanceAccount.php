<?php

namespace App\Models;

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
     * The team's trust relationship with The REFINERY, which this account mirrors.
     * Null for manual accounts, or when the relationship doesn't exist.
     */
    public function refineryRelationship(): ?TrustRelationship
    {
        $refineryId = Location::refineryId();

        if (! $this->isRefinery() || $refineryId === null) {
            return null;
        }

        return TrustRelationship::betweenLocations($this->location_id, $refineryId)->first();
    }

    /**
     * Current balance. The REFINERY account is always the trust relationship's balance from
     * the team's side and is never stored. A manual account is its opening balance until
     * transactions arrive (#299).
     */
    public function currentBalance(): float
    {
        if ($this->isRefinery()) {
            $relationship = $this->refineryRelationship();

            return $relationship ? $relationship->getBalanceForLocation($this->location_id) : 0.0;
        }

        return (float) $this->opening_balance;
    }
}
