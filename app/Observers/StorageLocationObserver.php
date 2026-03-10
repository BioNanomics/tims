<?php

namespace App\Observers;

use App\Models\StorageLocation;

class StorageLocationObserver extends LocationCacheObserver
{
    /**
     * Get the cache key for storage location tree.
     */
    protected function getCacheKey(int $locationId): string
    {
        return "location.{$locationId}.storage_locations.tree";
    }
}

