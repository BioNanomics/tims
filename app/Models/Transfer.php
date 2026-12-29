<?php

namespace App\Models;

use App\Models\Traits\GeneratesTokens;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\DB;

class Transfer extends Model
{
    use HasFactory, GeneratesTokens;

    protected $fillable = [
        'source_location_id',
        'destination_location_id',
        'status',
        'quantity_requested',
        'quantity_approved',
        'requested_by_user_id',
        'approved_by_user_id',
        'trust_relationship_transaction_id',
        'charge_applied',
        'charge_amount',
        'notes',
        'return_of_transfer_id',
        // Dual approval fields
        'is_trusted_transfer',
        'sender_approved_at',
        'sender_approved_by_user_id',
        'receiver_approved_at',
        'receiver_approved_by_user_id',
        'join_token',
        'join_token_expires_at',
        'completed_at',
        // Receipt configuration fields
        'completion_option',
        'merge_with_item_id',
        'destination_storage_location_id',
        'new_item_name',
        'new_item_sku',
        'new_item_price',
        'new_item_notes',
        'receipt_configured_at',
        'receipt_configured_by_user_id',
        // Price override fields
        'calculated_charge_amount',
        'override_charge_amount',
        'price_overridden',
        'price_overridden_by_user_id',
        'price_overridden_at',
        'price_override_approved',
        'price_override_approved_by_user_id',
        'price_override_approved_at',
        'awaiting_price_override_approval',
    ];

    protected $casts = [
        'quantity_requested' => 'integer',
        'quantity_approved' => 'integer',
        'is_trusted_transfer' => 'boolean',
        'sender_approved_at' => 'datetime',
        'receiver_approved_at' => 'datetime',
        'join_token_expires_at' => 'datetime',
        'completed_at' => 'datetime',
        'receipt_configured_at' => 'datetime',
        'new_item_price' => 'decimal:4',
        'charge_applied' => 'boolean',
        'charge_amount' => 'decimal:2',
        // Price override casts
        'calculated_charge_amount' => 'decimal:2',
        'override_charge_amount' => 'decimal:2',
        'price_overridden' => 'boolean',
        'price_overridden_at' => 'datetime',
        'price_override_approved' => 'boolean',
        'price_override_approved_at' => 'datetime',
        'awaiting_price_override_approval' => 'boolean',
    ];

    protected $appends = [
        'effective_transfer_type',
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
     * Get the user who approved as sender.
     */
    public function senderApprovedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'sender_approved_by_user_id');
    }

    /**
     * Get the user who approved as receiver.
     */
    public function receiverApprovedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'receiver_approved_by_user_id');
    }

    /**
     * The approved transfer this one sends back, when it's a return transfer (#231).
     */
    public function returnOf(): BelongsTo
    {
        return $this->belongsTo(Transfer::class, 'return_of_transfer_id');
    }

    /**
     * Return transfers created by cancelling this transfer after it was approved.
     */
    public function returnTransfers(): HasMany
    {
        return $this->hasMany(Transfer::class, 'return_of_transfer_id');
    }

    /**
     * Whether this transfer sends the items of another, cancelled transfer back.
     */
    public function isReturn(): bool
    {
        return $this->return_of_transfer_id !== null;
    }

    /**
     * The return transfer still waiting for the original sender to accept or reject it.
     */
    public function pendingReturn(): ?Transfer
    {
        return $this->returnTransfers()->where('status', 'pending')->first();
    }

    /**
     * Get the trust relationship transaction.
     */
    public function trustRelationshipTransaction(): BelongsTo
    {
        return $this->belongsTo(TrustRelationshipTransaction::class);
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
     * Scope to get loans (transfers with at least one loan item).
     */
    public function scopeLoans(Builder $query): Builder
    {
        return $query->whereHas('transferItems', function ($q) {
            $q->where('transfer_type', 'loan');
        });
    }

    /**
     * Scope to get overdue loans (transfers with at least one overdue loan item).
     */
    public function scopeOverdueLoans(Builder $query): Builder
    {
        return $query->whereHas('transferItems', function ($q) {
            $q->where('transfer_type', 'loan')
                ->whereNull('actual_return_at')
                ->where('expected_return_at', '<', now());
        });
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
     * Check if transfer has any loan items.
     */
    public function isLoan(): bool
    {
        return $this->hasLoanItems();
    }

    /**
     * Check if this is an ad-hoc (non-trusted) transfer.
     */
    public function isAdHoc(): bool
    {
        return !$this->is_trusted_transfer;
    }

    /**
     * Check if the join token is still valid.
     */
    public function isJoinTokenValid(): bool
    {
        if (!$this->join_token || !$this->join_token_expires_at) {
            return false;
        }

        return $this->join_token_expires_at->isFuture();
    }

    /**
     * Backward compatibility alias for isPairingCodeValid.
     */
    public function isPairingCodeValid(): bool
    {
        return $this->isJoinTokenValid();
    }

    /**
     * Check if sender has approved the transfer.
     */
    public function isSenderApproved(): bool
    {
        return $this->sender_approved_at !== null;
    }

    /**
     * Check if receiver has approved the transfer.
     */
    public function isReceiverApproved(): bool
    {
        return $this->receiver_approved_at !== null;
    }

    /**
     * Check if both parties have approved (for ad-hoc transfers).
     */
    public function isBothPartiesApproved(): bool
    {
        return $this->isSenderApproved() && $this->isReceiverApproved();
    }

    /**
     * Check if the transfer is waiting for the other party to join via join token.
     */
    public function isAwaitingPairing(): bool
    {
        return $this->isAdHoc() && $this->status === 'pending' && !$this->receiver_approved_at && $this->isJoinTokenValid();
    }

    /**
     * Generate a new join token (64-character hex string).
     * Delegates to the GeneratesTokens trait.
     */
    public static function generateJoinToken(): string
    {
        return static::generateToken();
    }

    /**
     * Backward compatibility alias for generateJoinToken.
     */
    public static function generatePairingCode(): string
    {
        return self::generateJoinToken();
    }

    /**
     * Get the join URL for this transfer.
     */
    public function getJoinUrl(): ?string
    {
        if (!$this->join_token) {
            return null;
        }

        return url('/transfers/join/' . $this->join_token);
    }

    /**
     * Scope to find transfer by join token.
     */
    public function scopeByJoinToken(Builder $query, string $token): Builder
    {
        return $query->where('join_token', $token)
            ->where('join_token_expires_at', '>', now());
    }

    /**
     * Backward compatibility alias for scopeByJoinToken.
     */
    public function scopeByPairingCode(Builder $query, string $code): Builder
    {
        return $query->byJoinToken($code);
    }

    /**
     * Check if receipt has been pre-configured.
     * For multi-item transfers, checks if ALL items have receipt configuration.
     * Falls back to transfer-level config for backward compatibility.
     */
    public function hasReceiptConfiguration(): bool
    {
        // First check transfer-level (legacy)
        if (!is_null($this->completion_option)) {
            return true;
        }

        // Check per-item configuration
        $items = $this->transferItems;
        if ($items->isEmpty()) {
            return false;
        }

        return $items->every(fn ($item) => $item->hasReceiptConfiguration());
    }

    /**
     * Check if any items have receipt configuration.
     */
    public function hasAnyReceiptConfiguration(): bool
    {
        if (!is_null($this->completion_option)) {
            return true;
        }

        return $this->transferItems->contains(fn ($item) => $item->hasReceiptConfiguration());
    }

    /**
     * Get items that still need receipt configuration.
     */
    public function getItemsNeedingReceiptConfiguration()
    {
        return $this->transferItems->filter(fn ($item) => !$item->hasReceiptConfiguration());
    }

    /**
     * Check if this transfer can be auto-completed with pre-configured receipt settings.
     */
    public function canAutoComplete(): bool
    {
        return $this->hasReceiptConfiguration()
            && $this->status === 'approved'
            && $this->sender_approved_at
            && $this->receiver_approved_at;
    }

    /**
     * Get total quantity requested across all items.
     */
    public function getTotalQuantityRequestedAttribute(): int
    {
        // For backward compatibility, check transfer-level first
        if ($this->quantity_requested > 0) {
            return $this->quantity_requested;
        }

        return $this->transferItems->sum('quantity');
    }

    /**
     * Get total quantity approved across all items.
     */
    public function getTotalQuantityApprovedAttribute(): ?int
    {
        // For backward compatibility, check transfer-level first
        if ($this->quantity_approved !== null) {
            return $this->quantity_approved;
        }

        $items = $this->transferItems;
        if ($items->isEmpty()) {
            return null;
        }

        // If any item doesn't have approved quantity, return null
        if ($items->contains(fn ($item) => $item->quantity_approved === null)) {
            return null;
        }

        return $items->sum('quantity_approved');
    }

    /**
     * Calculate total transfer value based on all items.
     * Only permanent transfers are included in the charge calculation.
     * Loan items are excluded since they are expected to be returned.
     * Rounded to the cent here, once: unit prices can be fractions of a cent.
     */
    public function calculateTotalValue(): float
    {
        return self::roundTotal((float) $this->transferItems->sum(fn (TransferItem $item) => $item->chargeableValue()));
    }

    /**
     * Round a sum of quantity × unit price to the cent. Those sums have at most 4 decimals, so
     * rounding to 4 first clears float noise that could tip a half cent the wrong way.
     */
    public static function roundTotal(float $total): float
    {
        return round(round($total, 4), 2);
    }

    /**
     * Save each non-loan line's source item price as its charged_unit_price, in one query.
     *
     * Called when a trusted transfer is created (whatever the charge setting), before its
     * charge amount is worked out from these prices, so the two always agree. With
     * $onlyMissing, lines that already have a price are left alone: used at sender approval
     * and when the charge is applied, to cover transfers created before prices were saved
     * and charged ad-hoc transfers.
     */
    public function recordChargeUnitPrices(bool $onlyMissing = false): void
    {
        $query = DB::table('transfer_items')
            ->where('transfer_id', $this->id)
            ->where(fn ($q) => $q->whereNull('transfer_type')->orWhere('transfer_type', '!=', 'loan'));

        if ($onlyMissing) {
            $query->whereNull('charged_unit_price');
        }

        $updated = $query->update([
            'charged_unit_price' => DB::raw(
                '(SELECT COALESCE(items.price, 0) FROM items WHERE items.id = transfer_items.source_item_id)'
            ),
            'updated_at' => now(),
        ]);

        // Refresh only the new column on lines already loaded, keeping callers' instances and
        // any other eager loads on them.
        if ($updated > 0 && $this->relationLoaded('transferItems')) {
            $prices = DB::table('transfer_items')
                ->where('transfer_id', $this->id)
                ->pluck('charged_unit_price', 'id');

            foreach ($this->transferItems as $transferItem) {
                $transferItem->charged_unit_price = $prices[$transferItem->id] ?? null;
                $transferItem->syncOriginalAttribute('charged_unit_price');
            }
        }
    }

    /**
     * Split a recorded charge amount across this transfer's lines.
     *
     * Each chargeable line (non-loan, quantity > 0) gets a share in proportion to its
     * chargeableValue(), falling back to quantity when no line has a price. Loan lines get 0.
     * Uses a largest-remainder split in cents, so every share is >= 0 and the shares sum
     * exactly to $amount.
     *
     * Weights use the unit price saved on each line when the charge amount was calculated
     * (trusted transfer creation), or when the charge was applied for transfers without one.
     * Lines with no saved price (older transfers, ad-hoc transfers never charged) fall back to
     * the items' current prices, so their split can shift after a price change; the total is
     * always the recorded amount.
     *
     * @return array<int, float> share per transfer item id
     */
    public function allocateCharge(float $amount): array
    {
        $lines = $this->transferItems->filter(fn (TransferItem $item) => $item->effective_quantity > 0);

        $chargeable = $lines->reject(fn (TransferItem $item) => $item->isLoan());
        if ($chargeable->isEmpty()) {
            // A charge with only loan lines shouldn't happen; spread it over everything so it isn't lost.
            $chargeable = $lines;
        }

        $weights = $chargeable->mapWithKeys(fn (TransferItem $item) => [$item->id => $item->chargeableValue()]);
        if ($weights->sum() <= 0) {
            $weights = $chargeable->mapWithKeys(fn (TransferItem $item) => [$item->id => (float) $item->effective_quantity]);
        }

        $shares = $lines->mapWithKeys(fn (TransferItem $item) => [$item->id => 0.0])->all();
        $weightSum = $weights->sum();
        if ($weightSum <= 0) {
            return $shares;
        }

        $sign = $amount < 0 ? -1 : 1;
        $totalCents = (int) round(abs($amount) * 100);

        $cents = [];
        $remainders = [];
        foreach ($weights as $id => $weight) {
            $exact = $totalCents * $weight / $weightSum;
            $cents[$id] = (int) floor($exact);
            $remainders[$id] = $exact - $cents[$id];
        }

        // Hand leftover cents to the lines with the largest fractional parts.
        arsort($remainders);
        $leftover = $totalCents - array_sum($cents);
        foreach (array_slice(array_keys($remainders), 0, $leftover) as $id) {
            $cents[$id]++;
        }

        foreach ($cents as $id => $value) {
            $shares[$id] = $sign * $value / 100;
        }

        return $shares;
    }

    /**
     * Scope to get transfers awaiting pairing.
     */
    public function scopeAwaitingPairing(Builder $query): Builder
    {
        return $query->where('is_trusted_transfer', false)
            ->where('status', 'pending')
            ->whereNotNull('join_token')
            ->where('join_token_expires_at', '>', now());
    }

    /**
     * Check if this transfer has multiple items.
     */
    public function hasMultipleItems(): bool
    {
        return $this->transferItems->count() > 1;
    }

    /**
     * Get the item count.
     */
    public function getItemCountAttribute(): int
    {
        return $this->transferItems->count();
    }

    /**
     * Check if this transfer has mixed types (both permanent and loan items).
     */
    public function hasMixedTypes(): bool
    {
        $types = $this->transferItems->pluck('transfer_type')->unique();
        return $types->count() > 1;
    }

    /**
     * Get the effective transfer type for display.
     * Returns 'mixed' if items have different types, otherwise the common type.
     */
    public function getEffectiveTransferTypeAttribute(): string
    {
        if ($this->transferItems->isEmpty()) {
            return 'permanent';
        }

        $types = $this->transferItems->pluck('transfer_type')->unique()->filter();
        if ($types->isEmpty()) {
            return 'permanent';
        }

        return $types->count() > 1 ? 'mixed' : $types->first();
    }

    /**
     * Check if any item in this transfer is a loan.
     */
    public function hasLoanItems(): bool
    {
        return $this->transferItems->where('transfer_type', 'loan')->isNotEmpty();
    }

    /**
     * Check if any item in this transfer is permanent.
     */
    public function hasPermanentItems(): bool
    {
        return $this->transferItems->where('transfer_type', 'permanent')->isNotEmpty();
    }

    /**
     * Get loan items that are pending return.
     */
    public function getPendingLoanItemsAttribute()
    {
        return $this->transferItems
            ->where('transfer_type', 'loan')
            ->whereNull('actual_return_at');
    }

    /**
     * Get loan items that are overdue.
     */
    public function getOverdueLoanItemsAttribute()
    {
        return $this->transferItems
            ->where('transfer_type', 'loan')
            ->whereNull('actual_return_at')
            ->filter(fn($item) => $item->expected_return_at && now()->isAfter($item->expected_return_at));
    }

    /**
     * Get the earliest expected return date among all loan items.
     */
    public function getEarliestExpectedReturnAttribute()
    {
        return $this->transferItems
            ->where('transfer_type', 'loan')
            ->whereNotNull('expected_return_at')
            ->min('expected_return_at');
    }

    /**
     * Get the user who overrode the price.
     */
    public function priceOverriddenBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'price_overridden_by_user_id');
    }

    /**
     * Get the user who approved the price override.
     */
    public function priceOverrideApprovedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'price_override_approved_by_user_id');
    }

    /**
     * Check if this transfer was initiated by the receiver (destination location).
     * Returns true if the receiver requested items from the sender.
     *
     * Detection logic:
     * 1. For ad-hoc transfers where source is null but destination is set, it's receiver-initiated
     * 2. For trusted transfers, we can tell by looking at which approval was set at creation:
     *    - Receiver-initiated: receiver_approved_at is set initially, sender_approved_at is null
     *    - Sender-initiated: sender_approved_at is set initially, receiver_approved_at is null
     * 3. As a fallback, check if the requesting user belongs to the destination location
     */
    public function isReceiverInitiated(): bool
    {
        // If source is null but destination is set, it's definitely receiver-initiated (ad-hoc)
        if ($this->destination_location_id && !$this->source_location_id) {
            return true;
        }

        // If source is set but destination is null, it's definitely sender-initiated (ad-hoc)
        if ($this->source_location_id && !$this->destination_location_id) {
            return false;
        }

        // For trusted transfers with both locations set, check the approval pattern
        // At creation time:
        // - Receiver-initiated: receiver auto-approves (receiver_approved_at set), sender must approve later
        // - Sender-initiated: sender auto-approves (sender_approved_at set), receiver must approve later
        //
        // We need to check the original creation state. The pattern is:
        // - If this is a trusted transfer and receiver was approved at the same time as the transfer creation
        //   (before sender approved), then it's receiver-initiated
        // - We can infer this from: receiver_approved_at is set AND sender_approved_at is null OR
        //   was set AFTER receiver_approved_at

        // If receiver approved but sender hasn't yet, it's receiver-initiated
        if ($this->receiver_approved_at && !$this->sender_approved_at) {
            return true;
        }

        // If sender approved but receiver hasn't yet, it's sender-initiated
        if ($this->sender_approved_at && !$this->receiver_approved_at) {
            return false;
        }

        // Both approved - need to check which came first
        // If receiver_approved_at is earlier, it's receiver-initiated
        if ($this->receiver_approved_at && $this->sender_approved_at) {
            return $this->receiver_approved_at < $this->sender_approved_at;
        }

        // Fallback: try to determine from user's location membership
        if (!$this->relationLoaded('requestedBy')) {
            $this->load('requestedBy.locations');
        }

        $requestedBy = $this->requestedBy;
        if ($requestedBy && $requestedBy->locations && $this->destination_location_id) {
            return $requestedBy->locations->contains('id', $this->destination_location_id);
        }

        return false;
    }

    /**
     * Check if the price has been overridden from the calculated amount.
     */
    public function isPriceOverridden(): bool
    {
        return $this->price_overridden === true;
    }

    /**
     * Check if this transfer needs price override approval from the receiver.
     */
    public function needsPriceOverrideApproval(): bool
    {
        return $this->awaiting_price_override_approval === true;
    }

    /**
     * Get the effective charge amount (final charge_amount if set, then override if set, otherwise calculated).
     */
    public function getEffectiveChargeAmount(): float
    {
        // First priority: final charge_amount (set after price approval or confirmation)
        if ($this->charge_amount !== null) {
            return (float) $this->charge_amount;
        }

        // Second priority: override amount if price was overridden (even if pending approval)
        if ($this->isPriceOverridden() && $this->override_charge_amount !== null) {
            return (float) $this->override_charge_amount;
        }

        // Third priority: calculated amount
        if ($this->calculated_charge_amount !== null) {
            return (float) $this->calculated_charge_amount;
        }

        return $this->calculateTotalValue();
    }

    /**
     * Get the price difference between override and calculated amounts.
     * Positive means override is higher, negative means lower.
     */
    public function getPriceDifference(): ?float
    {
        if (!$this->isPriceOverridden() || $this->override_charge_amount === null) {
            return null;
        }

        $calculated = $this->calculated_charge_amount ?? $this->calculateTotalValue();
        return (float) $this->override_charge_amount - $calculated;
    }

    /**
     * Check if the price override has been approved by the receiver.
     */
    public function isPriceOverrideApproved(): bool
    {
        return $this->price_override_approved === true;
    }

    /**
     * Check if the price override was rejected by the receiver.
     */
    public function isPriceOverrideRejected(): bool
    {
        return $this->price_override_approved === false && $this->price_override_approved_at !== null;
    }

    /**
     * A "receive into" location only applies when merging into an existing item; a new
     * item arrives without a storage location.
     */
    protected static function booted(): void
    {
        static::saving(function (self $model) {
            if ($model->completion_option === 'create_new') {
                $model->destination_storage_location_id = null;
            }
        });
    }
}
