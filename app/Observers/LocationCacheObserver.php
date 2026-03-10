<?php

namespace App\Observers;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Cache;

abstract class LocationCacheObserver
{
    /**
     * Get the cache key pattern for this observer.
     * Should return a string like "location.{locationId}.categories.hierarchy".
     */
    abstract protected function getCacheKey(int $locationId): string;

    /**
     * Handle the "created" event.
     */
    public function created(Model $model): void
    {
        $this->clearLocationCache($model->location_id);
    }

    /**
     * Handle the "updated" event.
     */
    public function updated(Model $model): void
    {
        $this->clearLocationCache($model->location_id);
    }

    /**
     * Handle the "deleted" event.
     */
    public function deleted(Model $model): void
    {
        $this->clearLocationCache($model->location_id);
    }

    /**
     * Clear the location cache.
     */
    protected function clearLocationCache(int $locationId): void
    {
        Cache::forget($this->getCacheKey($locationId));
    }
}
