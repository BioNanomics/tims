<?php

namespace App\Models;

use App\Services\TrustFinanceRecorder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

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
     * Adjustment type from the given location's side.
     *
     * Requests are typed from the requesting location's side, so they swap for the
     * location that approves them: approving a partner's credit lowers your balance.
     * This matches TrustRelationshipTransaction::typeForLocation() for the row it creates.
     */
    public function typeForLocation(int $locationId): string
    {
        if ($this->requested_by_location_id === $locationId) {
            return $this->type;
        }

        return $this->type === 'credit' ? 'debit' : 'credit';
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
     *
     * The request row is locked and re-read first, and the balance change and status update
     * commit together, so two approvals at the same moment (a double-click, or two admins)
     * apply the adjustment only once.
     */
    public function approve(User $approver): void
    {
        DB::transaction(function () use ($approver) {
            $request = $this->lockPending();

            $relationship = $request->trustRelationship()->first();
            if (! $relationship || ! $relationship->isActive()) {
                throw new \Exception('This trust relationship is no longer active, so its balance can\'t be changed.');
            }

            $description = $request->description . ' (Approved request #' . $request->id . ')';
            if ($request->type === 'credit') {
                $ledgerRow = $relationship->credit($request->amount, $approver, $request->requestedByLocation, $description);
            } else {
                $ledgerRow = $relationship->debit($request->amount, $approver, $request->requestedByLocation, $description);
            }

            // If a team asked for this to move money out of its REFINERY account (#299), the
            // move now counts, in the same database transaction as the balance change.
            FinanceTransaction::where('trust_request_id', $request->id)->update(['trust_transaction_id' => $ledgerRow->id]);

            app(TrustFinanceRecorder::class)->record($ledgerRow);

            $this->respond($request, 'approved', $approver);
        });
    }

    /**
     * Reject this balance adjustment request. Allowed even after the relationship is
     * revoked, so a request left pending can still be cleared.
     */
    public function reject(User $rejector): void
    {
        DB::transaction(function () use ($rejector) {
            $this->respond($this->lockPending(), 'rejected', $rejector);
        });
    }

    /**
     * Lock this request's row and re-read it, failing unless it is still pending.
     * Call inside a transaction.
     */
    private function lockPending(): self
    {
        $request = static::whereKey($this->getKey())->lockForUpdate()->first();
        if (! $request || $request->status !== 'pending') {
            throw new \Exception('This request has already been processed.');
        }

        return $request;
    }

    private function respond(self $request, string $status, User $responder): void
    {
        $request->update([
            'status' => $status,
            'responded_by_user_id' => $responder->id,
            'responded_at' => now(),
        ]);

        $this->setRawAttributes($request->getAttributes(), true);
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
