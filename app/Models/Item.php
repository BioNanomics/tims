<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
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
        'quantity_on_hand',
        'restock_threshold',
        'consumable',
        'notes',
        'photo_path',
        'storage_location',
        'custom_field_values',
    ];

    protected $casts = [
        'price' => 'decimal:2',
        'quantity_on_hand' => 'integer',
        'restock_threshold' => 'integer',
        'consumable' => 'boolean',
        'custom_field_values' => 'array',
    ];

    /**
     * The accessors to append to the model's array form.
     */
    protected $appends = [
        'checked_out_quantity',
        'available_quantity',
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
            ->withPivot(['item_number', 'product_link', 'preference'])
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
     * Adjust the quantity of this item.
     */
    public function adjustQuantity(int $amount, ?string $reason = null): void
    {
        $this->quantity_on_hand += $amount;
        $this->save();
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
     * Get the quantity currently checked out.
     */
    public function getCheckedOutQuantityAttribute(): int
    {
        return $this->activeCheckouts()->sum('quantity');
    }

    /**
     * Get the available quantity (on hand - checked out).
     */
    public function getAvailableQuantityAttribute(): int
    {
        return $this->quantity_on_hand - $this->checked_out_quantity;
    }
}
