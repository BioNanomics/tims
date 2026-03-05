<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Builder;

class TrustBalanceAdjustmentRequest extends Model
{
    use HasFactory;

    protected $fillable = [
        'trust_relationship_id',
        'amount',
        'type',
        'description',
        'requested_by_user_id',
        'requested_by_location_id',
        'status',
        'responded_by_user_id',
        'responded_at',
    ];

    protected function casts(): array
    {
        return [
            'amount' => 'decimal:2',
            'responded_at' => 'datetime',
        ];
    }

    // Relationships
    public function trustRelationship(): BelongsTo
    {
        return $this->belongsTo(TrustRelationship::class);
    }

    public function requestedByUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'requested_by_user_id');
    }

    public function requestedByLocation(): BelongsTo
    {
        return $this->belongsTo(Location::class, 'requested_by_location_id');
    }

    public function respondedByUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'responded_by_user_id');
    }

    // Scopes
    public function scopePending(Builder $query): Builder
    {
        return $query->where('status', 'pending');
    }

    public function scopeApproved(Builder $query): Builder
    {
        return $query->where('status', 'approved');
    }

    public function scopeRejected(Builder $query): Builder
    {
        return $query->where('status', 'rejected');
    }

    /**
     * Get the counterparty location (the location that needs to approve this request).
     */
    public function getCounterpartyLocation(): ?Location
    {
        $relationship = $this->trustRelationship;

        if ($this->requested_by_location_id === $relationship->requester_location_id) {
            return $relationship->requestedLocation;
        } else {
            return $relationship->requesterLocation;
        }
    }

    /**
     * Approve this balance adjustment request.
     */
    public function approve(User $approver): void
    {
        if ($this->status !== 'pending') {
            throw new \Exception('This request has already been processed.');
        }

        // Perform the actual balance adjustment
        if ($this->type === 'credit') {
            $this->trustRelationship->credit(
                $this->amount,
                $approver,
                $this->requestedByLocation,
                $this->description . ' (Approved request #' . $this->id . ')'
            );
        } else {
            // A debit adjustment always reduces the absolute balance (what the creditor is owed).
            // The creditor is the requester when balance >= 0, or the requested when balance < 0.
            // Passing the creditor location to debit() ensures the balance always moves toward zero.
            $creditorLocation = $this->trustRelationship->balance >= 0
                ? $this->trustRelationship->requesterLocation
                : $this->trustRelationship->requestedLocation;

            $this->trustRelationship->debit(
                $this->amount,
                $approver,
                $creditorLocation,
                $this->description . ' (Approved request #' . $this->id . ')'
            );
        }

        // Update request status
        $this->update([
            'status' => 'approved',
            'responded_by_user_id' => $approver->id,
            'responded_at' => now(),
        ]);
    }

    /**
     * Reject this balance adjustment request.
     */
    public function reject(User $rejector): void
    {
        if ($this->status !== 'pending') {
            throw new \Exception('This request has already been processed.');
        }

        $this->update([
            'status' => 'rejected',
            'responded_by_user_id' => $rejector->id,
            'responded_at' => now(),
        ]);
    }

    /**
     * Check if this is a credit request.
     */
    public function isCredit(): bool
    {
        return $this->type === 'credit';
    }

    /**
     * Check if this is a debit request.
     */
    public function isDebit(): bool
    {
        return $this->type === 'debit';
    }
}
