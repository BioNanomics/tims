<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class TrustRelationshipTransaction extends Model
{
    use HasFactory;

    /**
     * Disable updated_at timestamp (we only track created_at).
     */
    const UPDATED_AT = null;

    /**
     * The attributes that are mass assignable.
     */
    protected $fillable = [
        'trust_relationship_id',
        'amount',
        'type',
        'balance_after',
        'description',
        'transfer_id',
        'performed_by_user_id',
        'performed_by_location_id',
    ];

    /**
     * The attributes that should be cast.
     */
    protected $casts = [
        'amount' => 'decimal:2',
        'balance_after' => 'decimal:2',
        'created_at' => 'datetime',
    ];

    /**
     * Get the trust relationship this transaction belongs to.
     */
    public function trustRelationship(): BelongsTo
    {
        return $this->belongsTo(TrustRelationship::class);
    }

    /**
     * Get the transfer associated with this transaction (if any).
     */
    public function transfer(): BelongsTo
    {
        return $this->belongsTo(Transfer::class);
    }

    /**
     * Get the user who performed this transaction (kept after the user is soft-deleted).
     */
    public function performedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'performed_by_user_id')->withTrashed();
    }

    /**
     * Get the location that initiated this transaction (kept after it is soft-deleted).
     */
    public function performedByLocation(): BelongsTo
    {
        return $this->belongsTo(Location::class, 'performed_by_location_id')->withTrashed();
    }

    /**
     * Balance after this transaction, from the given location's side.
     */
    public function balanceAfterForLocation(TrustRelationship $relationship, int $locationId): float
    {
        return $relationship->balanceSignForLocation($locationId) * (float) $this->balance_after;
    }

    /**
     * Transaction type from the given location's side.
     *
     * credit/debit are recorded from the performing location's side, so they swap for
     * the other location (a credit added by the partner lowers this location's balance).
     */
    public function typeForLocation(int $locationId): string
    {
        if ($this->performed_by_location_id === $locationId || ! ($this->isCredit() || $this->isDebit())) {
            return $this->type;
        }

        return $this->isCredit() ? 'debit' : 'credit';
    }

    /**
     * Shape this row for the trust relationship history page, as seen by $locationId.
     * Only rendered fields are included: the partner location sees these rows.
     *
     * @return array<string, mixed>
     */
    public function toHistoryArray(TrustRelationship $relationship, int $locationId): array
    {
        return [
            'id' => $this->id,
            'amount' => $this->amount,
            'type' => $this->typeForLocation($locationId),
            'description' => $this->description,
            'balance_after' => number_format($this->balanceAfterForLocation($relationship, $locationId), 2, '.', ''),
            'created_at' => $this->created_at?->toIso8601String(),
            'performed_by' => $this->performedBy ? [
                'id' => $this->performedBy->id,
                'name' => $this->performedBy->name,
            ] : null,
            'performed_by_location' => $this->performedByLocation ? [
                'id' => $this->performedByLocation->id,
                'name' => $this->performedByLocation->name,
            ] : null,
            'transfer' => $this->transfer_id ? ['id' => $this->transfer_id] : null,
        ];
    }

    /**
     * Check if this is a credit transaction.
     */
    public function isCredit(): bool
    {
        return $this->type === 'credit';
    }

    /**
     * Check if this is a debit transaction.
     */
    public function isDebit(): bool
    {
        return $this->type === 'debit';
    }

    /**
     * Check if this is a transfer charge.
     */
    public function isTransferCharge(): bool
    {
        return $this->type === 'transfer_charge';
    }

    /**
     * Check if this is an audit entry.
     */
    public function isAudit(): bool
    {
        return $this->type === 'audit';
    }
}
