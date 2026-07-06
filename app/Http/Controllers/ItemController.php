<?php

namespace App\Http\Controllers;

use App\Http\Requests\StoreItemRequest;
use App\Http\Requests\UpdateItemRequest;
use App\Models\Category;
use App\Models\Item;
use App\Models\ItemHistory;
use App\Models\Location;
use App\Models\StorageLocation;
use App\Services\CategoryHierarchyService;
use App\Services\CustomFieldFilterService;
use App\Services\CustomFieldValidationService;
use App\Services\FilterMetadataService;
use App\Services\ItemCloneService;
use App\Services\ItemImportService;
use App\Services\SearchSynonymService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use League\Csv\Writer;
use Symfony\Component\HttpFoundation\StreamedResponse;

class ItemController extends Controller
{
    /**
     * Maximum number of unique values to display in a filter dropdown.
     * If a field has more unique values than this, it will use a range/search filter instead.
     */
    private const MAX_UNIQUE_VALUES_FOR_FILTER_LIST = 15;
    private const INVENTORY_AGE_FILTERS = [30, 90, 180, 365];

    public function __construct(
        protected CategoryHierarchyService $categoryHierarchy,
        protected CustomFieldValidationService $customFieldValidation,
    ) {}

    /**
     * Display a listing of items for a location.
     */
    public function index(Request $request, Location $location): Response
    {
        Gate::authorize('view', $location);

        return Inertia::render('Locations/Items/Index', $this->getItemIndexProps($request, $location));
    }

    /**
     * Display the bulk inventory count page for a location.
     */
    public function inventory(Request $request, Location $location): Response
    {
        Gate::authorize('manageInventory', $location);

        return Inertia::render('Locations/Items/Inventory', $this->getItemIndexProps(
            $request,
            $location,
            fn (Builder $query) => $query->with('storageLocations'),
            false
        ));
    }

    /**
     * Store bulk inventory count results.
     */
    public function storeInventory(Request $request, Location $location)
    {
        Gate::authorize('manageInventory', $location);

        $validated = $request->validate([
            'counts' => 'required|array|min:1',
            'counts.*' => 'nullable|integer|min:0',
        ]);

        $counts = collect($validated['counts'])
            ->filter(fn ($value) => $value !== null && $value !== '')
            ->mapWithKeys(fn ($value, $itemId) => [(int) $itemId => (int) $value]);

        if ($counts->isEmpty()) {
            throw ValidationException::withMessages([
                'counts' => 'Enter at least one counted quantity before saving.',
            ]);
        }

        $changedItems = collect();

        DB::transaction(function () use ($counts, $location, &$changedItems) {
            $items = Item::query()
                ->where('location_id', $location->id)
                ->whereIn('id', $counts->keys())
                ->lockForUpdate()
                ->get()
                ->keyBy('id');

            if ($items->count() !== $counts->count()) {
                throw ValidationException::withMessages([
                    'counts' => 'One or more submitted items do not belong to this location.',
                ]);
            }

            foreach ($counts as $itemId => $countedQuantity) {
                /** @var \App\Models\Item $item */
                $item = $items->get($itemId);
                $previousQuantityOnHand = $item->quantity_on_hand;
                $checkedOutQuantity = $item->activeCheckouts()->affectsQuantity()->sum('quantity');
                $newQuantityOnHand = $countedQuantity + $checkedOutQuantity;
                $quantityChange = $newQuantityOnHand - $previousQuantityOnHand;

                $item->update(['quantity_on_hand' => $newQuantityOnHand]);

                ItemHistory::log(
                    $item,
                    'inventory_count',
                    Auth::user(),
                    $quantityChange,
                    "Inventory count: Quantity on Hand {$previousQuantityOnHand} -> {$newQuantityOnHand}; Counted Quantity {$countedQuantity}; Checked Out {$checkedOutQuantity}.",
                    [
                        'previous_quantity_on_hand' => $previousQuantityOnHand,
                        'counted_quantity' => $countedQuantity,
                        'checked_out_quantity' => $checkedOutQuantity,
                        'new_quantity_on_hand' => $newQuantityOnHand,
                        'quantity_change' => $quantityChange,
                    ]
                );

                if ($quantityChange !== 0) {
                    $changedItems->push($item);
                }
            }
        });

        $changedItems->each(fn (Item $item) => $item->checkAndNotifyLowStock());

        return back()->with('success', 'Inventory counts saved successfully.');
    }

    /**
     * Search items for autocomplete (used in purchase orders, etc.).
     * Returns JSON with matching items from the location's inventory.
     */
    public function search(Request $request, Location $location)
    {
        Gate::authorize('manageInventory', $location);

        $request->validate([
            'query' => 'required|string|min:1|max:255',
        ]);

        $query = $request->input('query');

        // Search items in this location with fuzzy matching
        $items = $location->items();

        SearchSynonymService::applySearch($items, $query, ['name', 'sku', 'notes'], [
            'vendors' => ['item_vendor.item_number', 'item_vendor.vendor_sku'],
        ]);

        $items = $items->orderBy('name')
            ->limit(15)
            ->get(['id', 'name', 'sku', 'quantity_on_hand', 'cost']);

        // Format results for autocomplete
        $results = $items->map(function ($item) {
            return [
                'id' => $item->id,
                'name' => $item->name,
                'sku' => $item->sku,
                'quantity_on_hand' => $item->quantity_on_hand,
                'cost' => $item->cost,
            ];
        });

        return response()->json(['results' => $results]);
    }

    /**
     * Search items that can be cloned into this location (trusted partners with inventory browsing, or items linked to approved global vendors).
     */
    public function cloneSearch(Request $request, Location $location): \Illuminate\Http\JsonResponse
    {
        Gate::authorize('manageInventory', $location);

        $validated = $request->validate([
            'q' => 'required|string|min:2|max:255',
            'limit' => 'sometimes|integer|min:1|max:50',
        ]);

        $service = new ItemCloneService;
        $items = $service->search(
            $location,
            $validated['q'],
            $validated['limit'] ?? 25
        );

        return response()->json(['items' => $items]);
    }

    /**
     * Check if a likely duplicate already exists in this location.
     * Duplicate signals:
     *  - exact same name + SKU
     *  - same name + same vendor item number
     */
    public function duplicateCheck(Request $request, Location $location): \Illuminate\Http\JsonResponse
    {
        Gate::authorize('manageInventory', $location);

        $validated = $request->validate([
            'name' => 'required|string|max:255',
            'sku' => 'nullable|string|max:255',
            'vendor_item_numbers' => 'nullable|array',
            'vendor_item_numbers.*' => 'nullable|string|max:255',
        ]);

        $name = mb_strtolower(trim($validated['name']));
        $sku = isset($validated['sku']) ? mb_strtolower(trim((string) $validated['sku'])) : '';
        $vendorItemNumbers = collect($validated['vendor_item_numbers'] ?? [])
            ->map(fn ($v) => mb_strtolower(trim((string) $v)))
            ->filter(fn ($v) => $v !== '')
            ->unique()
            ->values()
            ->all();

        if ($name === '') {
            return response()->json(['has_duplicates' => false, 'candidates' => []]);
        }

        $items = $location->items()
            ->with('vendors')
            ->where(function ($query) use ($name, $sku, $vendorItemNumbers) {
                if ($sku !== '') {
                    $query->where(function ($q) use ($name, $sku) {
                        $q->whereRaw('LOWER(items.name) = ?', [$name])
                            ->whereRaw('LOWER(COALESCE(items.sku, "")) = ?', [$sku]);
                    });
                }

                if ($vendorItemNumbers !== []) {
                    $query->orWhere(function ($q) use ($name, $vendorItemNumbers) {
                        $q->whereRaw('LOWER(items.name) = ?', [$name])
                            ->whereHas('vendors', function ($vq) use ($vendorItemNumbers) {
                                $vq->whereIn(\DB::raw('LOWER(item_vendor.item_number)'), $vendorItemNumbers);
                            });
                    });
                }
            })
            ->orderBy('name')
            ->limit(10)
            ->get();

        $candidates = $items->map(function (Item $item) use ($name, $sku, $vendorItemNumbers, $location) {
            $reasons = [];
            $itemName = mb_strtolower(trim((string) $item->name));
            $itemSku = mb_strtolower(trim((string) ($item->sku ?? '')));

            if ($sku !== '' && $itemName === $name && $itemSku === $sku) {
                $reasons[] = 'same_name_and_sku';
            }

            if ($vendorItemNumbers !== [] && $itemName === $name) {
                $matchesVendorItemNumber = $item->vendors->contains(function ($vendor) use ($vendorItemNumbers) {
                    $number = mb_strtolower(trim((string) ($vendor->pivot?->item_number ?? '')));

                    return $number !== '' && in_array($number, $vendorItemNumbers, true);
                });
                if ($matchesVendorItemNumber) {
                    $reasons[] = 'same_name_and_vendor_item_number';
                }
            }

            return [
                'id' => $item->id,
                'name' => $item->name,
                'sku' => $item->sku,
                'show_url' => route('locations.items.show', [$location->id, $item->id]),
                'reasons' => $reasons,
            ];
        })->filter(fn ($c) => $c['reasons'] !== [])->values();

        return response()->json([
            'has_duplicates' => $candidates->isNotEmpty(),
            'candidates' => $candidates,
        ]);
    }

    /**
     * Export items to CSV with all active filters applied.
     */
    public function export(Request $request, Location $location): StreamedResponse
    {
        Gate::authorize('manageInventory', $location);

        // Build the same query as index() but without pagination
        $query = $location->items()->with([
            'categories',
            'vendors',
            'storageLocations',
        ]);

        // Apply search filter
        if ($request->filled('search')) {
            $search = $this->customFieldValidation->normalizeQuotes($request->input('search'));
            $query->where(function ($q) use ($search) {
                $q->whereRaw('LOWER(name) LIKE ?', ["%{$search}%"])
                    ->orWhereRaw('LOWER(sku) LIKE ?', ["%{$search}%"])
                    ->orWhereRaw('LOWER(notes) LIKE ?', ["%{$search}%"])
                    ->orWhereHas('vendors', function ($vendorQuery) use ($search) {
                        $vendorQuery->whereRaw('LOWER(vendor_item_number) LIKE ?', ["%{$search}%"]);
                    });
            });
        }

        // Apply category filter (with descendants)
        if ($request->filled('category_ids')) {
            $categoryIds = (array) $request->input('category_ids');
            // Expand category IDs to include all descendant categories
            $expandedCategoryIds = Category::expandWithDescendants($categoryIds);
            $query->whereHas('categories', function ($q) use ($expandedCategoryIds) {
                $q->whereIn('categories.id', $expandedCategoryIds);
            });
        }

        // Apply vendor filter
        if ($request->filled('vendor_ids')) {
            $vendorIds = (array) $request->input('vendor_ids');
            $query->whereHas('vendors', function ($q) use ($vendorIds) {
                $q->whereIn('vendors.id', $vendorIds);
            });
        }

        // Apply storage location filter (with descendants)
        if ($request->filled('storage_location_ids')) {
            $storageLocationIds = (array) $request->input('storage_location_ids');
            // Expand storage location IDs to include all descendant locations
            $expandedStorageLocationIds = StorageLocation::expandWithDescendants($storageLocationIds);
            $query->whereHas('storageLocations', function ($q) use ($expandedStorageLocationIds) {
                $q->whereIn('storage_locations.id', $expandedStorageLocationIds);
            });
        }

        // Apply consumable filter
        if ($request->filled('consumable')) {
            $consumable = $request->input('consumable');
            if ($consumable !== '' && $consumable !== 'all') {
                $query->where('consumable', $consumable === 'true' || $consumable === '1' || $consumable === true);
            }
        }

        // Apply low stock filter
        if ($request->boolean('low_stock')) {
            $query->lowStock();
        }

        // Apply low available stock filter
        if ($request->boolean('low_available_stock')) {
            $query->lowAvailableStockAgainstThreshold();
        }

        // Apply custom field filters
        if ($request->filled('custom_fields')) {
            $customFieldFilters = CustomFieldFilterService::parseFilters($request->input('custom_fields'));
            $categories = $this->categoryHierarchy->forLocation($location);
            (new CustomFieldFilterService)->apply($query, $customFieldFilters, $location, $categories);
        }

        // Get all items (no pagination)
        $items = $query->orderBy('name')->get();

        // Generate CSV
        $importService = new ItemImportService;
        $headers = array_keys(ItemImportService::IMPORTABLE_FIELDS);
        $customFieldHeaders = $importService->getCustomFieldHeaders($location);
        $allHeaders = array_merge($headers, $customFieldHeaders);

        $csv = Writer::createFromString('');
        $csv->insertOne($allHeaders);

        // Add each item as a row
        foreach ($items as $item) {
            // Get first vendor for vendor-specific fields
            $firstVendor = $item->vendors->first();

            $row = [
                $item->name,
                $item->sku ?? '',
                $item->price !== null ? number_format($item->price, 2, '.', '') : '',
                $item->cost !== null ? number_format($item->cost, 2, '.', '') : '',
                $item->quantity_on_hand ?? '',
                $item->restock_threshold ?? '',
                $item->consumable ? 'true' : 'false',
                $item->notes ?? '',
                $item->storage_location ?? '',
                $item->categories->pluck('name')->implode(', '),
                $firstVendor ? $firstVendor->name : '',
                $firstVendor ? ($firstVendor->pivot->item_number ?? '') : '',
                $firstVendor ? ($firstVendor->pivot->vendor_sku ?? '') : '',
                $firstVendor ? ($firstVendor->pivot->product_link ?? '') : '',
                $firstVendor ? ($firstVendor->pivot->preference ?? '') : '',
            ];

            // Add custom field values
            foreach ($customFieldHeaders as $header) {
                $fieldName = str_replace('custom:', '', $header);
                $value = $item->custom_field_values[$fieldName] ?? '';

                // Format value for CSV export
                if (is_array($value)) {
                    // Convert arrays (multiselect fields) to comma-separated strings
                    $sorted = $value;
                    sort($sorted);
                    $value = implode(', ', $sorted);
                } elseif (is_bool($value)) {
                    // Format boolean values
                    $value = $value ? 'true' : 'false';
                } elseif ($value === null) {
                    $value = '';
                }

                $row[] = $value;
            }

            $csv->insertOne($row);
        }

        $csvContent = $csv->toString();
        $filename = 'items-export-'.str_replace(' ', '-', strtolower($location->name)).'-'.date('Y-m-d').'.csv';

        return response()->streamDownload(function () use ($csvContent) {
            echo $csvContent;
        }, $filename, [
            'Content-Type' => 'text/csv',
        ]);
    }

    /**
     * Show the form for creating a new item.
     */
    public function create(Request $request, Location $location): Response
    {
        Gate::authorize('manageInventory', $location);

        // Cache categories with hierarchy for 1 hour
        $categories = Cache::remember(
            "location.{$location->id}.categories.hierarchy",
            3600,
            fn () => $this->categoryHierarchy->forLocation($location)
        );

        $vendors = \App\Models\Vendor::forLocation($location->id)->orderBy('name')->get();

        $storageLocations = $location->getCachedStorageLocationTree();

        return Inertia::render('Locations/Items/Create', [
            'location' => $location,
            'categories' => $categories,
            'vendors' => $vendors,
            'storageLocations' => $storageLocations,
            'storageLocationMode' => $location->storage_location_mode,
            'canCreateVendor' => Gate::allows('createVendor', $location),
            'returnUrl' => $request->query('returnUrl', route('locations.items.index', $location->id)),
        ]);
    }

    /**
     * Store a newly created item.
     */
    public function store(StoreItemRequest $request, Location $location)
    {
        $validated = $request->validated();

        // Validate storage_location_ids belong to this location
        $storageLocationIds = $request->input('storage_location_ids', []);
        if (! empty($storageLocationIds)) {
            $validStorageLocations = \App\Models\StorageLocation::whereIn('id', $storageLocationIds)
                ->where('location_id', $location->id)
                ->pluck('id')
                ->toArray();
            if (count($validStorageLocations) !== count($storageLocationIds)) {
                return back()->withErrors(['storage_location_ids' => 'One or more invalid storage locations selected.'])->withInput();
            }
        }

        // Validate custom fields against category definitions
        $categoryIds = $request->input('category_ids', []);
        $customFieldValues = $request->input('custom_field_values', []);
        $customFieldErrors = $this->customFieldValidation->validate($categoryIds, $customFieldValues);

        if (! empty($customFieldErrors)) {
            return back()->withErrors($customFieldErrors)->withInput();
        }

        // Normalize custom field values (e.g., convert boolean-like values to actual booleans)
        $validated['custom_field_values'] = $this->customFieldValidation->normalize($categoryIds, $customFieldValues);

        $item = $location->items()->create($validated);

        if ($request->filled('category_ids')) {
            $item->categories()->attach($request->input('category_ids'));
        }

        // Sync storage locations
        if (! empty($storageLocationIds)) {
            $item->storageLocations()->sync($storageLocationIds);
        }

        // Sync vendors with pivot data
        if ($request->has('vendors')) {
            $vendorData = collect($request->input('vendors'))->mapWithKeys(function ($vendor) {
                return [$vendor['vendor_id'] => [
                    'item_number' => $vendor['item_number'] ?? null,
                    'vendor_sku' => $vendor['vendor_sku'] ?? null,
                    'product_link' => $vendor['product_link'] ?? null,
                    'preference' => $vendor['preference'] ?? null,
                ]];
            })->all();
            $item->vendors()->sync($vendorData);
        }

        // Log item creation in history
        ItemHistory::log(
            $item,
            'created',
            Auth::user(),
            $item->quantity_on_hand,
            'Item created'
        );

        // Get returnUrl from request, fallback to items index
        $returnUrl = $request->query('returnUrl', route('locations.items.index', $location));

        return redirect($returnUrl)
            ->with('success', 'Item created successfully.');
    }

    /**
     * Display the specified item.
     */
    public function show(Request $request, Location $location, Item $item): Response
    {
        Gate::authorize('view', $location);

        abort_if($item->location_id !== $location->id, 404);

        // Load categories with custom_fields for proper ordering of custom field values
        // Also load relationships needed for available_quantity calculation
        $item->load([
            'categories:id,name,custom_fields',
            'activeCheckouts.user',
            'activeCheckouts.borrowingLocation',
            'vendors',
            'storageLocations',
            'outgoingTransferItems' => Item::pendingOutgoingTransferItemsEagerLoadConstraint(),
        ]);

        // Check if user can view transaction history (inventory_manager+ role or global admin)
        $canViewHistory = Auth::user()->isAdmin() || $location->userHasRole(Auth::user(), 'inventory_manager');

        // Load transaction history only for users with inventory_manager+ role
        $history = null;
        if ($canViewHistory) {
            $history = $item->history()
                ->with('user:id,name')
                ->latest('created_at')
                ->paginate(20);

            // Add transfer information to history entries that have transfer_id in metadata
            $history->getCollection()->transform(function ($entry) {
                if (isset($entry->metadata['transfer_id'])) {
                    $entry->source_type = 'transfer';
                    $entry->transfer = ['id' => $entry->metadata['transfer_id']];
                }

                return $entry;
            });
        }

        // Add authorization info for each active checkout
        $item->activeCheckouts->transform(function ($checkout) {
            $checkout->can_checkin = Auth::user()->can('checkin', $checkout);

            return $checkout;
        });

        // Get shopping list quantity for this item
        $shoppingListQuantity = $location->shoppingListItems()
            ->where('item_id', $item->id)
            ->sum('quantity');

        return Inertia::render('Locations/Items/Show', [
            'location' => $location,
            'item' => $item,
            'history' => $history,
            'canManageInventory' => Gate::allows('manageInventory', $location),
            'canAdjustStock' => Gate::allows('adjustStock', $location),
            'canViewHistory' => $canViewHistory,
            'returnUrl' => $request->query('returnUrl', route('locations.items.index', $location->id)),
            'shoppingListQuantity' => $shoppingListQuantity,
            'onOrderQuantity' => $item->on_order_quantity,
        ]);
    }

    /**
     * Show the form for editing the specified item.
     */
    public function edit(Request $request, Location $location, Item $item): Response
    {
        Gate::authorize('manageInventory', $location);

        abort_if($item->location_id !== $location->id, 404);

        // Start performance tracking
        $startTime = microtime(true);

        $item->load(['categories', 'vendors', 'storageLocations']);

        // Cache categories with hierarchy for 1 hour (they rarely change during editing)
        $categories = Cache::remember(
            "location.{$location->id}.categories.hierarchy",
            3600,
            fn () => $this->categoryHierarchy->forLocation($location)
        );

        $vendors = \App\Models\Vendor::forLocation($location->id)->orderBy('name')->get();

        $storageLocations = $location->getCachedStorageLocationTree();

        // Log slow page loads
        $loadTime = microtime(true) - $startTime;
        if ($loadTime > 2.0) {
            \Log::warning('Slow item edit page load', [
                'location_id' => $location->id,
                'item_id' => $item->id,
                'load_time' => round($loadTime, 2),
                'categories_count' => $categories->count(),
                'storage_locations_count' => $storageLocations->count(),
            ]);
        }

        return Inertia::render('Locations/Items/Edit', [
            'location' => $location,
            'item' => $item,
            'selectedStorageLocationIds' => $item->storageLocations->pluck('id')->toArray(),
            'categories' => $categories,
            'vendors' => $vendors,
            'storageLocations' => $storageLocations,
            'storageLocationMode' => $location->storage_location_mode,
            'canCreateVendor' => Gate::allows('createVendor', $location),
            'returnUrl' => $request->query('returnUrl', route('locations.items.show', [$location->id, $item->id])),
        ]);
    }

    /**
     * Update the specified item.
     */
    public function update(UpdateItemRequest $request, Location $location, Item $item)
    {
        abort_if($item->location_id !== $location->id, 404);

        $validated = $request->validated();

        // Validate storage_location_ids belong to this location
        $storageLocationIds = $request->input('storage_location_ids', []);
        if (! empty($storageLocationIds)) {
            $validStorageLocations = \App\Models\StorageLocation::whereIn('id', $storageLocationIds)
                ->where('location_id', $location->id)
                ->pluck('id')
                ->toArray();
            if (count($validStorageLocations) !== count($storageLocationIds)) {
                return back()->withErrors(['storage_location_ids' => 'One or more invalid storage locations selected.'])->withInput();
            }
        }

        // Validate custom fields against category definitions
        $categoryIds = $request->input('category_ids', []);
        $customFieldValues = $request->input('custom_field_values', []);
        $customFieldErrors = $this->customFieldValidation->validate($categoryIds, $customFieldValues);

        if (! empty($customFieldErrors)) {
            return back()->withErrors($customFieldErrors)->withInput();
        }

        // Normalize custom field values (e.g., convert boolean-like values to actual booleans)
        $validated['custom_field_values'] = $this->customFieldValidation->normalize($categoryIds, $customFieldValues);

        // Load relationships BEFORE updating to capture old values for change tracking
        $item->load(['categories', 'vendors', 'storageLocations']);

        // Generate change notes before updating
        $changeNotes = $this->generateUpdateChangeNotes(
            $item,
            $validated,
            $categoryIds,
            $storageLocationIds,
            $request->input('vendors')
        );

        $item->update($validated);

        if ($request->has('category_ids')) {
            $item->categories()->sync($request->input('category_ids'));
        }

        // Sync storage locations
        $item->storageLocations()->sync($storageLocationIds);

        // Sync vendors with pivot data
        if ($request->has('vendors')) {
            $vendorData = collect($request->input('vendors'))->mapWithKeys(function ($vendor) {
                return [$vendor['vendor_id'] => [
                    'item_number' => $vendor['item_number'] ?? null,
                    'vendor_sku' => $vendor['vendor_sku'] ?? null,
                    'product_link' => $vendor['product_link'] ?? null,
                    'preference' => $vendor['preference'] ?? null,
                ]];
            })->all();
            $item->vendors()->sync($vendorData);
        } else {
            $item->vendors()->detach();
        }

        // Log item update in history with detailed change notes
        ItemHistory::log(
            $item,
            'updated',
            Auth::user(),
            null,
            $changeNotes
        );

        // Always redirect to show page, preserving returnUrl query parameter
        $showRoute = route('locations.items.show', [$location, $item]);
        if ($request->has('returnUrl')) {
            $showRoute .= '?returnUrl='.urlencode($request->query('returnUrl'));
        }

        return redirect($showRoute)
            ->with('success', 'Item updated successfully.');
    }

    /**
     * Remove the specified item (soft delete).
     */
    public function destroy(Location $location, Item $item)
    {
        Gate::authorize('manageInventory', $location);

        abort_if($item->location_id !== $location->id, 404);

        // Log item deletion in history before deleting
        ItemHistory::log(
            $item,
            'deleted',
            Auth::user(),
            null,
            'Item deleted'
        );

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
            'confirm_negative' => 'nullable|boolean',
        ]);

        // Calculate what the new quantities would be after this adjustment
        $newQuantityOnHand = $item->quantity_on_hand + $validated['amount'];
        $checkedOutQuantity = $item->checked_out_quantity;
        $pendingTransferQuantity = $item->pending_transfer_quantity;
        $newAvailableQuantity = $newQuantityOnHand - $checkedOutQuantity - $pendingTransferQuantity;

        // Check if adjustment would result in negative inventory
        // Require explicit confirmation to proceed
        if (empty($validated['confirm_negative'])) {
            // Priority 1: Warn if quantity on hand would go negative
            if ($newQuantityOnHand < 0) {
                return back()->withErrors([
                    'negative_warning' => "⚠️ This adjustment will result in negative inventory: {$newQuantityOnHand} items on hand. ".
                        "Current quantity on hand: {$item->quantity_on_hand}. ".
                        "Adjustment amount: {$validated['amount']}. ".
                        "This means you'll be recording inventory you don't physically have. ".
                        'Please confirm you want to proceed.',
                ])->withInput();
            }

            // Priority 2: Warn if available quantity would go negative (but quantity on hand is still positive)
            if ($newAvailableQuantity < 0) {
                return back()->withErrors([
                    'negative_warning' => "⚠️ This adjustment will result in negative available quantity: {$newAvailableQuantity} items available. ".
                        "Current quantity on hand: {$item->quantity_on_hand}. ".
                        "Currently checked out: {$checkedOutQuantity}. ".
                        "Pending transfers: {$pendingTransferQuantity}. ".
                        "New quantity on hand: {$newQuantityOnHand}. ".
                        "This means you'll have more items committed than physically available. ".
                        'Please confirm you want to proceed.',
                ])->withInput();
            }
        }

        $item->adjustQuantity($validated['amount'], $validated['reason'] ?? null);

        // Log stock adjustment in item history
        ItemHistory::log(
            $item,
            'stock_adjustment',
            Auth::user(),
            $validated['amount'],
            $validated['reason'] ?? null
        );

        // Check if item is low on stock and send notifications
        $item->checkAndNotifyLowStock();

        // Always redirect to show page, preserving returnUrl query parameter
        $showRoute = route('locations.items.show', [$location, $item]);
        if ($request->has('returnUrl')) {
            $showRoute .= '?returnUrl='.urlencode($request->query('returnUrl'));
        }

        return redirect($showRoute)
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

    private function newItemIndexQuery(Location $location): Builder
    {
        return Item::query()
            ->where('location_id', $location->id)
            ->with(Item::eagerLoadBundleForAvailableQuantity());
    }

    /**
     * Build shared item listing props for the normal items index and bulk inventory page.
     */
    private function getItemIndexProps(Request $request, Location $location, ?callable $configureQuery = null, bool $defaultHideNoAvailable = true): array
    {
        $query = $this->newItemIndexQuery($location);

        if ($configureQuery !== null) {
            $configureQuery($query);
        }

        $hideNoAvailable = $this->applyItemIndexFilters($query, $request, $defaultHideNoAvailable);

        $categories = $this->categoryHierarchy->forLocation($location);

        // Filter by custom fields (AND logic - all conditions must match)
        if ($request->filled('custom_fields')) {
            $customFieldFilters = CustomFieldFilterService::parseFilters($request->input('custom_fields'));
            (new CustomFieldFilterService)->apply($query, $customFieldFilters, $location, $categories);
        }

        // Get total count before pagination for "X of Y items" display
        $totalCount = $location->items()->count();
        $filteredCount = $query->count();

        // Compute filtered metadata for dynamic filter options
        $filterMetadataService = new FilterMetadataService;
        $filteredMetadata = $filterMetadataService->computeFilteredMetadata($query, $location, $categories);

        $items = $query->orderBy('name')->paginate(20)->withQueryString();

        Item::precomputeOnOrderQuantities($items->getCollection());

        // Use filtered metadata for categories, vendors, and storage locations
        $vendorsWithItems = $filteredMetadata['vendors'];
        $storageLocations = $filteredMetadata['storageLocations'];
        $filteredCategories = $filteredMetadata['categories'];

        // Build custom field definitions from filtered categories with metadata
        $customFieldDefinitions = $filterMetadataService->buildCustomFieldDefinitions(
            $filteredCategories,
            $filteredMetadata['customFieldOptions'],
            self::MAX_UNIQUE_VALUES_FOR_FILTER_LIST
        );

        // Build filters array with actual values used
        $filters = $request->only(['search', 'category_ids', 'vendor_ids', 'storage_location_ids', 'consumable', 'low_stock', 'low_available_stock', 'custom_fields']);
        $filters['hide_no_available'] = $hideNoAvailable;
        if ($inventoryAge = $this->normalizeInventoryAgeFilter($request)) {
            $filters['inventory_age'] = (string) $inventoryAge;
        }

        return [
            'location' => $location,
            'items' => $items,
            'filters' => $filters,
            'canManageInventory' => Gate::allows('manageInventory', $location),
            'categories' => $filteredCategories,
            'vendors' => $vendorsWithItems,
            'storageLocations' => $storageLocations,
            'storageLocationMode' => $location->storage_location_mode,
            'customFieldDefinitions' => $customFieldDefinitions,
            'totalCount' => $totalCount,
            'filteredCount' => $filteredCount,
        ];
    }

    /**
     * @return bool Value for filters.hide_no_available in the index response
     */
    private function applyItemIndexFilters(Builder $query, Request $request, bool $defaultHideNoAvailable = true): bool
    {
        if ($request->filled('search')) {
            SearchSynonymService::applySearch($query, $request->input('search'), ['name', 'sku', 'notes'], [
                'vendors' => ['item_vendor.item_number', 'item_vendor.vendor_sku'],
            ]);
        }

        if ($request->filled('category_ids')) {
            $categoryIds = (array) $request->input('category_ids');
            $expandedCategoryIds = Category::expandWithDescendants($categoryIds);
            $query->whereHas('categories', function ($q) use ($expandedCategoryIds) {
                $q->whereIn('categories.id', $expandedCategoryIds);
            });
        }

        if ($request->filled('vendor_ids')) {
            $vendorIds = (array) $request->input('vendor_ids');
            $query->whereHas('vendors', function ($q) use ($vendorIds) {
                $q->whereIn('vendors.id', $vendorIds);
            });
        }

        if ($request->filled('storage_location_ids')) {
            $storageLocationIds = (array) $request->input('storage_location_ids');
            $expandedStorageLocationIds = StorageLocation::expandWithDescendants($storageLocationIds);
            $query->whereHas('storageLocations', function ($q) use ($expandedStorageLocationIds) {
                $q->whereIn('storage_locations.id', $expandedStorageLocationIds);
            });
        }

        if ($request->filled('consumable')) {
            $consumable = $request->input('consumable');
            if ($consumable !== '' && $consumable !== 'all') {
                $query->where('consumable', $consumable === 'true' || $consumable === '1' || $consumable === true);
            }
        }

        if ($request->boolean('low_stock')) {
            $query->lowStock();
        }

        if ($request->boolean('low_available_stock')) {
            $query->lowAvailableStockAgainstThreshold();
        }

        if ($inventoryAge = $this->normalizeInventoryAgeFilter($request)) {
            $cutoff = now()->subDays($inventoryAge);
            $query->whereDoesntHave('history', function ($q) use ($cutoff) {
                $q->where('event_type', 'inventory_count')
                    ->where('created_at', '>=', $cutoff);
            });
        }

        $hideNoAvailable = $request->boolean('hide_no_available', $defaultHideNoAvailable);

        if ($hideNoAvailable) {
            $query->whereHasPositiveAvailableQuantity();
        }

        return $hideNoAvailable;
    }

    private function normalizeInventoryAgeFilter(Request $request): ?int
    {
        if (! $request->filled('inventory_age')) {
            return null;
        }

        $inventoryAge = (int) $request->input('inventory_age');

        return in_array($inventoryAge, self::INVENTORY_AGE_FILTERS, true) ? $inventoryAge : null;
    }

    /**
     * Generate a detailed change summary for item updates.
     * Compares old and new values and returns a formatted string.
     */
    private function generateUpdateChangeNotes(Item $item, array $validated, array $newCategoryIds, array $newStorageLocationIds, ?array $newVendors): string
    {
        $changes = [];

        // Track scalar field changes
        $scalarFields = [
            'name' => 'Name',
            'sku' => 'SKU',
            'notes' => 'Notes',
            'storage_location' => 'Storage Location (Text)',
        ];

        foreach ($scalarFields as $field => $label) {
            $oldValue = $item->$field;
            $newValue = $validated[$field] ?? null;

            if ($oldValue != $newValue) {
                $oldDisplay = $oldValue ?: '—';
                $newDisplay = $newValue ?: '—';
                $changes[] = "{$label}: '{$oldDisplay}' → '{$newDisplay}'";
            }
        }

        // Track decimal fields (price, cost)
        $decimalFields = [
            'price' => 'Price',
            'cost' => 'Cost',
        ];

        foreach ($decimalFields as $field => $label) {
            $oldValue = $item->$field;
            $newValue = $validated[$field] ?? null;

            if ($oldValue != $newValue) {
                $oldDisplay = $oldValue !== null ? '$'.number_format($oldValue, 2) : '—';
                $newDisplay = $newValue !== null ? '$'.number_format($newValue, 2) : '—';
                $changes[] = "{$label}: {$oldDisplay} → {$newDisplay}";
            }
        }

        // Track integer fields
        $integerFields = [
            'quantity_on_hand' => 'Quantity on Hand',
            'restock_threshold' => 'Restock Threshold',
        ];

        foreach ($integerFields as $field => $label) {
            $oldValue = $item->$field;
            $newValue = $validated[$field] ?? null;

            if ($oldValue != $newValue) {
                $oldDisplay = $oldValue !== null ? (string) $oldValue : '—';
                $newDisplay = $newValue !== null ? (string) $newValue : '—';
                $changes[] = "{$label}: {$oldDisplay} → {$newDisplay}";
            }
        }

        // Track boolean field (consumable)
        if ($item->consumable != $validated['consumable']) {
            $oldDisplay = $item->consumable ? 'Yes' : 'No';
            $newDisplay = $validated['consumable'] ? 'Yes' : 'No';
            $changes[] = "Consumable: {$oldDisplay} → {$newDisplay}";
        }

        // Track custom field changes
        $oldCustomFields = $item->custom_field_values ?? [];
        $newCustomFields = $validated['custom_field_values'] ?? [];

        $allCustomFieldKeys = array_unique(array_merge(array_keys($oldCustomFields), array_keys($newCustomFields)));

        foreach ($allCustomFieldKeys as $fieldKey) {
            $oldValue = $oldCustomFields[$fieldKey] ?? null;
            $newValue = $newCustomFields[$fieldKey] ?? null;

            if ($oldValue != $newValue) {
                $oldDisplay = $this->formatCustomFieldValue($oldValue);
                $newDisplay = $this->formatCustomFieldValue($newValue);
                $changes[] = "Custom Field '{$fieldKey}': {$oldDisplay} → {$newDisplay}";
            }
        }

        // Track category changes
        $oldCategoryIds = $item->categories->pluck('id')->sort()->values()->toArray();
        $newCategoryIdsSorted = collect($newCategoryIds)->sort()->values()->toArray();

        if ($oldCategoryIds != $newCategoryIdsSorted) {
            $oldCategoryNames = $item->categories->pluck('name')->toArray();
            $newCategories = \App\Models\Category::whereIn('id', $newCategoryIds)->pluck('name', 'id');
            $newCategoryNames = collect($newCategoryIds)->map(fn ($id) => $newCategories[$id] ?? "ID:{$id}")->toArray();

            $added = array_diff($newCategoryNames, $oldCategoryNames);
            $removed = array_diff($oldCategoryNames, $newCategoryNames);

            if (! empty($added) || ! empty($removed)) {
                $changeParts = [];
                if (! empty($removed)) {
                    $changeParts[] = 'Removed: '.implode(', ', $removed);
                }
                if (! empty($added)) {
                    $changeParts[] = 'Added: '.implode(', ', $added);
                }
                $changes[] = 'Categories: '.implode('; ', $changeParts);
            }
        }

        // Track storage location changes
        $oldStorageLocationIds = $item->storageLocations->pluck('id')->sort()->values()->toArray();
        $newStorageLocationIdsSorted = collect($newStorageLocationIds)->sort()->values()->toArray();

        if ($oldStorageLocationIds != $newStorageLocationIdsSorted) {
            $oldStorageNames = $item->storageLocations->pluck('path')->toArray();
            $newStorageLocations = \App\Models\StorageLocation::whereIn('id', $newStorageLocationIds)->pluck('path', 'id');
            $newStorageNames = collect($newStorageLocationIds)->map(fn ($id) => $newStorageLocations[$id] ?? "ID:{$id}")->toArray();

            $added = array_diff($newStorageNames, $oldStorageNames);
            $removed = array_diff($oldStorageNames, $newStorageNames);

            if (! empty($added) || ! empty($removed)) {
                $changeParts = [];
                if (! empty($removed)) {
                    $changeParts[] = 'Removed: '.implode(', ', $removed);
                }
                if (! empty($added)) {
                    $changeParts[] = 'Added: '.implode(', ', $added);
                }
                $changes[] = 'Storage Locations: '.implode('; ', $changeParts);
            }
        }

        // Track vendor changes
        $this->trackVendorChanges($item, $newVendors, $changes);

        return ! empty($changes) ? implode(', ', $changes) : 'No changes detected';
    }

    /**
     * Track vendor relationship changes including pivot data.
     */
    private function trackVendorChanges(Item $item, ?array $newVendors, array &$changes): void
    {
        $oldVendors = $item->vendors->keyBy('id')->map(function ($vendor) {
            return [
                'name' => $vendor->name,
                'item_number' => $vendor->pivot->item_number,
                'vendor_sku' => $vendor->pivot->vendor_sku,
                'product_link' => $vendor->pivot->product_link,
                'preference' => $vendor->pivot->preference,
            ];
        })->toArray();

        $newVendorData = [];
        if ($newVendors !== null) {
            $vendorIds = collect($newVendors)->pluck('vendor_id')->unique()->toArray();
            $vendors = \App\Models\Vendor::whereIn('id', $vendorIds)->pluck('name', 'id');

            foreach ($newVendors as $vendorInfo) {
                $vendorId = $vendorInfo['vendor_id'];
                $newVendorData[$vendorId] = [
                    'name' => $vendors[$vendorId] ?? "ID:{$vendorId}",
                    'item_number' => $vendorInfo['item_number'] ?? null,
                    'vendor_sku' => $vendorInfo['vendor_sku'] ?? null,
                    'product_link' => $vendorInfo['product_link'] ?? null,
                    'preference' => $vendorInfo['preference'] ?? null,
                ];
            }
        }

        // Find added vendors
        $addedVendorIds = array_diff(array_keys($newVendorData), array_keys($oldVendors));
        if (! empty($addedVendorIds)) {
            $addedNames = collect($addedVendorIds)->map(fn ($id) => $newVendorData[$id]['name'])->toArray();
            $changes[] = 'Vendors Added: '.implode(', ', $addedNames);
        }

        // Find removed vendors
        $removedVendorIds = array_diff(array_keys($oldVendors), array_keys($newVendorData));
        if (! empty($removedVendorIds)) {
            $removedNames = collect($removedVendorIds)->map(fn ($id) => $oldVendors[$id]['name'])->toArray();
            $changes[] = 'Vendors Removed: '.implode(', ', $removedNames);
        }

        // Find modified vendor pivot data
        $commonVendorIds = array_intersect(array_keys($oldVendors), array_keys($newVendorData));
        foreach ($commonVendorIds as $vendorId) {
            $old = $oldVendors[$vendorId];
            $new = $newVendorData[$vendorId];
            $vendorChanges = [];

            if ($old['item_number'] != $new['item_number']) {
                $oldVal = $old['item_number'] ?: '—';
                $newVal = $new['item_number'] ?: '—';
                $vendorChanges[] = "Item #: '{$oldVal}' → '{$newVal}'";
            }

            if ($old['vendor_sku'] != $new['vendor_sku']) {
                $oldVal = $old['vendor_sku'] ?: '—';
                $newVal = $new['vendor_sku'] ?: '—';
                $vendorChanges[] = "Vendor SKU: '{$oldVal}' → '{$newVal}'";
            }

            if ($old['product_link'] != $new['product_link']) {
                $oldVal = $old['product_link'] ? 'Set' : '—';
                $newVal = $new['product_link'] ? 'Set' : '—';
                $vendorChanges[] = "Link: {$oldVal} → {$newVal}";
            }

            if ($old['preference'] != $new['preference']) {
                $oldVal = $old['preference'] ?: 'Neutral';
                $newVal = $new['preference'] ?: 'Neutral';
                $vendorChanges[] = "Preference: {$oldVal} → {$newVal}";
            }

            if (! empty($vendorChanges)) {
                $changes[] = "Vendor '{$old['name']}': ".implode(', ', $vendorChanges);
            }
        }
    }

    /**
     * Format custom field value for display.
     */
    private function formatCustomFieldValue($value): string
    {
        if ($value === null || $value === '' || $value === []) {
            return '—';
        }
        if (is_bool($value)) {
            return $value ? 'Yes' : 'No';
        }
        if (is_array($value)) {
            return implode(', ', $value);
        }

        return (string) $value;
    }
}
