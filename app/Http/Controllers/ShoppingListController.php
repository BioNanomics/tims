<?php

namespace App\Http\Controllers;

use App\Models\Item;
use App\Models\Location;
use App\Models\ShoppingListItem;
use App\Models\TrustRelationship;
use App\Models\Vendor;
use App\Services\BomImportService;
use App\Services\TrustedShoppingListService;
use App\Services\VendorCartLinkService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;
use League\Csv\Reader;

class ShoppingListController extends Controller
{
    /**
     * Display the shopping list for a location.
     */
    public function index(Location $location): Response
    {
        Gate::authorize('viewShoppingList', $location);

        $shoppingListItems = $location->shoppingListItems()
            ->with(['item.vendors', 'vendor', 'trustedLocation:id,name', 'trustedItem:id', 'addedBy:id,name'])
            ->latest()
            ->get()
            ->map(function ($listItem) {
                // Get product_link from item-vendor pivot if available
                $productLink = null;
                if ($listItem->item && $listItem->vendor_id) {
                    $itemVendor = $listItem->item->vendors->firstWhere('id', $listItem->vendor_id);
                    $productLink = $itemVendor?->pivot?->product_link;
                }

                return [
                    'id' => $listItem->id,
                    'item_id' => $listItem->item_id,
                    'item_name' => $listItem->item_name,
                    'quantity' => $listItem->quantity,
                    // Units per pack from the line's vendor; the page works out packs to order from it.
                    'pack_size' => $listItem->packSize(),
                    'notes' => $listItem->notes,
                    'product_url' => $listItem->product_url,
                    'needed_by' => $listItem->needed_by?->format('Y-m-d'),
                    'vendor' => $listItem->vendor ? [
                        'id' => $listItem->vendor->id,
                        'name' => $listItem->vendor->name,
                        'product_link' => $productLink,
                    ] : null,
                    'trusted_location' => $listItem->trustedLocation?->only(['id', 'name']),
                    // False once the trusted location deletes the item, so it can't be requested.
                    'trusted_item_available' => $listItem->trustedItem !== null,
                    'added_by' => $listItem->addedBy->name,
                    'created_at' => $listItem->created_at,
                ];
            });

        // Only get vendors that have items on the shopping list
        $vendorIds = $location->shoppingListItems()
            ->whereNotNull('vendor_id')
            ->pluck('vendor_id')
            ->unique();

        $vendors = \App\Models\Vendor::whereIn('id', $vendorIds)
            ->orderBy('name')
            ->get(['id', 'name', 'is_global']);

        // Check if there are any items without a vendor
        $hasUnspecifiedVendorItems = $location->shoppingListItems()
            ->whereNull('vendor_id')
            ->whereNull('trusted_location_id')
            ->exists();

        return Inertia::render('Locations/ShoppingList/Index', [
            'location' => $location,
            'shoppingListItems' => $shoppingListItems,
            'vendors' => $vendors,
            'hasUnspecifiedVendorItems' => $hasUnspecifiedVendorItems,
            'can' => [
                'managePurchaseOrders' => Gate::allows('managePurchaseOrders', $location),
                'deleteShoppingListItems' => Gate::allows('deleteShoppingListItems', $location),
            ],
        ]);
    }

    /**
     * Store a new shopping list item.
     */
    public function store(Request $request, Location $location): RedirectResponse
    {
        Gate::authorize('manageShoppingList', $location);

        $validated = $request->validate([
            'item_id' => 'nullable|exists:items,id',
            'item_name' => 'required|string|max:255',
            'quantity' => 'nullable|integer|min:1',
            'notes' => 'nullable|string',
            'product_url' => 'nullable|url|max:500',
            'needed_by' => 'nullable|date',
            'vendor_id' => 'nullable|exists:vendors,id',
        ]);

        // If item_id is provided, verify it belongs to this location
        if (!empty($validated['item_id'])) {
            $item = Item::findOrFail($validated['item_id']);
            abort_if($item->location_id !== $location->id, 403);

            // Use the item's name if not explicitly provided
            if (empty($validated['item_name'])) {
                $validated['item_name'] = $item->name;
            }
        }

        $shoppingListItem = $location->shoppingListItems()->create([
            'item_id' => $validated['item_id'] ?? null,
            'item_name' => $validated['item_name'],
            'quantity' => $validated['quantity'] ?? 1,
            'notes' => $validated['notes'] ?? null,
            'product_url' => $validated['product_url'] ?? null,
            'needed_by' => $validated['needed_by'] ?? null,
            'vendor_id' => $validated['vendor_id'] ?? null,
            'added_by' => auth()->id(),
        ]);

        // Check if item needs urgent notification (needed_by within 7 days)
        if (isset($validated['needed_by'])) {
            $neededByDate = \Carbon\Carbon::parse($validated['needed_by']);
            if ($neededByDate->lte(now()->addDays(7))) {
                // Send urgent notification to location inventory managers and admins
                $recipients = $location->users()
                    ->wherePivotIn('role', ['admin', 'inventory_manager'])
                    ->get();

                if ($recipients->isNotEmpty()) {
                    \Illuminate\Support\Facades\Notification::send(
                        $recipients,
                        new \App\Notifications\UrgentShoppingListItemNotification($shoppingListItem)
                    );
                }
            }
        }

        return redirect()
            ->route('locations.shopping-list.index', $location)
            ->with('success', 'Item added to shopping list.');
    }

    /**
     * Update the quantity of a shopping list item.
     */
    public function update(Request $request, Location $location, ShoppingListItem $shoppingListItem): RedirectResponse
    {
        Gate::authorize('manageShoppingList', $location);

        abort_if($shoppingListItem->location_id !== $location->id, 404);

        $validated = $request->validate([
            'quantity' => 'required|integer|min:0',
        ]);

        // If quantity is 0, delete the item
        if ($validated['quantity'] === 0) {
            $shoppingListItem->delete();

            return redirect()
                ->route('locations.shopping-list.index', $location)
                ->with('success', 'Item removed from shopping list.');
        }

        // Update the quantity
        $shoppingListItem->update([
            'quantity' => $validated['quantity'],
        ]);

        return redirect()
            ->route('locations.shopping-list.index', $location)
            ->with('success', 'Quantity updated.');
    }

    /**
     * Remove an item from the shopping list.
     */
    public function destroy(Location $location, ShoppingListItem $shoppingListItem): RedirectResponse
    {
        Gate::authorize('deleteShoppingListItems', $location);

        abort_if($shoppingListItem->location_id !== $location->id, 404);

        $shoppingListItem->delete();

        return redirect()
            ->route('locations.shopping-list.index', $location)
            ->with('success', 'Item removed from shopping list.');
    }

    /**
     * Add an existing item to the shopping list (from item show page).
     */
    public function addItem(Request $request, Location $location, Item $item): RedirectResponse
    {
        Gate::authorize('manageShoppingList', $location);

        abort_if($item->location_id !== $location->id, 404);

        $validated = $request->validate([
            'quantity' => 'nullable|integer|min:1',
            'notes' => 'nullable|string',
            'product_url' => 'nullable|url|max:500',
            'needed_by' => 'nullable|date',
            'vendor_id' => 'nullable|exists:vendors,id',
        ]);

        // Check if item already exists in shopping list
        $existing = $location->shoppingListItems()
            ->where('item_id', $item->id)
            ->first();

        if ($existing) {
            // Update quantity if already exists
            $existing->quantity += $validated['quantity'] ?? 1;
            $existing->save();

            return redirect()
                ->back()
                ->with('success', 'Shopping list quantity updated.');
        }

        // Determine vendor_id: use provided value, or default to first vendor if not provided
        $vendorId = $validated['vendor_id'] ?? $item->vendors->first()?->id ?? null;

        $location->shoppingListItems()->create([
            'item_id' => $item->id,
            'item_name' => $item->name,
            'quantity' => $validated['quantity'] ?? 1,
            'notes' => $validated['notes'] ?? null,
            'product_url' => $validated['product_url'] ?? null,
            'needed_by' => $validated['needed_by'] ?? null,
            'vendor_id' => $vendorId,
            'added_by' => auth()->id(),
        ]);

        return redirect()
            ->back()
            ->with('success', 'Item added to shopping list.');
    }

    /**
     * Set how many of a trusted location's item are on this team's list (trusted inventory page).
     */
    public function setTrustedItem(Request $request, Location $location, Item $item, TrustedShoppingListService $trustedLines): RedirectResponse
    {
        Gate::authorize('manageShoppingList', $location);
        abort_if($item->location === null, 404);
        Gate::authorize('browseInventory', $item->location);

        // browseInventory passes if any of the user's teams is trusted; this list's team must be.
        abort_unless(TrustRelationship::betweenLocations($location, $item->location)->active()->exists(), 403);

        $validated = $request->validate([
            'quantity' => 'required|integer|min:0|max:1000000',
        ]);

        // A deleted item can only be taken off the list.
        abort_if($item->trashed() && $validated['quantity'] > 0, 404);

        $trustedLines->setQuantity($location, $item, $validated['quantity'], $request->user()->id);

        return redirect()->back();
    }

    /**
     * Resolve a "send to cart" link (or set of links) for a vendor's shopping
     * list items, detecting the vendor's storefront platform on the fly.
     */
    public function cartLink(Request $request, Location $location): JsonResponse
    {
        Gate::authorize('viewShoppingList', $location);

        $validated = $request->validate([
            'vendor_id' => 'required|exists:vendors,id',
        ]);

        $vendor = Vendor::findOrFail($validated['vendor_id']);

        $result = app(VendorCartLinkService::class)->buildForLocationVendor($location, $vendor);

        return response()->json($result);
    }

    /**
     * Import BOM from CSV file.
     */
    public function importBom(Request $request, Location $location): JsonResponse
    {
        Gate::authorize('manageShoppingList', $location);

        $request->validate([
            'file' => 'required|file|mimes:csv,txt|max:2048',
            'items' => 'required|array',
            'items.*.item_id' => 'nullable|exists:items,id',
            'items.*.item_name' => 'required|string|max:255',
            'items.*.quantity' => 'required|integer|min:1',
            'items.*.vendor_id' => 'nullable|exists:vendors,id',
            'items.*.product_url' => 'nullable|url|max:500',
            'items.*.bom_sku' => 'nullable|string|max:255',
            'items.*.bom_description' => 'nullable|string',
            'items.*.notes' => 'nullable|string',
        ]);

        try {
            $service = app(BomImportService::class);
            $result = $service->bulkImport(
                $request->input('items'),
                $location->id,
                auth()->id()
            );

            return response()->json([
                'success' => true,
                'message' => "Successfully imported {$result['count']} items to shopping list.",
                'count' => $result['count'],
                'session_id' => $result['session_id'],
            ]);
        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'message' => 'Error importing items: ' . $e->getMessage(),
            ], 500);
        }
    }
}

