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
        'new_item_name',
        'new_item_sku',
        'new_item_price',
        'new_item_notes',
        'receipt_configured_at',
        'receipt_configured_by_user_id',
    ];

    protected $casts = [
        'quantity_requested' => 'integer',
        'quantity_approved' => 'integer',
        'expected_return_at' => 'datetime',
        'actual_return_at' => 'datetime',
        'is_trusted_transfer' => 'boolean',
        'sender_approved_at' => 'datetime',
        'receiver_approved_at' => 'datetime',
        'join_token_expires_at' => 'datetime',
        'completed_at' => 'datetime',
        'receipt_configured_at' => 'datetime',
        'new_item_price' => 'decimal:2',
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
     * Generate a new join token (32-character URL-safe random string).
     */
    public static function generateJoinToken(): string
    {
        return bin2hex(random_bytes(32)); // 64-character hex string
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
     */
    public function hasReceiptConfiguration(): bool
    {
        return !is_null($this->completion_option);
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
     * Scope to get transfers awaiting pairing.
     */
    public function scopeAwaitingPairing(Builder $query): Builder
    {
        return $query->where('is_trusted_transfer', false)
            ->where('status', 'pending')
            ->whereNotNull('join_token')
            ->where('join_token_expires_at', '>', now());
    }
}
