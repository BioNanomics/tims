<?php

namespace App\Http\Controllers;

use App\Models\Item;
use App\Models\Location;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Inertia\Inertia;
use Inertia\Response;

class ItemController extends Controller
{
    /**
     * Display a listing of items for a location.
     */
    public function index(Request $request, Location $location): Response
    {
        Gate::authorize('view', $location);

        $query = $location->items()->with(['categories', 'vendors']);

        // Search
        if ($request->filled('search')) {
            $search = $request->input('search');
            $query->where(function ($q) use ($search) {
                $q->where('name', 'like', "%{$search}%")
                  ->orWhere('sku', 'like', "%{$search}%")
                  ->orWhereHas('vendors', function ($vq) use ($search) {
                      $vq->where('item_vendor.item_number', 'like', "%{$search}%");
                  });
            });
        }

        // Filter by category
        if ($request->filled('category_id')) {
            $query->whereHas('categories', function ($q) use ($request) {
                $q->where('categories.id', $request->input('category_id'));
            });
        }

        // Filter by vendor (now uses the many-to-many relationship)
        if ($request->filled('vendor_id')) {
            $query->whereHas('vendors', function ($q) use ($request) {
                $q->where('vendors.id', $request->input('vendor_id'));
            });
        }

        // Filter by consumable
        if ($request->filled('consumable')) {
            $query->where('consumable', $request->boolean('consumable'));
        }

        // Filter by low stock
        if ($request->boolean('low_stock')) {
            $query->lowStock();
        }

        $items = $query->orderBy('name')->paginate(20);

        return Inertia::render('Locations/Items/Index', [
            'location' => $location,
            'items' => $items,
            'filters' => $request->only(['search', 'category_id', 'vendor_id', 'consumable', 'low_stock']),
            'canManageInventory' => Gate::allows('manageInventory', $location),
        ]);
    }

    /**
     * Show the form for creating a new item.
     */
    public function create(Location $location): Response
    {
        Gate::authorize('manageInventory', $location);

        $categories = $location->categories()->orderBy('name')->get();
        $vendors = \App\Models\Vendor::forLocation($location->id)->orderBy('name')->get();

        return Inertia::render('Locations/Items/Create', [
            'location' => $location,
            'categories' => $categories,
            'vendors' => $vendors,
        ]);
    }

    /**
     * Store a newly created item.
     */
    public function store(Request $request, Location $location)
    {
        Gate::authorize('manageInventory', $location);

        $validated = $request->validate([
            'name' => 'required|string|max:255',
            'sku' => 'nullable|string|max:255',
            'price' => 'nullable|numeric|min:0',
            'quantity_on_hand' => 'required|integer|min:0',
            'restock_threshold' => 'nullable|integer|min:0',
            'consumable' => 'required|boolean',
            'notes' => 'nullable|string',
            'storage_location' => 'nullable|string|max:255',
            'custom_field_values' => 'nullable|array',
            'category_ids' => 'nullable|array',
            'category_ids.*' => 'exists:categories,id',
            'vendors' => 'nullable|array',
            'vendors.*.vendor_id' => 'required|exists:vendors,id',
            'vendors.*.item_number' => 'nullable|string|max:255',
            'vendors.*.product_link' => 'nullable|url',
        ]);

        $item = $location->items()->create($validated);

        if ($request->filled('category_ids')) {
            $item->categories()->attach($request->input('category_ids'));
        }

        // Sync vendors with pivot data
        if ($request->has('vendors')) {
            $vendorData = collect($request->input('vendors'))->mapWithKeys(function ($vendor) {
                return [$vendor['vendor_id'] => [
                    'item_number' => $vendor['item_number'] ?? null,
                    'product_link' => $vendor['product_link'] ?? null,
                ]];
            })->all();
            $item->vendors()->sync($vendorData);
        }

        return redirect()->route('locations.items.index', $location)
            ->with('success', 'Item created successfully.');
    }

    /**
     * Display the specified item.
     */
    public function show(Location $location, Item $item): Response
    {
        Gate::authorize('view', $location);

        abort_if($item->location_id !== $location->id, 404);

        $item->load(['categories', 'activeCheckouts.user', 'vendors']);

        return Inertia::render('Locations/Items/Show', [
            'location' => $location,
            'item' => $item,
            'canManageInventory' => Gate::allows('manageInventory', $location),
            'canAdjustStock' => Gate::allows('adjustStock', $location),
        ]);
    }

    /**
     * Show the form for editing the specified item.
     */
    public function edit(Location $location, Item $item): Response
    {
        Gate::authorize('manageInventory', $location);

        abort_if($item->location_id !== $location->id, 404);

        $item->load(['categories', 'vendors']);
        $categories = $location->categories()->orderBy('name')->get();
        $vendors = \App\Models\Vendor::forLocation($location->id)->orderBy('name')->get();

        return Inertia::render('Locations/Items/Edit', [
            'location' => $location,
            'item' => $item,
            'categories' => $categories,
            'vendors' => $vendors,
        ]);
    }

    /**
     * Update the specified item.
     */
    public function update(Request $request, Location $location, Item $item)
    {
        Gate::authorize('manageInventory', $location);

        abort_if($item->location_id !== $location->id, 404);

        $validated = $request->validate([
            'name' => 'required|string|max:255',
            'sku' => 'nullable|string|max:255',
            'price' => 'nullable|numeric|min:0',
            'quantity_on_hand' => 'required|integer|min:0',
            'restock_threshold' => 'nullable|integer|min:0',
            'consumable' => 'required|boolean',
            'notes' => 'nullable|string',
            'storage_location' => 'nullable|string|max:255',
            'custom_field_values' => 'nullable|array',
            'category_ids' => 'nullable|array',
            'category_ids.*' => 'exists:categories,id',
            'vendors' => 'nullable|array',
            'vendors.*.vendor_id' => 'required|exists:vendors,id',
            'vendors.*.item_number' => 'nullable|string|max:255',
            'vendors.*.product_link' => 'nullable|url',
        ]);

        $item->update($validated);

        if ($request->has('category_ids')) {
            $item->categories()->sync($request->input('category_ids'));
        }

        // Sync vendors with pivot data
        if ($request->has('vendors')) {
            $vendorData = collect($request->input('vendors'))->mapWithKeys(function ($vendor) {
                return [$vendor['vendor_id'] => [
                    'item_number' => $vendor['item_number'] ?? null,
                    'product_link' => $vendor['product_link'] ?? null,
                ]];
            })->all();
            $item->vendors()->sync($vendorData);
        } else {
            $item->vendors()->detach();
        }

        return redirect()->route('locations.items.show', [$location, $item])
            ->with('success', 'Item updated successfully.');
    }

    /**
     * Remove the specified item (soft delete).
     */
    public function destroy(Location $location, Item $item)
    {
        Gate::authorize('manageInventory', $location);

        abort_if($item->location_id !== $location->id, 404);

        $item->delete();

        return redirect()->route('locations.items.index', $location)
            ->with('success', 'Item deleted successfully.');
    }

    /**
     * Adjust the quantity of an item.
     * Only admin+ roles can adjust stock levels.
     */
    public function adjust(Request $request, Location $location, Item $item)
    {
        Gate::authorize('adjustStock', $location);

        abort_if($item->location_id !== $location->id, 404);

        $validated = $request->validate([
            'amount' => 'required|integer',
            'reason' => 'nullable|string|max:255',
        ]);

        // Check if item was above threshold before adjustment
        $wasAboveThreshold = !$item->isLowStock();

        $item->adjustQuantity($validated['amount'], $validated['reason'] ?? null);

        // Refresh to get updated quantity
        $item->refresh();

        // If item crossed into low stock, send notifications to location managers
        if ($wasAboveThreshold && $item->isLowStock()) {
            $managersAndOwners = $location->users()
                ->wherePivotIn('role', ['owner', 'co_owner', 'admin', 'inventory_manager'])
                ->get();

            foreach ($managersAndOwners as $member) {
                $member->notify(new \App\Notifications\LowStockNotification($item));
            }
        }

        return redirect()->route('locations.items.show', [$location, $item])
            ->with('success', 'Quantity adjusted successfully.');
    }

    /**
     * Upload a photo for an item.
     */
    public function uploadPhoto(Request $request, Location $location, Item $item)
    {
        Gate::authorize('manageInventory', $location);

        abort_if($item->location_id !== $location->id, 404);

        $request->validate([
            'photo' => 'required|image|max:5120', // 5MB max
        ]);

        // Delete old photo if exists
        if ($item->photo_path && Storage::disk('public')->exists($item->photo_path)) {
            Storage::disk('public')->delete($item->photo_path);
        }

        $path = $request->file('photo')->store('items', 'public');
        $item->update(['photo_path' => $path]);

        return redirect()->route('locations.items.show', [$location, $item])
            ->with('success', 'Photo uploaded successfully.');
    }
}
