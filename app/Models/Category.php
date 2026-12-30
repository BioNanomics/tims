<?php

namespace App\Models;

use App\Models\Traits\HasHierarchy;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Collection;

class Category extends Model
{
    use HasHierarchy;
    protected $fillable = [
        'location_id',
        'parent_id',
        'name',
        'description',
        'custom_fields',
        'sort_order',
    ];

    protected $casts = [
        'custom_fields' => 'array',
        'sort_order' => 'integer',
    ];

    /**
     * Get the location that owns the category.
     */
    public function location(): BelongsTo
    {
        return $this->belongsTo(Location::class);
    }

    /**
     * Get the parent category.
     */
    public function parent(): BelongsTo
    {
        return $this->belongsTo(Category::class, 'parent_id');
    }

    /**
     * Get the child categories.
     */
    public function children(): HasMany
    {
        return $this->hasMany(Category::class, 'parent_id')->orderBy('sort_order');
    }

    /**
     * Get the items in this category.
     */
    public function items(): BelongsToMany
    {
        return $this->belongsToMany(Item::class)->withTimestamps();
    }

    /**
     * The categories at a location that stand for these ones: a category of that location is
     * itself; another location's is the one with the same name, when there is exactly one.
     *
     * @param  Collection<int, Category>  $categories
     * @return Collection<int, Category>
     */
    public static function matchingAt(int $locationId, Collection $categories): Collection
    {
        $normalize = fn (string $name): string => mb_strtolower(trim($name));
        $byName = static::where('location_id', $locationId)->get()->groupBy(fn (Category $category) => $normalize($category->name));

        return $categories->toBase()
            ->map(function (Category $category) use ($locationId, $byName, $normalize) {
                if ((int) $category->location_id === $locationId) {
                    return $category;
                }
                $matches = $byName->get($normalize($category->name));

                return $matches?->count() === 1 ? $matches->first() : null;
            })
            ->filter()
            ->unique('id')
            ->values();
    }

    /**
     * Get all ancestors of this category.
     */
    public function getAncestors(): array
    {
        $ancestors = [];
        $current = $this->parent;

        while ($current) {
            $ancestors[] = $current;
            $current = $current->parent;
        }

        return array_reverse($ancestors);
    }

    /**
     * Get all descendants of this category.
     */
    public function getDescendants(): array
    {
        $descendants = [];

        foreach ($this->children as $child) {
            $descendants[] = $child;
            $descendants = array_merge($descendants, $child->getDescendants());
        }

        return $descendants;
    }

    /**
     * Get the full path of this category (e.g., "Electronics > Sensors > Temperature").
     */
    public function getFullPath(): string
    {
        $ancestors = $this->getAncestors();
        $path = array_map(fn($cat) => $cat->name, $ancestors);
        $path[] = $this->name;

        return implode(' > ', $path);
    }

    /**
     * Check if this category is a root category (has no parent).
     */
    public function isRoot(): bool
    {
        return $this->parent_id === null;
    }

    /**
     * Check if this category has children.
     */
    public function hasChildren(): bool
    {
        return $this->children()->exists();
    }
}
