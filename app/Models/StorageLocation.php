<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;

class StorageLocation extends Model
{
    use HasFactory;

    protected $fillable = [
        'location_id',
        'parent_id',
        'name',
        'path',
        'depth',
        'sort_order',
    ];

    protected $casts = [
        'depth' => 'integer',
        'sort_order' => 'integer',
    ];

    /**
     * Get the location that owns this storage location.
     */
    public function location(): BelongsTo
    {
        return $this->belongsTo(Location::class);
    }

    /**
     * Get the parent storage location.
     */
    public function parent(): BelongsTo
    {
        return $this->belongsTo(StorageLocation::class, 'parent_id');
    }

    /**
     * Get the child storage locations.
     */
    public function children(): HasMany
    {
        return $this->hasMany(StorageLocation::class, 'parent_id')->orderBy('sort_order')->orderBy('name');
    }

    /**
     * Get all descendant storage locations (recursive).
     */
    public function descendants(): HasMany
    {
        return $this->children()->with('descendants');
    }

    /**
     * Get all items stored in this storage location.
     */
    public function items(): BelongsToMany
    {
        return $this->belongsToMany(Item::class, 'item_storage_location')
            ->withTimestamps();
    }

    /**
     * Build the full path from root to this storage location.
     */
    public function buildPath(): string
    {
        $parts = [$this->name];
        $current = $this;

        while ($current->parent) {
            $current = $current->parent;
            array_unshift($parts, $current->name);
        }

        return implode(' > ', $parts);
    }

    /**
     * Calculate the depth of this storage location in the hierarchy.
     */
    public function calculateDepth(): int
    {
        $depth = 0;
        $current = $this;

        while ($current->parent) {
            $current = $current->parent;
            $depth++;
        }

        return $depth;
    }

    /**
     * Update the path and depth, and propagate to children.
     */
    public function updatePathAndDepth(): void
    {
        $this->path = $this->buildPath();
        $this->depth = $this->calculateDepth();
        $this->saveQuietly();

        // Update all children recursively
        foreach ($this->children as $child) {
            $child->updatePathAndDepth();
        }
    }

    /**
     * Get all descendant IDs of this storage location (including this location's ID).
     */
    public function getDescendantIds(): array
    {
        $ids = [$this->id];

        foreach ($this->children as $child) {
            $ids = array_merge($ids, $child->getDescendantIds());
        }

        return $ids;
    }

    /**
     * Get all descendant IDs for multiple storage locations.
     *
     * @param array $storageLocationIds Array of storage location IDs
     * @return array Array of all storage location IDs including descendants
     */
    public static function expandWithDescendants(array $storageLocationIds): array
    {
        $allIds = [];

        $storageLocations = static::whereIn('id', $storageLocationIds)->get();

        foreach ($storageLocations as $storageLocation) {
            $allIds = array_merge($allIds, $storageLocation->getDescendantIds());
        }

        return array_unique($allIds);
    }

    /**
     * Boot method to handle model events.
     */
    protected static function boot()
    {
        parent::boot();

        // When a storage location is created or updated, update its path
        static::saving(function (StorageLocation $storageLocation) {
            // Calculate depth based on parent
            if ($storageLocation->parent_id) {
                $parent = StorageLocation::find($storageLocation->parent_id);
                $storageLocation->depth = $parent ? $parent->depth + 1 : 0;
            } else {
                $storageLocation->depth = 0;
            }
        });

        static::saved(function (StorageLocation $storageLocation) {
            // Update path after save (needs ID to be set)
            if ($storageLocation->path !== $storageLocation->buildPath()) {
                $storageLocation->path = $storageLocation->buildPath();
                $storageLocation->saveQuietly();
            }
        });
    }
}

