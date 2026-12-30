<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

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
        'quantity_split_by_location',
        'custom_field_values',
    ];

    protected $casts = [
        'price' => 'decimal:4',
        'cost' => 'decimal:4',
        'quantity_on_hand' => 'integer',
        'restock_threshold' => 'integer',
        'last_low_stock_notification_sent_at' => 'datetime',
        'consumable' => 'boolean',
        'quantity_split_by_location' => 'boolean',
        'custom_field_values' => 'array',
        'needs_review' => 'boolean',
        'review_flagged_at' => 'datetime',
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
        'deployed_quantity',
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
     * The user who flagged this item for review (e.g. during an inventory count).
     */
    public function reviewFlaggedByUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'review_flagged_by');
    }

    /**
     * Flag this item for later review. Flagging an item that is already flagged keeps
     * the earlier notes (the new note is added on its own line) and keeps the original
     * flagger and time; each flag is also its own ItemHistory entry (see openReviewFlags()).
     * Re-flagging an already-flagged item without a note does nothing and returns false.
     */
    public function flagForReview(?User $user, ?string $note = null, string $context = 'manual'): bool
    {
        $note = $note !== null ? trim($note) : null;
        $note = $note === '' ? null : $note;

        if ($this->needs_review && $note === null) {
            return false;
        }

        if ($this->needs_review) {
            $combinedNote = collect([$this->review_note, $note])->filter(fn ($n) => $n !== null && $n !== '')->implode("\n");

            $this->forceFill([
                'review_note' => $combinedNote === '' ? null : $combinedNote,
            ])->save();
        } else {
            $this->forceFill([
                'needs_review' => true,
                'review_note' => $note,
                'review_flagged_by' => $user?->id,
                'review_flagged_at' => now(),
            ])->save();
        }

        ItemHistory::log(
            $this,
            'review_flagged',
            $user,
            null,
            $note !== null ? "Flagged for review: {$note}" : 'Flagged for review.',
            ['context' => $context, 'review_note' => $note]
        );

        return true;
    }

    /**
     * The flag entries (note, who, when) since the item was last resolved, oldest first.
     *
     * @return Collection<int, array{id: int, note: ?string, user: ?string, created_at: mixed}>
     */
    public function openReviewFlags(): Collection
    {
        if (! $this->needs_review) {
            return collect();
        }

        $lastResolvedId = $this->history()->where('event_type', 'review_resolved')->max('id') ?? 0;

        return $this->history()
            ->where('event_type', 'review_flagged')
            ->where('id', '>', $lastResolvedId)
            ->with('user:id,name')
            ->orderBy('id')
            ->get()
            ->map(fn (ItemHistory $entry) => [
                'id' => $entry->id,
                'note' => $entry->metadata['review_note'] ?? null,
                'user' => $entry->user?->name,
                'created_at' => $entry->created_at,
            ]);
    }

    /**
     * Clear this item's review flag, logging the original note and the resolution.
     */
    public function resolveReview(?User $user, ?string $resolution = null): void
    {
        $resolution = $resolution !== null ? trim($resolution) : null;
        $resolution = $resolution === '' ? null : $resolution;
        $originalNote = $this->review_note;

        $this->forceFill([
            'needs_review' => false,
            'review_note' => null,
            'review_flagged_by' => null,
            'review_flagged_at' => null,
        ])->save();

        $notes = 'Review resolved.';
        if ($originalNote !== null) {
            $notes .= " Flag: {$originalNote}.";
        }
        if ($resolution !== null) {
            $notes .= " Resolution: {$resolution}";
        }

        ItemHistory::log(
            $this,
            'review_resolved',
            $user,
            null,
            $notes,
            ['review_note' => $originalNote, 'resolution' => $resolution]
        );
    }

    /**
     * Get the storage locations for this item (hierarchical, multiple).
     */
    public function storageLocations(): BelongsToMany
    {
        return $this->belongsToMany(StorageLocation::class, 'item_storage_location')
            ->withPivot(['quantity', 'restock_threshold', 'low_stock_notified_at'])
            ->withTimestamps();
    }

    /**
     * Get the effective storage location display string.
     * Shows all hierarchical paths (with quantity, if split), falls back to freeform text.
     */
    public function getStorageLocationDisplayAttribute(): ?string
    {
        $locations = $this->storageLocations;

        if ($locations->isNotEmpty()) {
            if ($this->quantity_split_by_location) {
                return $locations->map(fn ($loc) => "{$loc->path} ({$loc->pivot->quantity})")->implode(', ');
            }

            return $locations->pluck('path')->implode(', ');
        }

        return $this->storage_location;
    }

    /**
     * Get the quantity currently checked out from a specific storage location
     * (excludes tracking-only checkouts, mirroring getCheckedOutQuantityAttribute()).
     */
    public function checkedOutQuantityAt(StorageLocation $storageLocation): int
    {
        if ($this->relationLoaded('activeCheckouts')) {
            return (int) $this->activeCheckouts
                ->filter(fn ($checkout) => ! $checkout->is_tracking_only && (int) $checkout->storage_location_id === $storageLocation->id)
                ->sum('quantity');
        }

        return (int) $this->activeCheckouts()
            ->affectsQuantity()
            ->where('storage_location_id', $storageLocation->id)
            ->sum('quantity');
    }

    /**
     * When an item starts tracking stock per storage location, its active checkouts made
     * before that have no storage location, so checkedOutQuantityAt() would miss them and
     * counts/moves would lose them. Count them against $home (where the stock was).
     */
    public function assignUnlocatedCheckoutsTo(StorageLocation $home): void
    {
        $this->activeCheckouts()
            ->whereNull('storage_location_id')
            ->update(['storage_location_id' => $home->id]);

        $this->unsetRelation('activeCheckouts');
    }

    /**
     * As assignUnlocatedCheckoutsTo(), for this item's transfers that aren't finished. Until now it had
     * one count, so whatever they say about its storage locations is empty or out of date:
     *
     * - Outgoing lines take from $home (or, for a loan, are checked out from there).
     * - Stock an approved line already took came from $home, so sending it back returns it there.
     *   A return that was already asked for has its own copy of that.
     */
    public function assignOpenTransfersTo(StorageLocation $home): void
    {
        $returns = TransferItem::query()
            ->where('destination_item_id', $this->id)
            ->whereHas('transfer', fn ($query) => $query->where('status', 'pending')->whereNotNull('return_of_transfer_id'));

        $locationColumns = [
            'source_storage_location_id' => $this->openOutgoingTransferLines(),
            'destination_storage_location_id' => $returns,
        ];
        foreach ($locationColumns as $column => $lines) {
            foreach ($lines->lockForUpdate()->get() as $line) {
                $line->update([
                    $column => $home->id,
                    'source_split' => null,
                    'stock_taken' => is_array($line->stock_taken)
                        ? array_map(fn (array $taken) => ['storage_location_id' => $home->id] + $taken, $line->stock_taken)
                        : null,
                ]);
            }
        }

        $this->unsetRelation('outgoingTransferItems');
    }

    /** Lines of pending or approved transfers that send this item. */
    public function openOutgoingTransferLines(): Builder
    {
        return TransferItem::query()
            ->where('source_item_id', $this->id)
            ->whereHas('transfer', fn ($query) => $query->whereIn('status', ['pending', 'approved']));
    }

    /**
     * The quantity compared against a storage location's own restock threshold: what's
     * held there minus what's checked out from there (i.e. what's still on the shelf).
     */
    public function lowStockQuantityAt(StorageLocation $storageLocation): int
    {
        return $this->quantityAt($storageLocation) - $this->checkedOutQuantityAt($storageLocation);
    }

    /**
     * Get the quantity of this item held at a storage location (the pivot quantity,
     * including anything checked out from there).
     */
    public function quantityAt(StorageLocation $storageLocation): int
    {
        $pivot = $this->storageLocations->firstWhere('id', $storageLocation->id);

        return (int) ($pivot?->pivot->quantity ?? 0);
    }

    /**
     * Get the available quantity at a specific storage location: the quantity
     * currently held there minus anything checked out from that location and minus
     * pending outgoing transfer lines that will take stock from it.
     * Stock on a robot is never available.
     */
    public function availableQuantityAt(StorageLocation $storageLocation): int
    {
        if ($storageLocation->isRobot()) {
            return 0;
        }

        return $this->quantityAt($storageLocation)
            - $this->checkedOutQuantityAt($storageLocation)
            - $this->pendingTransferQuantityAt($storageLocation);
    }

    /**
     * Quantity reserved at a storage location by pending outgoing transfer lines that
     * chose it as their source (same pending rules as getPendingTransferQuantity()).
     * Lines with no chosen source are only counted item-wide, since the location they
     * take from is decided when the transfer is approved.
     */
    public function pendingTransferQuantityAt(StorageLocation $storageLocation): int
    {
        $lineQuantity = fn (TransferItem $line) => $line->quantityFrom($storageLocation->id);

        if ($this->relationLoaded('outgoingTransferItems')) {
            return (int) $this->outgoingTransferItems
                ->filter(fn (TransferItem $line) => $line->transfer?->status === 'pending'
                    && ! ($line->transfer_type === 'loan' && $line->actual_return_at !== null))
                ->sum($lineQuantity);
        }

        return (int) TransferItem::where('source_item_id', $this->id)
            ->where(fn ($query) => $query->where('source_storage_location_id', $storageLocation->id)->orWhereNotNull('source_split'))
            ->whereHas('transfer', fn ($query) => $query->where('status', 'pending'))
            ->where(fn ($query) => $query->where('transfer_type', 'permanent')
                ->orWhere(fn ($q) => $q->where('transfer_type', 'loan')->whereNull('actual_return_at')))
            ->get()
            ->sum($lineQuantity);
    }

    /**
     * Quantity currently deployed on robots. It counts toward quantity_on_hand but not
     * toward available_quantity, and is excluded from the low-stock comparison.
     */
    public function getDeployedQuantityAttribute(): int
    {
        if (! $this->quantity_split_by_location) {
            return 0;
        }

        return (int) $this->storageLocations
            ->filter(fn (StorageLocation $location) => $location->isRobot())
            ->sum(fn (StorageLocation $location) => $location->pivot->quantity);
    }

    /**
     * Quantity on hand that is not deployed on a robot (i.e. spares in storage,
     * including anything checked out). This is what the item-wide restock threshold is
     * compared against.
     */
    public function getSpareQuantityAttribute(): int
    {
        return $this->quantity_on_hand - $this->deployed_quantity;
    }

    /**
     * Adjust the quantity of this item at a specific storage location atomically.
     * Updates the location's pivot quantity and the item's cached total
     * (quantity_on_hand) by the same amount, so the two never drift out of sync, and
     * records a stock movement for reporting.
     *
     * @param  int  $amount  Positive to add, negative to subtract
     */
    public function adjustLocationQuantity(StorageLocation $storageLocation, int $amount, ?string $reason = null): void
    {
        if ($amount === 0) {
            return;
        }

        DB::transaction(function () use ($storageLocation, $amount, $reason) {
            static::query()->where('id', $this->id)->lockForUpdate()->first();

            $this->incrementPivotQuantity($storageLocation->id, $amount);
            $this->increment('quantity_on_hand', $amount);

            $this->recordStockMovement(
                $amount < 0 ? $storageLocation->id : null,
                $amount > 0 ? $storageLocation->id : null,
                abs($amount),
                StockMovement::TYPE_ADJUSTMENT,
                $reason
            );
        });

        $this->refresh();
        $this->unsetRelation('storageLocations');
        $this->queueLowStockCheck();
    }

    /**
     * Add $amount (may be negative) to this item's pivot quantity at a storage location,
     * creating the pivot row if needed. Caller is responsible for the transaction and
     * for keeping quantity_on_hand in sync.
     */
    public function incrementPivotQuantity(int $storageLocationId, int $amount): void
    {
        $pivot = DB::table('item_storage_location')
            ->where('item_id', $this->id)
            ->where('storage_location_id', $storageLocationId)
            ->lockForUpdate()
            ->first();

        if ($pivot === null) {
            DB::table('item_storage_location')->insert([
                'item_id' => $this->id,
                'storage_location_id' => $storageLocationId,
                'quantity' => 0,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }

        DB::table('item_storage_location')
            ->where('item_id', $this->id)
            ->where('storage_location_id', $storageLocationId)
            ->update([
                'quantity' => DB::raw('quantity + ('.(int) $amount.')'),
                'updated_at' => now(),
            ]);
    }

    /**
     * Record a change to this item's quantity at one or two storage locations.
     */
    public function recordStockMovement(
        ?int $fromStorageLocationId,
        ?int $toStorageLocationId,
        int $quantity,
        string $type,
        ?string $reason = null,
        ?User $user = null
    ): ?StockMovement {
        if ($quantity <= 0 || ($fromStorageLocationId === null && $toStorageLocationId === null)) {
            return null;
        }

        return StockMovement::create([
            'location_id' => $this->location_id,
            'item_id' => $this->id,
            'from_storage_location_id' => $fromStorageLocationId,
            'to_storage_location_id' => $toStorageLocationId,
            'quantity' => $quantity,
            'unit_cost' => $this->cost,
            'type' => $type,
            'user_id' => ($user ?? auth()->user())?->id,
            'reason' => $reason !== null ? mb_substr($reason, 0, 255) : null,
        ]);
    }

    /**
     * Record per-location changes after pivot quantities were set to absolute values
     * (item form, inventory count): one adjustment movement per location whose quantity
     * changed. Both arrays are keyed by storage location id.
     *
     * @param  array<int, int>  $before
     * @param  array<int, int>  $after
     */
    public function recordPivotQuantityChanges(array $before, array $after, ?string $reason = null): void
    {
        $storageLocationIds = array_unique(array_merge(array_keys($before), array_keys($after)));

        foreach ($storageLocationIds as $storageLocationId) {
            $delta = ($after[$storageLocationId] ?? 0) - ($before[$storageLocationId] ?? 0);

            if ($delta !== 0) {
                $this->recordStockMovement(
                    $delta < 0 ? (int) $storageLocationId : null,
                    $delta > 0 ? (int) $storageLocationId : null,
                    abs($delta),
                    StockMovement::TYPE_ADJUSTMENT,
                    $reason
                );
            }
        }
    }

    /**
     * Current pivot quantities for this item keyed by storage location id (read fresh).
     *
     * @return array<int, int>
     */
    public function pivotQuantities(): array
    {
        return DB::table('item_storage_location')
            ->where('item_id', $this->id)
            ->pluck('quantity', 'storage_location_id')
            ->map(fn ($quantity) => (int) $quantity)
            ->all();
    }

    /**
     * Get the vendors for this item with their vendor-specific information.
     */
    public function vendors(): BelongsToMany
    {
        return $this->belongsToMany(Vendor::class, 'item_vendor')
            ->withPivot(['item_number', 'vendor_sku', 'pack_size', 'product_link', 'preference'])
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
            'storageLocations',
            'activeCheckouts',
            'outgoingTransferItems' => static::pendingOutgoingTransferItemsEagerLoadConstraint(),
        ];
    }

    /**
     * SQL expression for the quantity of an item (aliased `items`) deployed on robots.
     * Mirrors getDeployedQuantityAttribute().
     */
    public static function deployedQuantitySql(): string
    {
        return "(SELECT COALESCE(SUM(isl_deployed.quantity), 0)
                FROM item_storage_location isl_deployed
                INNER JOIN storage_locations sl_deployed ON sl_deployed.id = isl_deployed.storage_location_id
                WHERE isl_deployed.item_id = items.id
                AND items.quantity_split_by_location = true
                AND sl_deployed.type = '".StorageLocation::TYPE_ROBOT."')";
    }

    /**
     * Items with nowhere to find them: no non-robot storage location (none at all, or only
     * robots, since stock on a robot is deployed rather than shelved) and no freeform
     * storage location text.
     */
    public function scopeWithoutStorageLocation(Builder $query): Builder
    {
        return $query
            ->whereDoesntHave('storageLocations', fn ($q) => $q->where('storage_locations.type', '!=', StorageLocation::TYPE_ROBOT))
            ->where(fn ($q) => $q->whereNull('items.storage_location')->orWhere('items.storage_location', ''));
    }

    /**
     * Scope to get items with low stock. Mirrors isLowStock(): spare quantity (on hand
     * minus what's deployed on robots) at or below the item's restock threshold, or any
     * storage location whose shelf quantity (minus check-outs from it) is at or below its
     * own threshold.
     */
    public function scopeLowStock(Builder $query): Builder
    {
        return $query->where(function (Builder $q) {
            $q->where(function (Builder $itemWide) {
                $itemWide->whereNotNull('items.restock_threshold')
                    ->whereRaw('items.quantity_on_hand - '.static::deployedQuantitySql().' <= items.restock_threshold');
            })->orWhereExists(function ($sub) {
                // Shelf quantity at the location (held there minus checked out from there).
                $sub->select(DB::raw(1))
                    ->from('item_storage_location')
                    ->whereColumn('item_storage_location.item_id', 'items.id')
                    ->where('items.quantity_split_by_location', true)
                    ->whereNotNull('item_storage_location.restock_threshold')
                    ->whereRaw('item_storage_location.quantity - (
                        SELECT COALESCE(SUM(item_checkouts.quantity), 0)
                        FROM item_checkouts
                        WHERE item_checkouts.item_id = items.id
                        AND item_checkouts.storage_location_id = item_storage_location.storage_location_id
                        AND item_checkouts.returned_at IS NULL
                        AND (item_checkouts.is_tracking_only = false OR item_checkouts.is_tracking_only IS NULL)
                    ) <= item_storage_location.restock_threshold');
            });
        });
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
            ->whereRaw('quantity_on_hand - '.static::deployedQuantitySql().' - (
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
     * Items with any quantity still available after checkouts and pending outgoing transfers.
     */
    public function scopeWhereHasPositiveAvailableQuantity(Builder $query): Builder
    {
        return $query->where(function ($q) {
            $q->whereRaw('quantity_on_hand - '.static::deployedQuantitySql().' - (
                    SELECT COALESCE(SUM(quantity), 0)
                    FROM item_checkouts
                    WHERE item_checkouts.item_id = items.id
                    AND item_checkouts.returned_at IS NULL
                    AND (item_checkouts.is_tracking_only = false OR item_checkouts.is_tracking_only IS NULL)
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
                ) > 0', ['pending', 'permanent', 'loan']);
        });
    }

    /**
     * Adjust the quantity of this item atomically.
     *
     * For items split by storage location, the change is allocated to non-robot
     * locations so quantity_on_hand stays equal to the sum of the per-location
     * quantities: additions go to the spare location holding the most stock, and
     * removals are taken from the spare locations holding the most stock first. Use
     * adjustLocationQuantity() when the caller knows the location.
     *
     * Schedules a low-stock check once the surrounding transaction (if any) commits.
     *
     * @param  int  $amount  Positive to add, negative to subtract
     * @param  string|null  $reason  Optional reason, recorded on stock movements for split items
     * @param  array<int, int>  $reserved  quantity to leave for others, by storage location ID (removals from split items)
     *
     * @throws ValidationException if the item is split but has no non-robot storage location
     */
    public function adjustQuantity(int $amount, ?string $reason = null, array $reserved = []): void
    {
        if ($amount === 0) {
            return;
        }

        if (! $this->quantity_split_by_location) {
            // Atomic increment prevents races when several users adjust the same item.
            $this->increment('quantity_on_hand', $amount);
            $this->refresh();
            $this->queueLowStockCheck();

            return;
        }

        DB::transaction(function () use ($amount, $reason, $reserved) {
            static::query()->where('id', $this->id)->lockForUpdate()->first();

            foreach ($this->allocateToSpareLocations($amount, $reserved) as $storageLocationId => $locationAmount) {
                $this->incrementPivotQuantity($storageLocationId, $locationAmount);
                $this->recordStockMovement(
                    $locationAmount < 0 ? $storageLocationId : null,
                    $locationAmount > 0 ? $storageLocationId : null,
                    abs($locationAmount),
                    StockMovement::TYPE_ADJUSTMENT,
                    $reason
                );
            }

            $this->increment('quantity_on_hand', $amount);
        });

        $this->refresh();
        $this->unsetRelation('storageLocations');
        $this->queueLowStockCheck();
    }

    /**
     * Where stock arriving without an explicit location goes: the non-robot location
     * holding the most of this item. Also the default offered when receiving or
     * completing a transfer. Null if the item isn't split or has no non-robot location.
     */
    public function defaultReceivingStorageLocation(): ?StorageLocation
    {
        if (! $this->quantity_split_by_location) {
            return null;
        }

        if ($this->relationLoaded('storageLocations')) {
            return $this->storageLocations
                ->reject(fn (StorageLocation $location) => $location->isRobot())
                ->sortBy([['pivot.quantity', 'desc'], ['id', 'asc']])
                ->first();
        }

        return $this->storageLocations()
            ->where('storage_locations.type', '!=', StorageLocation::TYPE_ROBOT)
            ->orderByPivot('quantity', 'desc')
            ->orderBy('storage_locations.id')
            ->first();
    }

    /**
     * The storage locations stock for this split item can be sent from (transfers): its
     * non-robot locations with what's available there (held minus checked out), fullest
     * first. Empty if the item isn't split.
     *
     * @return array<int, array{id: int, path: string, type: string, quantity: int}>
     */
    public function sourceStorageLocationChoices(): array
    {
        if (! $this->quantity_split_by_location) {
            return [];
        }

        return $this->storageLocations
            ->reject(fn (StorageLocation $location) => $location->isRobot())
            ->map(fn (StorageLocation $location) => [
                'id' => $location->id,
                'path' => $location->path,
                'type' => $location->type,
                'quantity' => $this->availableQuantityAt($location),
            ])
            ->sortBy([['quantity', 'desc'], ['path', 'asc']])
            ->values()
            ->all();
    }

    /**
     * Resolve a sender's chosen source storage location for outgoing stock: one of this
     * item's non-robot locations with at least $quantity available there. Null when none
     * was chosen or the item isn't split.
     *
     * @throws ValidationException
     */
    public function resolveSourceStorageLocation(?int $storageLocationId, int $quantity, string $errorKey): ?StorageLocation
    {
        if ($storageLocationId === null || ! $this->quantity_split_by_location) {
            return null;
        }

        $storageLocation = $this->storageLocations->firstWhere('id', $storageLocationId);

        if ($storageLocation === null || $storageLocation->isRobot()) {
            throw ValidationException::withMessages([
                $errorKey => "Choose one of {$this->name}'s storage locations (not a robot).",
            ]);
        }

        $available = $this->availableQuantityAt($storageLocation);
        if ($quantity > $available) {
            $available = max(0, $available);
            throw ValidationException::withMessages([
                $errorKey => "Only {$available} of {$this->name} available at {$storageLocation->path}.",
            ]);
        }

        return $storageLocation;
    }

    /**
     * Data for a "Receive into" / "Take from" dropdown: the item's storage locations and
     * the default choice. Both empty/null when the item isn't tracked per location.
     *
     * @return array{storage_location_choices: array<int, array{id: int, path: string, type: string, quantity: int}>, default_storage_location_id: ?int}
     */
    public function storageLocationChoicePayload(): array
    {
        return [
            'storage_location_choices' => $this->storageLocationChoices(),
            'default_storage_location_id' => $this->defaultReceivingStorageLocation()?->id,
        ];
    }

    /**
     * The storage locations a user can choose between when stock for this split item
     * arrives (purchase order receipt, transfer): its tagged locations with current
     * quantities. Empty if the item isn't split.
     *
     * @return array<int, array{id: int, path: string, type: string, quantity: int}>
     */
    public function storageLocationChoices(): array
    {
        if (! $this->quantity_split_by_location) {
            return [];
        }

        return $this->storageLocations
            ->sortBy('path')
            ->map(fn (StorageLocation $location) => [
                'id' => $location->id,
                'path' => $location->path,
                'type' => $location->type,
                'quantity' => (int) $location->pivot->quantity,
            ])
            ->values()
            ->all();
    }

    /**
     * Add received stock (purchase order, transfer) to this item: into $storageLocation if
     * given and the item is split, otherwise into the default receiving location (see
     * adjustQuantity()).
     *
     * @return StorageLocation|null The location the stock actually went into (so callers
     *                              can record it, e.g. to un-receive from the same place),
     *                              or null if the item isn't split.
     */
    public function receiveQuantity(int $quantity, ?StorageLocation $storageLocation, string $reason): ?StorageLocation
    {
        if (! $this->quantity_split_by_location) {
            $this->adjustQuantity($quantity, $reason);

            return null;
        }

        $target = $storageLocation ?? $this->defaultReceivingStorageLocation();

        if ($target === null) {
            // No non-robot location: adjustQuantity() explains that to the user.
            $this->adjustQuantity($quantity, $reason);

            return null;
        }

        $this->adjustLocationQuantity($target, $quantity, $reason);

        return $target;
    }

    /**
     * Resolve a user-chosen destination storage location for received stock. Must be one
     * of the item's own storage locations (null when none was chosen or the item isn't split).
     *
     * @throws ValidationException
     */
    public function resolveReceivingStorageLocation(?int $storageLocationId, string $errorKey): ?StorageLocation
    {
        if ($storageLocationId === null || ! $this->quantity_split_by_location) {
            return null;
        }

        $storageLocation = $this->storageLocations->firstWhere('id', $storageLocationId);

        if ($storageLocation === null) {
            throw ValidationException::withMessages([
                $errorKey => "Choose one of {$this->name}'s storage locations.",
            ]);
        }

        return $storageLocation;
    }

    /**
     * Split a quantity change across this item's non-robot storage locations.
     *
     * Added stock goes into the location holding the most. Removed stock comes from what's
     * free at each location (held minus checked out minus reserved by pending transfers),
     * most free first, so it doesn't take units that are out while another location has
     * them on the shelf.
     *
     * @param  array<int, int>  $reserved  more units that aren't free, by storage location id
     * @return array<int, int> amount per storage location id
     */
    protected function allocateToSpareLocations(int $amount, array $reserved = []): array
    {
        $spareLocations = $this->storageLocations()
            ->where('storage_locations.type', '!=', StorageLocation::TYPE_ROBOT)
            ->orderByPivot('quantity', 'desc')
            ->orderBy('storage_locations.id')
            ->get();

        if ($spareLocations->isEmpty()) {
            $direction = $amount > 0 ? 'receive stock into' : 'take stock from';

            throw ValidationException::withMessages([
                'quantity' => "\"{$this->name}\" tracks quantity per storage location but has no non-robot storage location to {$direction}. Add one to the item first.",
            ]);
        }

        if ($amount > 0) {
            return [$spareLocations->first()->id => $amount];
        }

        // Free stock per location, from the pivot quantities just read (not the possibly
        // stale storageLocations relation). Most free first; ties keep the order above.
        $free = $spareLocations->mapWithKeys(fn (StorageLocation $location) => [
            $location->id => (int) $location->pivot->quantity
                - $this->checkedOutQuantityAt($location)
                - $this->pendingTransferQuantityAt($location)
                - ($reserved[$location->id] ?? 0),
        ]);
        $byFree = $spareLocations->sortByDesc(fn (StorageLocation $location) => $free[$location->id])->values();

        $allocations = [];
        $remaining = -$amount;

        foreach ($byFree as $location) {
            $take = min($remaining, max(0, $free[$location->id]));
            if ($take > 0) {
                $allocations[$location->id] = -$take;
                $remaining -= $take;
            }
            if ($remaining === 0) {
                break;
            }
        }

        // Not enough free stock anywhere: let the location with the most free go negative,
        // mirroring how an unsplit item's quantity_on_hand can go negative.
        if ($remaining > 0) {
            $firstId = $byFree->first()->id;
            $allocations[$firstId] = ($allocations[$firstId] ?? 0) - $remaining;
        }

        return $allocations;
    }

    /**
     * Run checkAndNotifyLowStock() once the surrounding transaction commits (or now, if
     * there is none), against a fresh copy of the item.
     */
    public function queueLowStockCheck(): void
    {
        // Inside batchLowStockAlerts(): collect the item for one combined alert instead.
        if (static::$batchedLowStockItemIds !== null) {
            static::$batchedLowStockItemIds[$this->id] = true;

            return;
        }

        $itemId = $this->id;

        DB::afterCommit(function () use ($itemId) {
            static::find($itemId)?->checkAndNotifyLowStock();
        });
    }

    /**
     * Item ids collected by queueLowStockCheck() while batchLowStockAlerts() is running.
     *
     * @var array<int, true>|null
     */
    protected static ?array $batchedLowStockItemIds = null;

    /**
     * Run a bulk operation (inventory count, bulk import) and send one combined low-stock
     * alert for every item it made low, instead of one alert per item. Low-stock checks
     * queued by the callback are collected rather than sent.
     *
     * @param  string  $context  Shown in the alert, e.g. "inventory count"
     */
    public static function batchLowStockAlerts(Location $location, string $context, callable $callback, ?User $actor = null): mixed
    {
        $outer = static::$batchedLowStockItemIds;
        static::$batchedLowStockItemIds = [];

        try {
            $result = $callback();
            $itemIds = array_keys(static::$batchedLowStockItemIds);
        } finally {
            static::$batchedLowStockItemIds = $outer;
        }

        // Nested batch: let the outer batch send.
        if ($outer !== null) {
            foreach ($itemIds as $itemId) {
                static::$batchedLowStockItemIds[$itemId] = true;
            }

            return $result;
        }

        if (! empty($itemIds)) {
            DB::afterCommit(fn () => app(\App\Services\LowStockBatchNotifier::class)->notify($location, $itemIds, $context, $actor));
        }

        return $result;
    }

    /**
     * Whether the item's spare quantity (on hand minus what's deployed on robots) is at
     * or below the item-wide restock threshold.
     */
    public function isBelowItemThreshold(): bool
    {
        return $this->restock_threshold !== null && $this->spare_quantity <= $this->restock_threshold;
    }

    /**
     * Check if item is low on stock, either item-wide (see isBelowItemThreshold()) or at
     * any individual storage location that has its own restock threshold configured.
     * Kept in sync with scopeLowStock().
     */
    public function isLowStock(): bool
    {
        return $this->isBelowItemThreshold() || $this->lowStockLocations()->isNotEmpty();
    }

    /** isLowStock() for pages; append it where it's needed (load storageLocations and activeCheckouts first). */
    public function getIsLowStockAttribute(): bool
    {
        return $this->isLowStock();
    }

    /**
     * Storage locations (for this item) whose shelf quantity (held there minus checked out
     * from there, see lowStockQuantityAt()) has dropped to or below their own configured
     * restock threshold. Kept in sync with scopeLowStock().
     *
     * @return Collection<int, StorageLocation>
     */
    public function lowStockLocations(): Collection
    {
        if (! $this->quantity_split_by_location) {
            return collect();
        }

        return $this->storageLocations->filter(function (StorageLocation $location) {
            return $location->pivot->restock_threshold !== null
                && $this->lowStockQuantityAt($location) <= $location->pivot->restock_threshold;
        })->values();
    }

    /**
     * Work out which low-stock alerts are due for this item, without sending anything.
     *
     * Each threshold has its own "low-stock episode": the item-wide threshold uses
     * items.last_low_stock_notification_sent_at and each storage location threshold uses
     * item_storage_location.low_stock_notified_at. An alert is due when an episode starts.
     * Episodes that have ended (stock back above the threshold) are reset here.
     *
     * @return array{item_wide: bool, locations: Collection<int, StorageLocation>}
     */
    public function dueLowStockAlerts(): array
    {
        $this->unsetRelation('storageLocations');
        $this->unsetRelation('activeCheckouts');

        $itemWideLow = $this->isBelowItemThreshold();

        if (! $itemWideLow && $this->last_low_stock_notification_sent_at !== null) {
            $this->update(['last_low_stock_notification_sent_at' => null]);
        }

        $lowLocationIds = $this->lowStockLocations()->pluck('id');
        $dueLocations = collect();

        foreach ($this->storageLocations as $storageLocation) {
            $isLow = $lowLocationIds->contains($storageLocation->id);
            $alreadyNotified = $storageLocation->pivot->low_stock_notified_at !== null;

            if ($isLow && ! $alreadyNotified) {
                $dueLocations->push($storageLocation);
            } elseif (! $isLow && $alreadyNotified) {
                $this->setLocationLowStockNotifiedAt($storageLocation->id, null);
            }
        }

        return [
            'item_wide' => $itemWideLow && $this->last_low_stock_notification_sent_at === null,
            'locations' => $dueLocations,
        ];
    }

    /**
     * Record that the alerts from dueLowStockAlerts() were sent, so they aren't sent
     * again until the episode ends.
     *
     * @param  array{item_wide: bool, locations: Collection<int, StorageLocation>}  $alerts
     */
    public function markLowStockAlertsSent(array $alerts): void
    {
        if ($alerts['item_wide']) {
            $this->update(['last_low_stock_notification_sent_at' => now()]);
        }

        foreach ($alerts['locations'] as $storageLocation) {
            $this->setLocationLowStockNotifiedAt($storageLocation->id, now());
        }
    }

    /**
     * Check if item is low on stock and send immediate notifications to location managers.
     * Called (via queueLowStockCheck()) after every quantity change and check-out/check-in;
     * bulk operations batch these into one alert instead (see batchLowStockAlerts()).
     */
    public function checkAndNotifyLowStock(): void
    {
        $alerts = $this->dueLowStockAlerts();

        if (! $alerts['item_wide'] && $alerts['locations']->isEmpty()) {
            return;
        }

        // Get all managers and admins for the location
        $recipients = $this->location->users()
            ->wherePivotIn('role', ['admin', 'inventory_manager'])
            ->get();

        if ($recipients->isEmpty()) {
            return;
        }

        if ($alerts['item_wide']) {
            foreach ($recipients as $member) {
                $member->notify(new \App\Notifications\LowStockNotification($this));
            }
        }

        foreach ($alerts['locations'] as $storageLocation) {
            foreach ($recipients as $member) {
                $member->notify(new \App\Notifications\LowStockNotification($this, $storageLocation));
            }
        }

        $this->markLowStockAlertsSent($alerts);

        \Log::channel('notifications')->info('Immediate low stock notification sent', [
            'item_id' => $this->id,
            'item_name' => $this->name,
            'location_id' => $this->location_id,
            'location_name' => $this->location->name,
            'quantity_on_hand' => $this->quantity_on_hand,
            'spare_quantity' => $this->spare_quantity,
            'restock_threshold' => $this->restock_threshold,
            'item_wide' => $alerts['item_wide'],
            'storage_location_ids' => $alerts['locations']->pluck('id')->all(),
            'recipients_count' => $recipients->count(),
        ]);
    }

    private function setLocationLowStockNotifiedAt(int $storageLocationId, $timestamp): void
    {
        DB::table('item_storage_location')
            ->where('item_id', $this->id)
            ->where('storage_location_id', $storageLocationId)
            ->update(['low_stock_notified_at' => $timestamp]);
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
                ->filter(fn ($checkout) => ! $checkout->is_tracking_only)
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
     * Get the available quantity (on hand - checked out - pending transfers - on robots).
     *
     * This accounts for:
     * - Items currently checked out
     * - Items committed to pending/approved outgoing transfers
     * - Items deployed on robots (on hand, but not usable elsewhere)
     *
     * This prevents inventory from being overdrawn when creating new transfers or checkouts.
     */
    public function getAvailableQuantityAttribute(): int
    {
        $pendingTransferQuantity = $this->getPendingTransferQuantity();

        return $this->quantity_on_hand - $this->checked_out_quantity - $pendingTransferQuantity - $this->deployed_quantity;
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

        return $this->quantity_on_hand - $this->checked_out_quantity - $pendingTransferQuantity - $this->deployed_quantity;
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
     * @param  \Illuminate\Database\Eloquent\Collection<int, Item>  $items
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
            if ($priceDiff < 0.00005) {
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
