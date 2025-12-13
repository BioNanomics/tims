<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Category extends Model
{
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
     * Get all descendant IDs of this category (including this category's ID).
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
     * Get all descendant IDs for multiple categories.
     *
     * @param array $categoryIds Array of category IDs
     * @return array Array of all category IDs including descendants
     */
    public static function expandWithDescendants(array $categoryIds): array
    {
        $allIds = [];

        $categories = static::whereIn('id', $categoryIds)->get();

        foreach ($categories as $category) {
            $allIds = array_merge($allIds, $category->getDescendantIds());
        }

        return array_unique($allIds);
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
