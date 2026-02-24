<?php

namespace Tests\Unit\Observers;

use App\Models\Location;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Tests\TestCase;

class CategoryObserverTest extends TestCase
{
    use RefreshDatabase;

    public function test_created_clears_location_cache(): void
    {
        $location = Location::factory()->create();

        Cache::spy();

        $category = $location->categories()->create([
            'name' => 'Test Category',
        ]);

        Cache::shouldHaveReceived('forget')
            ->with("location.{$location->id}.categories.hierarchy");
    }

    public function test_updated_clears_location_cache(): void
    {
        $location = Location::factory()->create();

        $category = $location->categories()->create([
            'name' => 'Test Category',
        ]);

        Cache::spy();

        $category->update(['name' => 'Updated Category']);

        Cache::shouldHaveReceived('forget')
            ->with("location.{$location->id}.categories.hierarchy");
    }

    public function test_deleted_clears_location_cache(): void
    {
        $location = Location::factory()->create();

        $category = $location->categories()->create([
            'name' => 'Test Category',
        ]);

        Cache::spy();

        $category->delete();

        Cache::shouldHaveReceived('forget')
            ->with("location.{$location->id}.categories.hierarchy");
    }
}
