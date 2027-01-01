<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphTo;

/**
 * Money that came in, went out, or moved between two of a team's accounts (#299).
 *
 * An automatic transaction can be negative: a returned transfer undoes its expense or income,
 * so totals per type and category stay right by adding up the amounts.
 */
class FinanceTransaction extends Model
{
    public const TYPE_INCOME = 'income';

    public const TYPE_EXPENSE = 'expense';

    public const TYPE_MOVE = 'move';

    protected $fillable = [
        'type',
        'finance_account_id',
        'to_account_id',
        'finance_category_id',
        'description',
        'quantity',
        'unit_cost',
        'occurred_on',
        'consumable',
        'trust_request_id',
        'trust_transaction_id',
        'created_by_user_id',
    ];

    protected $casts = [
        'quantity' => 'integer',
        'unit_cost' => 'decimal:4',
        'amount' => 'decimal:2',
        'occurred_on' => 'date',
        'consumable' => 'boolean',
    ];

    protected static function booted(): void
    {
        static::saving(function (self $transaction) {
            // Automatic transactions bring their own amount: what the trust balance changed by.
            if (! $transaction->isAutomatic() || $transaction->amount === null) {
                $transaction->amount = Transfer::roundTotal($transaction->quantity * (float) $transaction->unit_cost);
            }
        });
    }

    public function location(): BelongsTo
    {
        return $this->belongsTo(Location::class);
    }

    public function financeAccount(): BelongsTo
    {
        return $this->belongsTo(FinanceAccount::class);
    }

    public function toAccount(): BelongsTo
    {
        return $this->belongsTo(FinanceAccount::class, 'to_account_id');
    }

    public function trustRequest(): BelongsTo
    {
        return $this->belongsTo(TrustBalanceAdjustmentRequest::class, 'trust_request_id');
    }

    public function trustTransaction(): BelongsTo
    {
        return $this->belongsTo(TrustRelationshipTransaction::class, 'trust_transaction_id');
    }

    /** The transfer line (TransferItem) or trust balance change an automatic transaction records. */
    public function source(): MorphTo
    {
        return $this->morphTo();
    }

    /** Recorded by TIMS rather than entered by hand. */
    public function isAutomatic(): bool
    {
        return $this->source_type !== null;
    }

    /** A move out of the REFINERY account, which also lowers the trust balance. */
    public function isRefineryMove(): bool
    {
        return $this->type === self::TYPE_MOVE && (bool) $this->financeAccount?->isRefinery();
    }

    /**
     * Where a move out of the REFINERY account stands: pending, approved or rejected. Null for
     * everything else, which counts straight away.
     */
    public function refineryStatus(): ?string
    {
        if (! $this->isRefineryMove()) {
            return null;
        }

        if ($this->trust_transaction_id !== null) {
            return 'approved';
        }

        return $this->trustRequest?->status === 'pending' ? 'pending' : 'rejected';
    }

    /**
     * Manual transactions can be changed in full. Automatic ones follow their source, and a
     * move out of the REFINERY account follows the trust balance.
     */
    public function isEditable(): bool
    {
        return ! $this->isAutomatic() && ! $this->isRefineryMove();
    }

    /**
     * A move The REFINERY is deciding on, or has approved, can't be deleted: the trust balance
     * would no longer match. One linked to an earlier balance change can, which only unlinks it.
     */
    public function isDeletable(): bool
    {
        return $this->isEditable()
            || ($this->isRefineryMove() && ($this->trust_request_id === null || $this->refineryStatus() === 'rejected'));
    }

    /**
     * Only transactions that have changed the balances: leaves out moves out of the REFINERY
     * account that are waiting for approval or were rejected.
     */
    public function scopeCounted(Builder $query): Builder
    {
        return $query->where(fn (Builder $q) => $q
            ->where('type', '!=', self::TYPE_MOVE)
            ->orWhereNotNull('trust_transaction_id')
            ->orWhereDoesntHave('financeAccount', fn (Builder $account) => $account->where('type', FinanceAccount::TYPE_REFINERY)));
    }
}
