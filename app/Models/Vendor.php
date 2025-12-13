<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany; // Used for vendorRelationships()

class Vendor extends Model
{
    protected $fillable = [
        'name',
        'contact_name',
        'email',
        'phone',
        'website',
        'location_id',
        'is_global',
        'created_by_user_id',
    ];

    protected $casts = [
        'is_global' => 'boolean',
    ];

    /**
     * Get the location that owns this vendor (null if global).
     */
    public function location(): BelongsTo
    {
        return $this->belongsTo(Location::class);
    }

    /**
     * Get the user who created this vendor.
     */
    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by_user_id');
    }

    /**
     * Get all vendor relationships.
     */
    public function vendorRelationships(): HasMany
    {
        return $this->hasMany(VendorRelationship::class);
    }

    /**
     * Get items associated with this vendor with vendor-specific information.
     */
    public function items(): BelongsToMany
    {
        return $this->belongsToMany(Item::class, 'item_vendor')
            ->withPivot(['item_number', 'product_link'])
            ->withTimestamps();
    }

    /**
     * Scope to get only global vendors.
     */
    public function scopeGlobal(Builder $query): Builder
    {
        return $query->where('is_global', true);
    }

    /**
     * Scope to get vendors accessible to a location (global + location-specific).
     */
    public function scopeForLocation(Builder $query, int $locationId): Builder
    {
        return $query->where(function ($q) use ($locationId) {
            $q->where('is_global', true)
              ->orWhere('location_id', $locationId);
        });
    }

    /**
     * Check if this vendor is global.
     */
    public function isGlobal(): bool
    {
        return $this->is_global;
    }

    /**
     * Check if this vendor is local to a specific location.
     */
    public function isLocal(): bool
    {
        return !$this->is_global && $this->location_id !== null;
    }
}
