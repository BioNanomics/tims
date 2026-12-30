<?php

namespace App\Http\Controllers;

use App\Models\Category;
use App\Models\Item;
use App\Models\Location;
use App\Models\ShoppingListItem;
use App\Models\StorageLocation;
use App\Models\TrustRelationship;
use App\Services\CategoryHierarchyService;
use App\Services\CustomFieldFilterService;
use App\Services\FilterMetadataService;
use App\Services\SearchSynonymService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;

class TrustedInventoryController extends Controller
{
    public function __construct(
        protected CategoryHierarchyService $categoryHierarchy,
    ) {}

    /**
     * Display the inventory of a trusted location (read-only).
     */
    public function index(Request $request, Location $trustedLocation): Response
    {
        Gate::authorize('browseInventory', $trustedLocation);

        // Get user's locations that have an active trust relationship with the trusted location
        $user = $request->user();
        $currentUserLocations = $this->getUserLocationsWithTrust($user, $trustedLocation);

        // Eager load relationships needed for display
        $query = $trustedLocation->items()->with([
            'categories',
            'vendors',
            'storageLocations',
            'activeCheckouts',
            'outgoingTransferItems' => Item::pendingOutgoingTransferItemsEagerLoadConstraint(),
        ]);

        // Search across name, SKU, and description with fuzzy matching
        if ($request->filled('search')) {
            SearchSynonymService::applySearch($query, $request->input('search'), ['name', 'sku', 'notes'], [
                'vendors' => ['item_vendor.item_number', 'item_vendor.vendor_sku'],
            ]);
        }

        // Filter by multiple categories (OR logic) - includes items from descendant categories
        if ($request->filled('category_ids')) {
            $categoryIds = (array) $request->input('category_ids');
            $expandedCategoryIds = Category::expandWithDescendants($categoryIds);
            $query->whereHas('categories', function ($q) use ($expandedCategoryIds) {
                $q->whereIn('categories.id', $expandedCategoryIds);
            });
        }

        // Filter by multiple vendors (OR logic)
        if ($request->filled('vendor_ids')) {
            $vendorIds = (array) $request->input('vendor_ids');
            $query->whereHas('vendors', function ($q) use ($vendorIds) {
                $q->whereIn('vendors.id', $vendorIds);
            });
        }

        // Filter by multiple storage locations (OR logic) - includes items from descendant locations
        if ($request->filled('storage_location_ids')) {
            $storageLocationIds = (array) $request->input('storage_location_ids');
            $expandedStorageLocationIds = StorageLocation::expandWithDescendants($storageLocationIds);
            $query->whereHas('storageLocations', function ($q) use ($expandedStorageLocationIds) {
                $q->whereIn('storage_locations.id', $expandedStorageLocationIds);
            });
        }

        // Filter by consumable type
        if ($request->filled('consumable')) {
            $consumable = $request->input('consumable');
            if ($consumable !== '' && $consumable !== 'all') {
                $query->where('consumable', $consumable === 'true' || $consumable === '1' || $consumable === true);
            }
        }

        // Filter by low stock
        if ($request->boolean('low_stock')) {
            $query->lowStock();
        }

        // Filter to hide items with no available quantity
        // Default to true (hide items with no available quantity) unless explicitly set to false
        $hideNoAvailable = $request->boolean('hide_no_available', true);

        if ($hideNoAvailable) {
            $query->where('quantity_on_hand', '>', 0);
        }

        // Get categories with hierarchy for filtering
        $categories = $this->categoryHierarchy->forLocation($trustedLocation);

        // Filter by custom fields (AND logic - all conditions must match)
        if ($request->filled('custom_fields')) {
            $customFieldFilters = CustomFieldFilterService::parseFilters($request->input('custom_fields'));
            (new CustomFieldFilterService)->apply($query, $customFieldFilters, $trustedLocation, $categories);
        }

        // Get total count before pagination for "X of Y items" display
        $totalCount = $trustedLocation->items()->count();
        $filteredCount = $query->count();

        // Compute filtered metadata for dynamic filter options
        $filterMetadataService = new FilterMetadataService;
        $filteredMetadata = $filterMetadataService->computeFilteredMetadata($query, $trustedLocation, $categories);

        $items = $query->orderBy('name')->paginate(20)->withQueryString();

        Item::precomputeOnOrderQuantities($items->getCollection());
        $items->through(fn (Item $item) => $this->itemData($item));

        // Use filtered metadata for vendors and storage locations
        $vendors = $filteredMetadata['vendors'];
        $storageLocations = $filteredMetadata['storageLocations'];
        $filteredCategories = $filteredMetadata['categories'];

        // Build custom field definitions from filtered categories with metadata
        $customFieldDefinitions = $filterMetadataService->buildCustomFieldDefinitions(
            $filteredCategories,
            $filteredMetadata['customFieldOptions']
        );

        // Build filters array with actual values used
        $filters = $request->only(['search', 'category_ids', 'vendor_ids', 'storage_location_ids', 'consumable', 'low_stock', 'custom_fields']);
        $filters['hide_no_available'] = $hideNoAvailable;

        return Inertia::render('TrustedInventory/Index', [
            'trustedLocation' => [
                'id' => $trustedLocation->id,
                'name' => $trustedLocation->name,
            ],
            'items' => $items,
            'filters' => $filters,
            'categories' => $filteredCategories,
            'vendors' => $vendors,
            'storageLocations' => $storageLocations,
            'storageLocationMode' => $trustedLocation->storage_location_mode,
            'customFieldDefinitions' => $customFieldDefinitions,
            'totalCount' => $totalCount,
            'filteredCount' => $filteredCount,
            // Teams whose shopping list this location's items can be added to
            'currentUserLocations' => $currentUserLocations,
            'shoppingListLines' => fn () => $this->shoppingListLines($trustedLocation, array_column($currentUserLocations, 'id')),
        ]);
    }

    /**
     * The item fields this page uses (see the Item interface in TrustedInventory/Index.vue).
     *
     * @return array<string, mixed>
     */
    private function itemData(Item $item): array
    {
        return [
            ...$item->only([
                'id',
                'name',
                'sku',
                'quantity_on_hand',
                'restock_threshold',
                'price',
                'consumable',
                'checked_out_quantity',
                'pending_transfer_quantity',
                'available_quantity',
                'on_order_quantity',
                'storage_location',
            ]),
            'categories' => $item->categories->map->only(['id', 'name']),
            'storage_locations' => $item->storageLocations->map->only(['id', 'name', 'path']),
            'vendors' => $item->vendors->map(fn ($vendor) => [
                ...$vendor->only(['id', 'name', 'is_global']),
                'pivot' => $vendor->pivot->only(['item_number', 'vendor_sku', 'product_link', 'preference']),
            ]),
        ];
    }

    /**
     * This location's items already on the user's teams' shopping lists.
     *
     * @param  int[]  $locationIds
     * @return \Illuminate\Support\Collection<int, array<string, mixed>>
     */
    private function shoppingListLines(Location $trustedLocation, array $locationIds): \Illuminate\Support\Collection
    {
        return ShoppingListItem::whereIn('location_id', $locationIds)
            ->where('trusted_location_id', $trustedLocation->id)
            ->whereNotNull('trusted_item_id')
            ->with('trustedItem:id')
            ->orderBy('id')
            ->get()
            ->map(fn (ShoppingListItem $line) => [
                ...$line->only(['location_id', 'trusted_item_id', 'item_name', 'quantity']),
                // False once this location deletes the item: it can only be taken off the list.
                'available' => $line->trustedItem !== null,
            ]);
    }

    /**
     * Get user's locations that have an active trust relationship with the trusted location.
     *
     * @param  \App\Models\User  $user
     * @return array<int, array{id: int, name: string}>
     */
    private function getUserLocationsWithTrust($user, Location $trustedLocation): array
    {
        if (! $user) {
            return [];
        }

        $userLocations = $user->activeLocations()->get();

        $result = [];

        foreach ($userLocations as $location) {
            // Check if there's an active trust relationship between this location and the trusted location
            $hasTrust = TrustRelationship::betweenLocations($location, $trustedLocation)
                ->active()
                ->exists();

            if ($hasTrust) {
                $result[] = [
                    'id' => $location->id,
                    'name' => $location->name,
                ];
            }
        }

        return $result;
    }
}
