<?php

namespace App\Observers;

use App\Models\Category;
use Illuminate\Support\Facades\Cache;

class CategoryObserver
{
    /**
     * Handle the Category "created" event.
     */
    public function created(Category $category): void
    {
        $this->clearLocationCache($category->location_id);
    }

    /**
     * Handle the Category "updated" event.
     */
    public function updated(Category $category): void
    {
        $this->clearLocationCache($category->location_id);
    }

    /**
     * Handle the Category "deleted" event.
     */
    public function deleted(Category $category): void
    {
        $this->clearLocationCache($category->location_id);
    }

    /**
     * Clear category hierarchy cache for a location.
     */
    protected function clearLocationCache(int $locationId): void
    {
        Cache::forget("location.{$locationId}.categories.hierarchy");
    }
}

