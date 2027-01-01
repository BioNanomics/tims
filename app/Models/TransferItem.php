<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class TransferItem extends Model
{
    use HasFactory;

    protected $fillable = [
        'transfer_id',
        'source_item_id',
        'destination_item_id',
        'quantity',
        'quantity_approved',
        'charged_unit_price',
        'merged',
        'source_item_name',
        'destination_item_name',
        // Per-item transfer type (permanent or loan)
        'transfer_type',
        'expected_return_at',
        'actual_return_at',
        // Per-item receipt configuration
        'completion_option',
        'merge_with_item_id',
        'destination_storage_location_id',
        'source_storage_location_id',
        'source_split',
        'stock_taken',
        'new_item_name',
        'new_item_sku',
        'new_item_price',
        'new_item_notes',
        'receipt_configured_at',
    ];

    protected $casts = [
        'quantity' => 'integer',
        'quantity_approved' => 'integer',
        'charged_unit_price' => 'decimal:4',
        'merged' => 'boolean',
        'new_item_price' => 'decimal:4',
        'receipt_configured_at' => 'datetime',
        'expected_return_at' => 'datetime',
        'actual_return_at' => 'datetime',
        'source_split' => 'array',
        'stock_taken' => 'array',
    ];

    /**
     * Get the transfer.
     */
    public function transfer(): BelongsTo
    {
        return $this->belongsTo(Transfer::class);
    }

    /**
     * Get the source item, even if the sender has deleted it since. Teams often hand items over
     * when the transfer is created and approve it much later, so the line stays valid: it can
     * still be approved, charged and received. Check trashed() before touching the item's stock.
     */
    public function sourceItem(): BelongsTo
    {
        return $this->belongsTo(Item::class, 'source_item_id')->withTrashed();
    }

    /**
     * Get the destination item (if merged or created).
     */
    public function destinationItem(): BelongsTo
    {
        return $this->belongsTo(Item::class, 'destination_item_id');
    }

    /**
     * Get the item to merge with (if configured).
     */
    public function mergeWithItem(): BelongsTo
    {
        return $this->belongsTo(Item::class, 'merge_with_item_id');
    }

    /**
     * Where the receiving team wants this line's stock to go (see
     * TransferService::placeReceivedStock()).
     */
    public function destinationStorageLocation(): BelongsTo
    {
        return $this->belongsTo(StorageLocation::class, 'destination_storage_location_id');
    }

    /**
     * Where the sending team takes this line's stock from (see
     * TransferService::takeOutgoingStock()).
     */
    public function sourceStorageLocation(): BelongsTo
    {
        return $this->belongsTo(StorageLocation::class, 'source_storage_location_id');
    }

    /** How much of this line will be taken from a storage location: all, none or its share of source_split. */
    public function quantityFrom(int $storageLocationId): int
    {
        if ($this->source_split !== null) {
            return (int) collect($this->source_split)->where('storage_location_id', $storageLocationId)->sum('quantity');
        }

        return (int) $this->source_storage_location_id === $storageLocationId
            ? (int) ($this->quantity_approved ?? $this->quantity)
            : 0;
    }

    /**
     * Check if item was merged.
     */
    public function isMerged(): bool
    {
        return $this->merged;
    }

    /**
     * Check if receipt has been configured for this item.
     */
    public function hasReceiptConfiguration(): bool
    {
        return ! is_null($this->completion_option);
    }

    /**
     * Get the effective quantity (approved if set, otherwise requested).
     */
    public function getEffectiveQuantityAttribute(): int
    {
        return $this->quantity_approved ?? $this->quantity;
    }

    /**
     * Check if this item is ready for completion (has receipt config and quantities).
     */
    public function isReadyForCompletion(): bool
    {
        return $this->hasReceiptConfiguration() && $this->source_item_id !== null;
    }

    /**
     * Check if this is a loan transfer item.
     */
    public function isLoan(): bool
    {
        return $this->transfer_type === 'loan';
    }

    /**
     * Value this line contributes to a trust charge: effective quantity × unit price.
     * Loans are never charged because they are expected to come back.
     * Not rounded: unit prices can be fractions of a cent, so only the transfer's total is.
     */
    public function chargeableValue(): float
    {
        if ($this->isLoan()) {
            return 0.0;
        }

        return $this->effective_quantity * $this->chargeableUnitPrice();
    }

    /**
     * Unit price used for the trust charge: the price saved when the charge amount was
     * calculated (trusted transfer creation) or the charge applied, or the source item's
     * current price for lines without one (loans, uncharged ad-hoc transfers, and transfers
     * from before prices were saved).
     */
    public function chargeableUnitPrice(): float
    {
        if ($this->charged_unit_price !== null) {
            return (float) $this->charged_unit_price;
        }

        return (float) ($this->sourceItem?->price ?? 0);
    }

    /**
     * Check if this is a permanent transfer item.
     */
    public function isPermanent(): bool
    {
        return $this->transfer_type === 'permanent';
    }

    /**
     * Check if this loan item is overdue.
     */
    public function isOverdue(): bool
    {
        if (! $this->isLoan() || ! $this->expected_return_at) {
            return false;
        }

        return $this->actual_return_at === null && now()->isAfter($this->expected_return_at);
    }

    /**
     * Check if this loan item has been returned.
     */
    public function isReturned(): bool
    {
        return $this->isLoan() && $this->actual_return_at !== null;
    }

    /**
     * Get the associated checkout record (for loan transfers).
     */
    public function checkout(): \Illuminate\Database\Eloquent\Relations\HasOne
    {
        return $this->hasOne(ItemCheckout::class, 'transfer_item_id');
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
