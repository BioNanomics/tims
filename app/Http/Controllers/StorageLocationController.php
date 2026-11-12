<?php

namespace App\Http\Controllers;

use App\Models\Location;
use App\Models\StorageLocation;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;

class StorageLocationController extends Controller
{
    /**
     * Display a listing of storage locations for a location.
     */
    public function index(Location $location): Response
    {
        Gate::authorize('manageInventory', $location);

        // Load root storage locations with nested children recursively
        $storageLocations = $location->rootStorageLocations()
            ->with(['children' => function ($query) {
                $query->orderBy('sort_order')->orderBy('name')
                    ->with(['children' => function ($query) {
                        $query->orderBy('sort_order')->orderBy('name')
                            ->with(['children' => function ($query) {
                                $query->orderBy('sort_order')->orderBy('name');
                            }]);
                    }]);
            }])
            ->get();

        return Inertia::render('Locations/StorageLocations/Index', [
            'location' => $location,
            'storageLocations' => $storageLocations,
        ]);
    }

    /**
     * Store a newly created storage location.
     */
    public function store(Request $request, Location $location)
    {
        Gate::authorize('manageInventory', $location);

        $validated = $request->validate([
            'name' => 'required|string|max:255',
            'parent_id' => 'nullable|exists:storage_locations,id',
            'sort_order' => 'nullable|integer',
            'type' => 'nullable|in:bin,robot',
        ]);

        // If parent_id provided, verify it belongs to this location
        if (! empty($validated['parent_id'])) {
            $parent = StorageLocation::findOrFail($validated['parent_id']);
            abort_if($parent->location_id !== $location->id, 404);
        }

        $storageLocation = $location->storageLocations()->create([
            'name' => $validated['name'],
            'parent_id' => $validated['parent_id'] ?? null,
            'sort_order' => $validated['sort_order'] ?? 0,
            'type' => $validated['type'] ?? 'bin',
        ]);

        return back()->with('success', 'Storage location created successfully.');
    }

    /**
     * Update the specified storage location.
     */
    public function update(Request $request, Location $location, StorageLocation $storageLocation)
    {
        Gate::authorize('manageInventory', $location);

        abort_if($storageLocation->location_id !== $location->id, 404);

        $validated = $request->validate([
            'name' => 'required|string|max:255',
            'parent_id' => 'nullable|exists:storage_locations,id',
            'sort_order' => 'nullable|integer',
            'type' => 'nullable|in:bin,robot',
        ]);

        // Prevent setting parent to self or descendant
        if (! empty($validated['parent_id'])) {
            $parent = StorageLocation::findOrFail($validated['parent_id']);
            abort_if($parent->location_id !== $location->id, 404);
            abort_if($parent->id === $storageLocation->id, 422, 'Cannot set parent to self.');

            // Check for circular reference
            $current = $parent;
            while ($current->parent_id) {
                abort_if($current->parent_id === $storageLocation->id, 422, 'Cannot create circular reference.');
                $current = $current->parent;
            }
        }

        $storageLocation->update([
            'name' => $validated['name'],
            'parent_id' => $validated['parent_id'] ?? null,
            'sort_order' => $validated['sort_order'] ?? $storageLocation->sort_order,
            'type' => $validated['type'] ?? $storageLocation->type,
        ]);

        // Update path for this and all descendants
        $storageLocation->updatePathAndDepth();

        return back()->with('success', 'Storage location updated successfully.');
    }

    /**
     * Remove the specified storage location.
     */
    public function destroy(Location $location, StorageLocation $storageLocation)
    {
        Gate::authorize('manageInventory', $location);

        abort_if($storageLocation->location_id !== $location->id, 404);

        // Check if there are items using this storage location
        $itemCount = $storageLocation->items()->count();
        if ($itemCount > 0) {
            return back()->withErrors([
                'storage_location' => "Cannot delete: {$itemCount} item(s) are using this storage location.",
            ]);
        }

        // Check if there are children
        if ($storageLocation->children()->count() > 0) {
            return back()->withErrors([
                'storage_location' => 'Cannot delete: This storage location has child locations. Delete or move them first.',
            ]);
        }

        $storageLocation->delete();

        return back()->with('success', 'Storage location deleted successfully.');
    }

    /**
     * Reorder storage locations via drag and drop.
     */
    public function reorder(Request $request, Location $location)
    {
        Gate::authorize('manageInventory', $location);

        $validated = $request->validate([
            'items' => 'required|array',
            'items.*.id' => 'required|exists:storage_locations,id',
            'items.*.sort_order' => 'required|integer|min:0',
        ]);

        foreach ($validated['items'] as $item) {
            $storageLocation = StorageLocation::find($item['id']);
            if ($storageLocation && $storageLocation->location_id === $location->id) {
                $storageLocation->update(['sort_order' => $item['sort_order']]);
            }
        }

        return response()->json(['success' => true]);
    }

    /**
     * Update the storage location mode for a location.
     */
    public function updateMode(Request $request, Location $location)
    {
        Gate::authorize('manageInventory', $location);

        $validated = $request->validate([
            'storage_location_mode' => 'required|in:freeform,hierarchy,both',
        ]);

        $location->update([
            'storage_location_mode' => $validated['storage_location_mode'],
        ]);

        return back()->with('success', 'Storage location mode updated.');
    }
}
