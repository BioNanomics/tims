<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

class Item extends Model
{
    use HasFactory, SoftDeletes;

    protected $fillable = [
        'location_id',
        'name',
        'sku',
        'price',
        'cost',
        'quantity_on_hand',
        'restock_threshold',
        'last_low_stock_notification_sent_at',
        'consumable',
        'notes',
        'photo_path',
        'storage_location',
        'custom_field_values',
    ];

    protected $casts = [
        'price' => 'decimal:2',
        'cost' => 'decimal:2',
        'quantity_on_hand' => 'integer',
        'restock_threshold' => 'integer',
        'last_low_stock_notification_sent_at' => 'datetime',
        'consumable' => 'boolean',
        'custom_field_values' => 'array',
    ];

    /**
     * Attributes hidden from serialization.
     * precomputed_on_order_quantity is an internal optimization detail
     * set by precomputeOnOrderQuantities() and should never appear in API responses.
     */
    protected $hidden = [
        'precomputed_on_order_quantity',
    ];

    /**
     * The accessors to append to the model's array form.
     */
    protected $appends = [
        'checked_out_quantity',
        'pending_transfer_quantity',
        'available_quantity',
        'on_order_quantity',
        'storage_location_display',
    ];

    /**
     * Get the location that owns the item.
     */
    public function location(): BelongsTo
    {
        return $this->belongsTo(Location::class);
    }

    /**
     * Get the storage locations for this item (hierarchical, multiple).
     */
    public function storageLocations(): BelongsToMany
    {
        return $this->belongsToMany(StorageLocation::class, 'item_storage_location')
            ->withTimestamps();
    }

    /**
     * Get the effective storage location display string.
     * Shows all hierarchical paths, falls back to freeform text.
     */
    public function getStorageLocationDisplayAttribute(): ?string
    {
        $locations = $this->storageLocations;

        if ($locations->isNotEmpty()) {
            return $locations->pluck('path')->implode(', ');
        }

        return $this->storage_location;
    }

    /**
     * Get the vendors for this item with their vendor-specific information.
     */
    public function vendors(): BelongsToMany
    {
        return $this->belongsToMany(Vendor::class, 'item_vendor')
            ->withPivot(['item_number', 'vendor_sku', 'product_link', 'preference'])
            ->withTimestamps();
    }

    /**
     * Get the categories for this item.
     */
    public function categories(): BelongsToMany
    {
        return $this->belongsToMany(Category::class)->withTimestamps();
    }

    /**
     * Get all checkouts for this item.
     */
    public function checkouts(): HasMany
    {
        return $this->hasMany(ItemCheckout::class);
    }

    /**
     * Get active checkouts (not returned).
     */
    public function activeCheckouts(): HasMany
    {
        return $this->checkouts()->whereNull('returned_at');
    }

    /**
     * Get the history entries for this item.
     */
    public function history(): HasMany
    {
        return $this->hasMany(ItemHistory::class);
    }

    /**
     * Get transfer items where this item is the source (outgoing transfers).
     */
    public function outgoingTransferItems(): HasMany
    {
        return $this->hasMany(TransferItem::class, 'source_item_id');
    }

    /**
     * Eager-load constraint for outgoing transfer rows that affect available quantity (pending permanent / open loans).
     */
    public static function pendingOutgoingTransferItemsEagerLoadConstraint(): \Closure
    {
        return function ($query) {
            $query->whereHas('transfer', function ($q) {
                $q->where('status', 'pending');
            })
                ->where(function ($q) {
                    $q->where('transfer_type', 'permanent')
                        ->orWhere(function ($subQ) {
                            $subQ->where('transfer_type', 'loan')
                                ->whereNull('actual_return_at');
                        });
                })
                ->with('transfer:id,status');
        };
    }

    /**
     * Relationships typically eager-loaded when computing available quantity for listings.
     *
     * @return array<string, mixed>
     */
    public static function eagerLoadBundleForAvailableQuantity(): array
    {
        return [
            'categories',
            'vendors',
            'activeCheckouts',
            'outgoingTransferItems' => static::pendingOutgoingTransferItemsEagerLoadConstraint(),
        ];
    }

    /**
     * Scope to get items with low stock.
     */
    public function scopeLowStock(Builder $query): Builder
    {
        return $query->whereNotNull('restock_threshold')
            ->whereColumn('quantity_on_hand', '<=', 'restock_threshold');
    }

    /**
     * Scope to get consumable items.
     */
    public function scopeConsumable(Builder $query): Builder
    {
        return $query->where('consumable', true);
    }

    /**
     * Scope to get durable items.
     */
    public function scopeDurable(Builder $query): Builder
    {
        return $query->where('consumable', false);
    }

    /**
     * Available quantity (excluding tracking-only checkouts) at or below restock threshold.
     */
    public function scopeLowAvailableStockAgainstThreshold(Builder $query): Builder
    {
        return $query->whereNotNull('restock_threshold')
            ->whereRaw('quantity_on_hand - (
                    SELECT COALESCE(SUM(quantity), 0)
                    FROM item_checkouts
                    WHERE item_checkouts.item_id = items.id
                    AND item_checkouts.returned_at IS NULL
                    AND item_checkouts.is_tracking_only = false
                ) - (
                    SELECT COALESCE(SUM(
                        CASE
                            WHEN transfer_items.quantity_approved IS NOT NULL
                            THEN transfer_items.quantity_approved
                            ELSE transfer_items.quantity
                        END
                    ), 0)
                    FROM transfer_items
                    INNER JOIN transfers ON transfer_items.transfer_id = transfers.id
                    WHERE transfer_items.source_item_id = items.id
                    AND transfers.status = ?
                    AND (
                        transfer_items.transfer_type = ?
                        OR (
                            transfer_items.transfer_type = ?
                            AND transfer_items.actual_return_at IS NULL
                        )
                    )
                ) <= restock_threshold', ['pending', 'permanent', 'loan']);
    }

    /**
     * Items with any quantity still available after checkouts and in-flight transfers (pending + approved).
     */
    public function scopeWhereHasPositiveAvailableQuantity(Builder $query): Builder
    {
        return $query->where(function ($q) {
            $q->whereRaw('quantity_on_hand - (
                    SELECT COALESCE(SUM(quantity), 0)
                    FROM item_checkouts
                    WHERE item_checkouts.item_id = items.id
                    AND item_checkouts.returned_at IS NULL
                ) - (
                    SELECT COALESCE(SUM(
                        CASE
                            WHEN transfer_items.quantity_approved IS NOT NULL
                            THEN transfer_items.quantity_approved
                            ELSE transfer_items.quantity
                        END
                    ), 0)
                    FROM transfer_items
                    INNER JOIN transfers ON transfer_items.transfer_id = transfers.id
                    WHERE transfer_items.source_item_id = items.id
                    AND transfers.status IN (?, ?)
                    AND (
                        transfer_items.transfer_type = ?
                        OR (
                            transfer_items.transfer_type = ?
                            AND transfer_items.actual_return_at IS NULL
                        )
                    )
                ) > 0', ['pending', 'approved', 'permanent', 'loan']);
        });
    }

    /**
     * Adjust the quantity of this item atomically.
     *
     * Uses atomic increment/decrement to prevent race conditions when
     * multiple users adjust the same item simultaneously.
     *
     * @param  int  $amount  Positive to add, negative to subtract
     * @param  string|null  $reason  Optional reason (for caller's reference - not stored here)
     */
    public function adjustQuantity(int $amount, ?string $reason = null): void
    {
        // Use atomic increment to prevent race conditions
        // Note: increment() handles negative values correctly (decrements)
        $this->increment('quantity_on_hand', $amount);
        $this->refresh();
    }

    /**
     * Check if item is low on stock.
     */
    public function isLowStock(): bool
    {
        if ($this->restock_threshold === null) {
            return false;
        }

        return $this->quantity_on_hand <= $this->restock_threshold;
    }

    /**
     * Check if item is low on stock and send immediate notifications to location managers.
     * This should be called after any quantity adjustment.
     *
     * Implements immediate notification logic:
     * - Only sends notification once per low-stock episode
     * - Resets when item is restocked above threshold
     */
    public function checkAndNotifyLowStock(): void
    {
        // If item is not low on stock, clear the notification timestamp
        if (! $this->isLowStock()) {
            if ($this->last_low_stock_notification_sent_at !== null) {
                $this->update(['last_low_stock_notification_sent_at' => null]);
            }

            return;
        }

        // If we've already sent a notification for this low-stock episode, don't send again
        if ($this->last_low_stock_notification_sent_at !== null) {
            return;
        }

        // Get all managers and admins for the location
        $recipients = $this->location->users()
            ->wherePivotIn('role', ['admin', 'inventory_manager'])
            ->get();

        if ($recipients->isEmpty()) {
            return;
        }

        // Send notification to all managers and admins
        foreach ($recipients as $member) {
            $member->notify(new \App\Notifications\LowStockNotification($this));
        }

        // Mark that we've sent the notification for this low-stock episode
        $this->update(['last_low_stock_notification_sent_at' => now()]);

        // Log the notification
        \Log::channel('notifications')->info('Immediate low stock notification sent', [
            'item_id' => $this->id,
            'item_name' => $this->name,
            'location_id' => $this->location_id,
            'location_name' => $this->location->name,
            'quantity_on_hand' => $this->quantity_on_hand,
            'restock_threshold' => $this->restock_threshold,
            'recipients_count' => $recipients->count(),
        ]);
    }

    /**
     * Get the quantity currently checked out (excludes tracking-only checkouts).
     * Tracking-only checkouts are displayed but don't reduce available quantity.
     *
     * Uses the eager-loaded activeCheckouts collection when available to avoid N+1 queries.
     */
    public function getCheckedOutQuantityAttribute(): int
    {
        if ($this->relationLoaded('activeCheckouts')) {
            return $this->activeCheckouts
                ->filter(fn ($checkout) => !$checkout->is_tracking_only)
                ->sum('quantity');
        }

        return $this->activeCheckouts()->affectsQuantity()->sum('quantity');
    }

    /**
     * Get the quantity committed to pending outgoing transfers.
     * This is exposed as a public accessor for transparency.
     */
    public function getPendingTransferQuantityAttribute(): int
    {
        return $this->getPendingTransferQuantity();
    }

    /**
     * Get the available quantity (on hand - checked out - pending transfers).
     *
     * This accounts for:
     * - Items currently checked out
     * - Items committed to pending/approved outgoing transfers
     *
     * This prevents inventory from being overdrawn when creating new transfers or checkouts.
     */
    public function getAvailableQuantityAttribute(): int
    {
        $pendingTransferQuantity = $this->getPendingTransferQuantity();

        return $this->quantity_on_hand - $this->checked_out_quantity - $pendingTransferQuantity;
    }

    /**
     * Get the available quantity excluding a specific transfer.
     * This is useful when validating if a pending transfer can be approved,
     * to avoid counting the transfer being approved against itself.
     *
     * @param  int  $excludeTransferId  The transfer ID to exclude from pending calculations
     */
    public function getAvailableQuantityExcludingTransfer(int $excludeTransferId): int
    {
        $pendingTransferQuantity = $this->getPendingTransferQuantityExcludingTransfer($excludeTransferId);

        return $this->quantity_on_hand - $this->checked_out_quantity - $pendingTransferQuantity;
    }

    /**
     * Get the quantity on order (from purchase orders and inbound transfers).
     *
     * This includes:
     * - Items from purchase orders that haven't been fully received
     * - Items from pending/approved inbound transfers (where this location is the destination)
     *
     * This helps users understand what inventory is expected to arrive.
     *
     * Uses pre-computed value from precomputeOnOrderQuantities() when available
     * to avoid N+1 queries when serializing collections.
     */
    public function getOnOrderQuantityAttribute(): int
    {
        // Use pre-computed value if set via batch method
        if (isset($this->attributes['precomputed_on_order_quantity'])) {
            return (int) $this->attributes['precomputed_on_order_quantity'];
        }

        // Fall back to per-item queries (for single-item access)
        // Get quantity from purchase orders (ordered but not yet received)
        $purchaseOrderQuantity = \App\Models\PurchaseOrderItem::where('item_id', $this->id)
            ->whereHas('purchaseOrder', function ($query) {
                $query->where('location_id', $this->location_id)
                    ->whereIn('status', ['draft', 'ordered', 'partially_received']);
            })
            ->get()
            ->sum(function ($orderItem) {
                return max(0, $orderItem->quantity_ordered - $orderItem->quantity_received);
            });

        // Get quantity from pending inbound transfers (where this location is the destination)
        $inboundTransferQuantity = \App\Models\TransferItem::whereHas('transfer', function ($query) {
            $query->where('destination_location_id', $this->location_id)
                ->whereIn('status', ['pending', 'approved']);
        })
            ->where(function ($query) {
                // Match by destination_item_id if it exists, by item name, or by merge_with_item_id
                $query->where('destination_item_id', $this->id)
                    ->orWhere('destination_item_name', $this->name)
                    ->orWhere('merge_with_item_id', $this->id);
            })
            ->where('transfer_type', 'permanent') // Only count permanent transfers, not loans
            ->get()
            ->sum(function ($transferItem) {
                return $transferItem->quantity_approved ?? $transferItem->quantity;
            });

        return $purchaseOrderQuantity + $inboundTransferQuantity;
    }

    /**
     * Pre-compute on_order_quantity for a collection of items using batch queries.
     *
     * Replaces ~2N individual queries with two grouped SQL queries (purchase orders
     * and inbound transfers), then maps totals onto each item. Call this before
     * serializing item collections that need on_order_quantity to avoid N+1 queries.
     *
     * @param \Illuminate\Database\Eloquent\Collection<int, Item> $items
     */
    public static function precomputeOnOrderQuantities(\Illuminate\Database\Eloquent\Collection $items): void
    {
        if ($items->isEmpty()) {
            return;
        }

        $itemIds = $items->pluck('id');
        $locationIds = $items->pluck('location_id')->unique();

        $poQuantities = self::aggregatePurchaseOrderOnOrderByItemId($itemIds, $locationIds);
        $txQuantities = self::aggregateInboundTransferOnOrderByItemId($itemIds, $locationIds);

        foreach ($items as $item) {
            $poQty = (int) ($poQuantities[$item->id] ?? 0);
            $txQty = (int) ($txQuantities[$item->id] ?? 0);
            $item->setAttribute('precomputed_on_order_quantity', $poQty + $txQty);
        }
    }

    /**
     * Sum remaining (ordered minus received, floored at zero) per item via one grouped query.
     *
     * @param  Collection<int, int>  $itemIds
     * @param  Collection<int, int>  $locationIds
     * @return Collection<int, int|string>
     */
    protected static function aggregatePurchaseOrderOnOrderByItemId(
        Collection $itemIds,
        Collection $locationIds
    ): Collection {
        $remainingExpr = '(CASE WHEN purchase_order_items.quantity_ordered > purchase_order_items.quantity_received '
            .'THEN purchase_order_items.quantity_ordered - purchase_order_items.quantity_received ELSE 0 END)';

        return DB::table('purchase_order_items')
            ->join('purchase_orders', 'purchase_orders.id', '=', 'purchase_order_items.purchase_order_id')
            ->whereIn('purchase_order_items.item_id', $itemIds)
            ->whereIn('purchase_orders.location_id', $locationIds)
            ->whereIn('purchase_orders.status', ['draft', 'ordered', 'partially_received'])
            ->groupBy('purchase_order_items.item_id')
            ->selectRaw('purchase_order_items.item_id as item_id, SUM('.$remainingExpr.') as total')
            ->pluck('total', 'item_id');
    }

    /**
     * Sum effective inbound transfer quantity (COALESCE(approved, requested)) per destination item.
     *
     * A single transfer line can match an item by destination_item_id, merge_with_item_id, and/or
     * destination_item_name (name matches are restricted to items at transfers.destination_location_id,
     * matching getOnOrderQuantityAttribute); the per-item accessor counts that line at most once, so we UNION
     * the three match paths and deduplicate (ti_id, item_id) before summing.
     *
     * @param  Collection<int, int>  $itemIds
     * @param  Collection<int, int>  $locationIds
     * @return Collection<int, int|string>
     */
    protected static function aggregateInboundTransferOnOrderByItemId(
        Collection $itemIds,
        Collection $locationIds
    ): Collection {
        $effExpr = 'COALESCE(transfer_items.quantity_approved, transfer_items.quantity)';

        $byDestinationItemId = DB::table('transfer_items')
            ->join('transfers', 'transfers.id', '=', 'transfer_items.transfer_id')
            ->whereIn('transfers.destination_location_id', $locationIds)
            ->whereIn('transfers.status', ['pending', 'approved'])
            ->where('transfer_items.transfer_type', 'permanent')
            ->whereIn('transfer_items.destination_item_id', $itemIds)
            ->selectRaw('transfer_items.id as ti_id, transfer_items.destination_item_id as item_id, '.$effExpr.' as eff_qty');

        $byMergeWithItemId = DB::table('transfer_items')
            ->join('transfers', 'transfers.id', '=', 'transfer_items.transfer_id')
            ->whereIn('transfers.destination_location_id', $locationIds)
            ->whereIn('transfers.status', ['pending', 'approved'])
            ->where('transfer_items.transfer_type', 'permanent')
            ->whereIn('transfer_items.merge_with_item_id', $itemIds)
            ->selectRaw('transfer_items.id as ti_id, transfer_items.merge_with_item_id as item_id, '.$effExpr.' as eff_qty');

        $byDestinationItemName = DB::table('transfer_items')
            ->join('transfers', 'transfers.id', '=', 'transfer_items.transfer_id')
            ->join('items', function ($join) use ($itemIds) {
                $join->whereColumn('items.name', 'transfer_items.destination_item_name')
                    ->whereColumn('items.location_id', 'transfers.destination_location_id')
                    ->whereIn('items.id', $itemIds);
            })
            ->whereIn('transfers.destination_location_id', $locationIds)
            ->whereIn('transfers.status', ['pending', 'approved'])
            ->where('transfer_items.transfer_type', 'permanent')
            ->selectRaw('transfer_items.id as ti_id, items.id as item_id, '.$effExpr.' as eff_qty');

        $union = $byDestinationItemId->union($byMergeWithItemId)->union($byDestinationItemName);

        return DB::query()
            ->fromSub($union, 'inbound_transfer_line_item')
            ->selectRaw('item_id, SUM(eff_qty) as total')
            ->groupBy('item_id')
            ->pluck('total', 'item_id');
    }

    /**
     * Get the quantity committed to pending outgoing transfers, excluding a specific transfer.
     *
     * @param  int  $excludeTransferId  The transfer ID to exclude
     */
    protected function getPendingTransferQuantityExcludingTransfer(int $excludeTransferId): int
    {
        return TransferItem::where('source_item_id', $this->id)
            ->whereHas('transfer', function ($query) use ($excludeTransferId) {
                $query->where('status', 'pending')
                    ->where('id', '!=', $excludeTransferId);
            })
            ->where(function ($query) {
                // Include permanent transfers
                $query->where('transfer_type', 'permanent')
                    // Or loans that haven't been returned
                    ->orWhere(function ($q) {
                        $q->where('transfer_type', 'loan')
                            ->whereNull('actual_return_at');
                    });
            })
            ->get()
            ->sum(function ($transferItem) {
                // Use approved quantity if set, otherwise use requested quantity
                return $transferItem->quantity_approved ?? $transferItem->quantity;
            });
    }

    /**
     * Get the quantity committed to pending outgoing transfers.
     *
     * Counts items in transfers with status 'pending' where this item's location is the source.
     * Only counts permanent transfers and loans that haven't been returned yet.
     *
     * Note: Approved transfers are NOT counted because inventory is already reduced at approval time
     * via adjustInventoryOnApproval(). Counting approved transfers would result in double-counting
     * since quantity_on_hand is already reduced when the transfer is approved.
     *
     * This prevents inventory overbooking when multiple transfers are created simultaneously.
     */
    protected function getPendingTransferQuantity(): int
    {
        // If the relationship is already loaded with the correct constraints, use it
        if ($this->relationLoaded('outgoingTransferItems')) {
            return $this->outgoingTransferItems
                ->filter(function ($transferItem) {
                    // Only count if transfer is pending (not approved/completed/cancelled/rejected)
                    $transfer = $transferItem->transfer;
                    if (! $transfer || $transfer->status !== 'pending') {
                        return false;
                    }

                    // For loans, only count if not yet returned
                    if ($transferItem->transfer_type === 'loan' && $transferItem->actual_return_at !== null) {
                        return false;
                    }

                    return true;
                })
                ->sum(function ($transferItem) {
                    // Use approved quantity if set, otherwise use requested quantity
                    return $transferItem->quantity_approved ?? $transferItem->quantity;
                });
        }

        // Otherwise, query the database
        return TransferItem::where('source_item_id', $this->id)
            ->whereHas('transfer', function ($query) {
                $query->where('status', 'pending');
            })
            ->where(function ($query) {
                // Include permanent transfers
                $query->where('transfer_type', 'permanent')
                    // Or loans that haven't been returned
                    ->orWhere(function ($q) {
                        $q->where('transfer_type', 'loan')
                            ->whereNull('actual_return_at');
                    });
            })
            ->get()
            ->sum(function ($transferItem) {
                // Use approved quantity if set, otherwise use requested quantity
                return $transferItem->quantity_approved ?? $transferItem->quantity;
            });
    }

    /**
     * Find potential matching items in a location based on similarity to this item.
     * Returns items with a confidence score (0-100).
     *
     * @param  int  $locationId  The location to search in
     * @return \Illuminate\Support\Collection Collection of items with 'confidence' attribute added
     */
    public function findPotentialMatches(int $locationId): \Illuminate\Support\Collection
    {
        $candidates = static::where('location_id', $locationId)->get();

        return $candidates->map(function ($candidate) {
            $confidence = $this->calculateMatchConfidence($candidate);
            $candidate->confidence = $confidence;

            return $candidate;
        })
            ->filter(fn ($item) => $item->confidence > 0)
            ->sortByDesc('confidence')
            ->values();
    }

    /**
     * Calculate match confidence between this item and a candidate item.
     * Returns a score from 0-100.
     *
     * @param  Item  $candidate  The item to compare against
     * @return int Confidence score (0-100)
     */
    private function calculateMatchConfidence(Item $candidate): int
    {
        $score = 0;

        // Exact name match: +50 points
        if (strcasecmp($this->name, $candidate->name) === 0) {
            $score += 50;
        } else {
            // Partial name match using similar_text
            $similarity = 0;
            similar_text(strtolower($this->name), strtolower($candidate->name), $similarity);
            if ($similarity > 70) {
                $score += (int) ($similarity * 0.3); // Up to 30 points for 100% similarity
            }
        }

        // SKU match: +30 points (if both have SKU)
        if ($this->sku && $candidate->sku) {
            if (strcasecmp($this->sku, $candidate->sku) === 0) {
                $score += 30;
            }
        }

        // Price match: +10 points (if both have price and they match)
        if ($this->price && $candidate->price) {
            $priceDiff = abs($this->price - $candidate->price);
            if ($priceDiff < 0.01) {
                $score += 10;
            } elseif ($priceDiff < ($this->price * 0.1)) {
                // Within 10% of price: +5 points
                $score += 5;
            }
        }

        // Consumable type match: +5 points
        if ($this->consumable === $candidate->consumable) {
            $score += 5;
        }

        // Storage location match: +5 points (if both have storage location)
        if ($this->storage_location && $candidate->storage_location) {
            if (strcasecmp($this->storage_location, $candidate->storage_location) === 0) {
                $score += 5;
            }
        }

        return min($score, 100); // Cap at 100
    }

    /**
     * Static method to find potential matches for a given item in a location.
     *
     * @param  Item  $sourceItem  The source item to find matches for
     * @param  int  $locationId  The location to search in
     * @return \Illuminate\Support\Collection Collection of items with 'confidence' attribute
     */
    public static function findMatchesFor(Item $sourceItem, int $locationId): \Illuminate\Support\Collection
    {
        return $sourceItem->findPotentialMatches($locationId);
    }
}
