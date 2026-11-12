<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A change to an item's quantity at a storage location: a move between two
 * locations (both sides set), or an adjustment into (to only) or out of (from only)
 * one location. Written by Item::adjustLocationQuantity() and ItemStockMoveService.
 */
class StockMovement extends Model
{
    public const UPDATED_AT = null;

    public const TYPE_MOVE = 'move';

    public const TYPE_ADJUSTMENT = 'adjustment';

    protected $fillable = [
        'location_id',
        'item_id',
        'from_storage_location_id',
        'to_storage_location_id',
        'quantity',
        'unit_cost',
        'type',
        'user_id',
        'reason',
    ];

    protected $casts = [
        'quantity' => 'integer',
        'unit_cost' => 'decimal:2',
    ];

    public function item(): BelongsTo
    {
        return $this->belongsTo(Item::class)->withTrashed();
    }

    public function fromStorageLocation(): BelongsTo
    {
        return $this->belongsTo(StorageLocation::class, 'from_storage_location_id');
    }

    public function toStorageLocation(): BelongsTo
    {
        return $this->belongsTo(StorageLocation::class, 'to_storage_location_id');
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * Movements into or out of any of the given storage locations.
     *
     * @param  array<int, int>  $storageLocationIds
     */
    public function scopeTouchingStorageLocations(Builder $query, array $storageLocationIds): Builder
    {
        return $query->where(function ($q) use ($storageLocationIds) {
            $q->whereIn('from_storage_location_id', $storageLocationIds)
                ->orWhereIn('to_storage_location_id', $storageLocationIds);
        });
    }
}
