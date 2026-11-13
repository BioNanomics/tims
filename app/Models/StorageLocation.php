<?php

namespace App\Models;

use App\Models\Traits\HasHierarchy;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\DB;

class StorageLocation extends Model
{
    use HasFactory, HasHierarchy;

    public const TYPE_BIN = 'bin';

    /**
     * A robot location holds stock that is mounted/deployed: it counts toward the item's
     * quantity on hand but not its available quantity. Children of a robot are robots too.
     */
    public const TYPE_ROBOT = 'robot';

    protected $fillable = [
        'location_id',
        'parent_id',
        'name',
        'type',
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
            ->withPivot(['quantity', 'restock_threshold', 'low_stock_notified_at'])
            ->withTimestamps();
    }

    /**
     * Scope to get storage locations marked as robots.
     */
    public function scopeRobots(Builder $query): Builder
    {
        return $query->where('type', self::TYPE_ROBOT);
    }

    /**
     * Whether stock here is deployed on a robot (on hand, but not available).
     */
    public function isRobot(): bool
    {
        return $this->type === self::TYPE_ROBOT;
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
     * Nested eager-load for children (ordering matches item forms).
     *
     * @param  int  $depth  How many levels of children to load under each parent.
     */
    public static function nestedChildrenEagerLoad(int $depth = 5): array
    {
        if ($depth <= 0) {
            return [];
        }

        return [
            'children' => function ($query) use ($depth) {
                $query->orderBy('sort_order')->orderBy('name');
                if ($depth > 1) {
                    $query->with(static::nestedChildrenEagerLoad($depth - 1));
                }
            },
        ];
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

                // Anything nested under a robot (e.g. "Robot A > Drivetrain") is part of that robot.
                if ($parent && $parent->isRobot()) {
                    $storageLocation->type = self::TYPE_ROBOT;
                }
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

            // Turning a location into a robot makes everything nested under it part of that robot.
            if ($storageLocation->wasChanged('type') && $storageLocation->isRobot()) {
                $storageLocation->unsetRelation('children');
                $descendantIds = array_diff($storageLocation->getDescendantIds(), [$storageLocation->id]);
                if (! empty($descendantIds)) {
                    StorageLocation::whereIn('id', $descendantIds)->update(['type' => self::TYPE_ROBOT]);
                }
                // getDescendantIds() loads `children`; don't leave a cached copy behind.
                $storageLocation->unsetRelation('children');

                static::startTrackingItemsOnNewRobot([$storageLocation->id, ...$descendantIds]);
            }
        });
    }

    /**
     * Items tagged only at a location that has just become a robot (or part of one) were
     * tracked as a single total, which deployed_quantity ignores, so their stock would
     * still look available. Switch each of them to per-location tracking with all of its
     * stock at that robot location, so it counts as deployed.
     *
     * @param  array<int, int>  $robotLocationIds
     */
    private static function startTrackingItemsOnNewRobot(array $robotLocationIds): void
    {
        $items = Item::query()
            ->where('quantity_split_by_location', false)
            ->whereHas('storageLocations', fn ($query) => $query->whereIn('storage_locations.id', $robotLocationIds))
            ->with('storageLocations')
            ->get();

        foreach ($items as $item) {
            /** @var StorageLocation $robot */
            $robot = $item->storageLocations->first(fn (StorageLocation $location) => in_array($location->id, $robotLocationIds, true));
            $before = $item->pivotQuantities();

            DB::transaction(function () use ($item, $robot, $before) {
                DB::table('item_storage_location')
                    ->where('item_id', $item->id)
                    ->where('storage_location_id', $robot->id)
                    ->update(['quantity' => $item->quantity_on_hand, 'updated_at' => now()]);

                $item->update(['quantity_split_by_location' => true]);
                $item->assignUnlocatedCheckoutsTo($robot);
                $item->recordPivotQuantityChanges($before, $item->pivotQuantities(), "{$robot->path} marked as a robot");

                ItemHistory::log(
                    $item,
                    'updated',
                    auth()->user(),
                    0,
                    "Now tracking quantity per storage location: {$item->quantity_on_hand} on {$robot->path} (marked as a robot)",
                    [
                        'quantity_split_by_location' => true,
                        'storage_location_id' => $robot->id,
                        'previous_location_quantities' => $before,
                    ]
                );
            });

            $item->unsetRelation('storageLocations');
            $item->queueLowStockCheck();
        }
    }
}
