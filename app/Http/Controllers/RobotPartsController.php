<?php

namespace App\Http\Controllers;

use App\Models\Location;
use App\Models\StorageLocation;
use App\Queries\RobotAllocationQuery;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;

class RobotPartsController extends Controller
{
    /**
     * List a team's robots with the quantity and cost of parts on each.
     */
    public function index(Location $location, RobotAllocationQuery $query): Response
    {
        Gate::authorize('view', $location);

        return Inertia::render('Locations/Robots/Index', [
            'location' => $location->only(['id', 'name']),
            'robots' => $query->robots($location),
        ]);
    }

    /**
     * Show every part on a robot (including its nested locations) with costs.
     */
    public function show(Location $location, StorageLocation $storageLocation, RobotAllocationQuery $query): Response
    {
        Gate::authorize('view', $location);

        abort_if($storageLocation->location_id !== $location->id, 404);
        abort_unless($storageLocation->isRobot(), 404);

        $summary = $query->summary($storageLocation);
        $canCheckoutItems = Gate::allows('checkoutItems', $location);

        // For "Take off" on each part: where each item is kept outside robots, and the team's
        // storage locations.
        $itemStorageLocations = [];
        $spareStorageLocations = [];
        if ($canCheckoutItems) {
            $itemStorageLocations = DB::table('item_storage_location')
                ->join('storage_locations', 'storage_locations.id', '=', 'item_storage_location.storage_location_id')
                ->whereIn('item_storage_location.item_id', $summary['parts']->pluck('item_id')->unique())
                ->where('storage_locations.type', '!=', StorageLocation::TYPE_ROBOT)
                ->get(['item_storage_location.item_id', 'storage_locations.id', 'storage_locations.path', 'item_storage_location.quantity'])
                ->groupBy('item_id')
                ->map(fn ($rows) => $rows->map(fn ($row) => [
                    'id' => (int) $row->id,
                    'path' => $row->path,
                    'quantity' => (int) $row->quantity,
                ])->values());

            $spareStorageLocations = $location->storageLocations()
                ->where('type', '!=', StorageLocation::TYPE_ROBOT)
                ->orderBy('path')
                ->get(['id', 'path'])
                ->map(fn ($spare) => $spare->only(['id', 'path']));
        }

        return Inertia::render('Locations/Robots/Show', [
            'location' => $location->only(['id', 'name']),
            'robot' => $storageLocation->only(['id', 'name', 'path']),
            'summary' => $summary,
            'canCheckoutItems' => $canCheckoutItems,
            'itemStorageLocations' => $itemStorageLocations,
            'spareStorageLocations' => $spareStorageLocations,
        ]);
    }
}
