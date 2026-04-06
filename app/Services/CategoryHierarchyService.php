<?php

namespace App\Services;

use App\Models\Location;
use Illuminate\Support\Collection;

/**
 * Builds flat category lists with depth and full_path for tree UIs and filters.
 */
class CategoryHierarchyService
{
    private int $maxDepth;

    public function __construct(?int $maxDepth = null)
    {
        $this->maxDepth = $maxDepth ?? (int) config('items.max_category_depth', 20);
    }

    /**
     * @return Collection<int, array{id: int, name: string, parent_id: int|null, custom_fields: mixed, depth: int, full_path: string}>
     */
    public function forLocation(Location $location): Collection
    {
        $categories = $location->categories()
            ->select(['id', 'name', 'parent_id', 'custom_fields'])
            ->orderBy('name')
            ->get();

        $categoryMap = $categories->keyBy('id');
        $pathCache = [];

        $computePath = function ($categoryId) use ($categoryMap, &$pathCache, &$computePath) {
            if (isset($pathCache[$categoryId])) {
                return $pathCache[$categoryId];
            }

            $category = $categoryMap[$categoryId] ?? null;
            if (! $category) {
                return ['depth' => 0, 'path_parts' => []];
            }

            if ($category->parent_id === null || ! isset($categoryMap[$category->parent_id])) {
                $pathCache[$categoryId] = ['depth' => 0, 'path_parts' => [$category->name]];

                return $pathCache[$categoryId];
            }

            $parentPath = $computePath($category->parent_id);

            if ($parentPath['depth'] >= $this->maxDepth) {
                $pathCache[$categoryId] = ['depth' => $parentPath['depth'], 'path_parts' => [$category->name]];

                return $pathCache[$categoryId];
            }

            $pathCache[$categoryId] = [
                'depth' => $parentPath['depth'] + 1,
                'path_parts' => array_merge($parentPath['path_parts'], [$category->name]),
            ];

            return $pathCache[$categoryId];
        };

        return $categories->map(function ($category) use ($computePath) {
            $pathData = $computePath($category->id);

            return [
                'id' => $category->id,
                'name' => $category->name,
                'parent_id' => $category->parent_id,
                'custom_fields' => $category->custom_fields,
                'depth' => $pathData['depth'],
                'full_path' => implode(' > ', $pathData['path_parts']),
            ];
        })->sortBy('full_path')->values();
    }
}
