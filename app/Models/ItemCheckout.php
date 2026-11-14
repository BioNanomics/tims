<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ItemCheckout extends Model
{
    use HasFactory;

    protected $fillable = [
        'item_id',
        'user_id',
        'borrowing_location_id',
        'transfer_item_id',
        'storage_location_id',
        'quantity',
        'checked_out_at',
        'expected_return_at',
        'returned_at',
        'notes',
        'is_tracking_only',
        'overdue_notification_sent_at',
    ];

    protected $casts = [
        'quantity' => 'integer',
        'checked_out_at' => 'datetime',
        'expected_return_at' => 'datetime',
        'returned_at' => 'datetime',
        'is_tracking_only' => 'boolean',
        'overdue_notification_sent_at' => 'datetime',
    ];

    /**
     * Get the item that was checked out.
     */
    public function item(): BelongsTo
    {
        return $this->belongsTo(Item::class);
    }

    /**
     * Get the user who checked out the item.
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * Get the borrowing location (for cross-location checkouts).
     */
    public function borrowingLocation(): BelongsTo
    {
        return $this->belongsTo(Location::class, 'borrowing_location_id');
    }

    /**
     * Get the transfer item (for loan transfer checkouts).
     */
    public function transferItem(): BelongsTo
    {
        return $this->belongsTo(TransferItem::class);
    }

    /**
     * Get the storage location this checkout is associated with (the location it was
     * borrowed from, or received into for a tracking-only loan leg). Only set for
     * items that use per-location quantity splitting.
     */
    public function storageLocation(): BelongsTo
    {
        return $this->belongsTo(StorageLocation::class);
    }

    /**
     * Scope to get active checkouts (not returned).
     */
    public function scopeActive(Builder $query): Builder
    {
        return $query->whereNull('returned_at');
    }

    /**
     * Scope to get overdue checkouts.
     */
    public function scopeOverdue(Builder $query): Builder
    {
        return $query->whereNull('returned_at')
            ->whereNotNull('expected_return_at')
            ->where('expected_return_at', '<', now());
    }

    /**
     * Check if this checkout is overdue.
     */
    public function isOverdue(): bool
    {
        if ($this->returned_at !== null) {
            return false;
        }

        if ($this->expected_return_at === null) {
            return false;
        }

        return $this->expected_return_at->isPast();
    }

    /**
     * Check if this checkout is active.
     */
    public function isActive(): bool
    {
        return $this->returned_at === null;
    }

    /**
     * Mark this checkout as returned.
     */
    public function markAsReturned(): void
    {
        $this->returned_at = now();
        $this->save();
    }

    /**
     * Check if this checkout is from a loan transfer.
     */
    public function isLoanTransfer(): bool
    {
        return $this->transfer_item_id !== null;
    }

    /**
     * Check if this is a cross-location checkout (user from another location).
     */
    public function isCrossLocationCheckout(): bool
    {
        return $this->borrowing_location_id !== null;
    }

    /**
     * Check if this is a location-to-location loan (via transfer).
     */
    public function isLocationLoan(): bool
    {
        return $this->isLoanTransfer() && $this->isCrossLocationCheckout();
    }

    /**
     * Check if this is a tracking-only checkout.
     * Tracking-only checkouts are displayed but don't affect available quantity.
     */
    public function isTrackingOnly(): bool
    {
        return $this->is_tracking_only === true;
    }

    /**
     * Scope to get loan transfer checkouts.
     */
    public function scopeLoanTransfers(Builder $query): Builder
    {
        return $query->whereNotNull('transfer_item_id');
    }

    /**
     * Scope to exclude tracking-only checkouts (for quantity calculations).
     */
    public function scopeAffectsQuantity(Builder $query): Builder
    {
        return $query->where(function ($q) {
            $q->where('is_tracking_only', false)
                ->orWhereNull('is_tracking_only');
        });
    }

    /**
     * Scope to get tracking-only checkouts.
     */
    public function scopeTrackingOnly(Builder $query): Builder
    {
        return $query->where('is_tracking_only', true);
    }

    /**
     * Scope to get cross-location checkouts.
     */
    public function scopeCrossLocation(Builder $query): Builder
    {
        return $query->whereNotNull('borrowing_location_id');
    }
}
