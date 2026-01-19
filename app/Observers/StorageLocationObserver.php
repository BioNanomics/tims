<?php

namespace App\Observers;

use App\Models\StorageLocation;
use Illuminate\Support\Facades\Cache;

class StorageLocationObserver
{
    /**
     * Handle the StorageLocation "created" event.
     */
    public function created(StorageLocation $storageLocation): void
    {
        $this->clearLocationCache($storageLocation->location_id);
    }

    /**
     * Handle the StorageLocation "updated" event.
     */
    public function updated(StorageLocation $storageLocation): void
    {
        $this->clearLocationCache($storageLocation->location_id);
    }

    /**
     * Handle the StorageLocation "deleted" event.
     */
    public function deleted(StorageLocation $storageLocation): void
    {
        $this->clearLocationCache($storageLocation->location_id);
    }

    /**
     * Clear storage location tree cache for a location.
     */
    protected function clearLocationCache(int $locationId): void
    {
        Cache::forget("location.{$locationId}.storage_locations.tree");
    }
}

