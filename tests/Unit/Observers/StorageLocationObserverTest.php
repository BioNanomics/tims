<?php

namespace Tests\Unit\Observers;

use App\Models\Location;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Tests\TestCase;

class StorageLocationObserverTest extends TestCase
{
    use RefreshDatabase;

    public function test_created_clears_location_cache(): void
    {
        $location = Location::factory()->create();

        Cache::spy();

        $storageLocation = $location->storageLocations()->create([
            'name' => 'Warehouse A',
        ]);

        Cache::shouldHaveReceived('forget')
            ->with("location.{$location->id}.storage_locations.tree");
    }

    public function test_updated_clears_location_cache(): void
    {
        $location = Location::factory()->create();

        $storageLocation = $location->storageLocations()->create([
            'name' => 'Warehouse A',
        ]);

        Cache::spy();

        $storageLocation->update(['name' => 'Updated Warehouse']);

        Cache::shouldHaveReceived('forget')
            ->with("location.{$location->id}.storage_locations.tree");
    }

    public function test_deleted_clears_location_cache(): void
    {
        $location = Location::factory()->create();

        $storageLocation = $location->storageLocations()->create([
            'name' => 'Warehouse A',
        ]);

        Cache::spy();

        $storageLocation->delete();

        Cache::shouldHaveReceived('forget')
            ->with("location.{$location->id}.storage_locations.tree");
    }
}
