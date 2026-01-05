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
     * Get the user who performed this transaction.
     */
    public function performedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'performed_by_user_id');
    }

    /**
     * Get the location that initiated this transaction.
     */
    public function performedByLocation(): BelongsTo
    {
        return $this->belongsTo(Location::class, 'performed_by_location_id');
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
