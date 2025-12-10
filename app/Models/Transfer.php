<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Transfer extends Model
{
    use HasFactory;

    protected $fillable = [
        'source_location_id',
        'destination_location_id',
        'transfer_type',
        'status',
        'quantity_requested',
        'quantity_approved',
        'requested_by_user_id',
        'approved_by_user_id',
        'expected_return_at',
        'actual_return_at',
        'trust_account_transaction_id',
        'notes',
    ];

    protected $casts = [
        'quantity_requested' => 'integer',
        'quantity_approved' => 'integer',
        'expected_return_at' => 'datetime',
        'actual_return_at' => 'datetime',
    ];

    /**
     * Get the source location.
     */
    public function sourceLocation(): BelongsTo
    {
        return $this->belongsTo(Location::class, 'source_location_id');
    }

    /**
     * Get the destination location.
     */
    public function destinationLocation(): BelongsTo
    {
        return $this->belongsTo(Location::class, 'destination_location_id');
    }

    /**
     * Get the user who requested the transfer.
     */
    public function requestedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'requested_by_user_id');
    }

    /**
     * Get the user who approved the transfer.
     */
    public function approvedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'approved_by_user_id');
    }

    /**
     * Get the trust account transaction.
     */
    public function trustAccountTransaction(): BelongsTo
    {
        return $this->belongsTo(TrustAccountTransaction::class);
    }

    /**
     * Get the transfer items.
     */
    public function transferItems(): HasMany
    {
        return $this->hasMany(TransferItem::class);
    }

    /**
     * Scope to get pending transfers.
     */
    public function scopePending(Builder $query): Builder
    {
        return $query->where('status', 'pending');
    }

    /**
     * Scope to get approved transfers.
     */
    public function scopeApproved(Builder $query): Builder
    {
        return $query->where('status', 'approved');
    }

    /**
     * Scope to get completed transfers.
     */
    public function scopeCompleted(Builder $query): Builder
    {
        return $query->where('status', 'completed');
    }

    /**
     * Scope to get transfers for a specific location (sent or received).
     */
    public function scopeForLocation(Builder $query, int $locationId): Builder
    {
        return $query->where(function ($q) use ($locationId) {
            $q->where('source_location_id', $locationId)
              ->orWhere('destination_location_id', $locationId);
        });
    }

    /**
     * Scope to get loans.
     */
    public function scopeLoans(Builder $query): Builder
    {
        return $query->where('transfer_type', 'loan');
    }

    /**
     * Scope to get overdue loans.
     */
    public function scopeOverdueLoans(Builder $query): Builder
    {
        return $query->where('transfer_type', 'loan')
            ->whereNull('actual_return_at')
            ->where('expected_return_at', '<', now());
    }

    /**
     * Check if transfer is pending.
     */
    public function isPending(): bool
    {
        return $this->status === 'pending';
    }

    /**
     * Check if transfer is approved.
     */
    public function isApproved(): bool
    {
        return $this->status === 'approved';
    }

    /**
     * Check if transfer is completed.
     */
    public function isCompleted(): bool
    {
        return $this->status === 'completed';
    }

    /**
     * Check if transfer is a loan.
     */
    public function isLoan(): bool
    {
        return $this->transfer_type === 'loan';
    }
}
