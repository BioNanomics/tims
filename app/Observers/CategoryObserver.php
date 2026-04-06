<?php

namespace App\Observers;

use App\Models\Category;

class CategoryObserver extends LocationCacheObserver
{
    /**
     * Get the cache key for category hierarchy.
     */
    protected function getCacheKey(int $locationId): string
    {
        return "location.{$locationId}.categories.hierarchy";
    }
}

