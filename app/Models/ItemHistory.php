<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ItemHistory extends Model
{
    use HasFactory;

    const UPDATED_AT = null; // Only track created_at

    protected $table = 'item_history';

    protected $fillable = [
        'item_id',
        'location_id',
        'event_type',
        'user_id',
        'quantity_change',
        'notes',
        'metadata',
    ];

    protected $casts = [
        'quantity_change' => 'integer',
        'metadata' => 'array',
        'created_at' => 'datetime',
    ];

    /**
     * Get the item.
     */
    public function item(): BelongsTo
    {
        return $this->belongsTo(Item::class);
    }

    /**
     * Get the location.
     */
    public function location(): BelongsTo
    {
        return $this->belongsTo(Location::class);
    }

    /**
     * Get the user who performed the action.
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * Scope to get history for a specific item.
     */
    public function scopeForItem(Builder $query, int $itemId): Builder
    {
        return $query->where('item_id', $itemId);
    }

    /**
     * Scope to get history for a specific location.
     */
    public function scopeForLocation(Builder $query, int $locationId): Builder
    {
        return $query->where('location_id', $locationId);
    }

    /**
     * Scope to get history by event type.
     */
    public function scopeByEventType(Builder $query, string $eventType): Builder
    {
        return $query->where('event_type', $eventType);
    }

    /**
     * Create a history entry for an item.
     */
    public static function log(
        Item $item,
        string $eventType,
        ?User $user = null,
        ?int $quantityChange = null,
        ?string $notes = null,
        ?array $metadata = null
    ): self {
        return self::create([
            'item_id' => $item->id,
            'location_id' => $item->location_id,
            'event_type' => $eventType,
            'user_id' => $user?->id,
            'quantity_change' => $quantityChange,
            'notes' => $notes,
            'metadata' => $metadata,
        ]);
    }
}
