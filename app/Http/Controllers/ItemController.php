<?php

namespace App\Http\Controllers;

use App\Http\Requests\StoreItemRequest;
use App\Http\Requests\UpdateItemRequest;
use App\Models\Category;
use App\Models\Item;
use App\Models\ItemHistory;
use App\Models\Location;
use App\Models\PurchaseOrderItem;
use App\Models\ShoppingListItem;
use App\Models\StorageLocation;
use App\Services\CategoryHierarchyService;
use App\Services\CustomFieldFilterService;
use App\Services\CustomFieldValidationService;
use App\Services\FilterMetadataService;
use App\Services\ItemCloneService;
use App\Services\ItemImportService;
use App\Services\ItemStockMoveService;
use App\Services\SearchSynonymService;
use App\Support\UnitPrice;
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
            'counts' => 'nullable|array',
            'counts.*' => 'nullable|integer|min:0',
            'location_counts' => 'nullable|array',
            'location_counts.*' => 'array',
            'location_counts.*.*' => 'nullable|integer|min:0',
            'flags' => 'nullable|array',
            'flags.*' => 'nullable|array',
            'flags.*.note' => 'nullable|string|max:1000',
        ]);

        $counts = collect($validated['counts'] ?? [])
            ->filter(fn ($value) => $value !== null && $value !== '')
            ->mapWithKeys(fn ($value, $itemId) => [(int) $itemId => (int) $value]);

        $locationCounts = collect($validated['location_counts'] ?? [])
            ->map(fn ($perLocation) => collect($perLocation)
                ->filter(fn ($value) => $value !== null && $value !== '')
                ->mapWithKeys(fn ($value, $storageLocationId) => [(int) $storageLocationId => (int) $value]))
            ->filter(fn ($perLocation) => $perLocation->isNotEmpty())
            ->mapWithKeys(fn ($perLocation, $itemId) => [(int) $itemId => $perLocation]);

        // Items flagged for later review: { itemId: { note } }. A flag can be saved with or without a count.
        $flags = collect($validated['flags'] ?? [])
            ->mapWithKeys(fn ($flag, $itemId) => [(int) $itemId => $flag['note'] ?? null]);

        if ($counts->isEmpty() && $locationCounts->isEmpty() && $flags->isEmpty()) {
            throw ValidationException::withMessages([
                'counts' => 'Enter at least one counted quantity or flag an item before saving.',
            ]);
        }

        $countedItemIds = $counts->keys()->merge($locationCounts->keys())->unique()->values();
        $allItemIds = $countedItemIds->merge($flags->keys())->unique()->values();

        // Flags actually saved (re-flagging an already-flagged item without a note is skipped).
        $flaggedCount = 0;

        // One combined low-stock alert for the whole count instead of one per item.
        Item::batchLowStockAlerts($location, 'inventory count', function () use ($counts, $locationCounts, $flags, $countedItemIds, $allItemIds, $location, &$flaggedCount) {
            $changedItems = collect();

            DB::transaction(function () use ($counts, $locationCounts, $flags, $countedItemIds, $allItemIds, $location, &$changedItems, &$flaggedCount) {
                $items = Item::query()
                    ->where('location_id', $location->id)
                    ->whereIn('id', $allItemIds)
                    ->with('storageLocations')
                    ->lockForUpdate()
                    ->get()
                    ->keyBy('id');

                if ($items->count() !== $allItemIds->count()) {
                    throw ValidationException::withMessages([
                        'counts' => 'One or more submitted items do not belong to this location.',
                    ]);
                }

                foreach ($flags as $itemId => $note) {
                    if ($items->get($itemId)->flagForReview(Auth::user(), $note, 'inventory count')) {
                        $flaggedCount++;
                    }
                }

                foreach ($countedItemIds as $itemId) {
                    /** @var \App\Models\Item $item */
                    $item = $items->get($itemId);
                    $previousQuantityOnHand = $item->quantity_on_hand;
                    $checkedOutQuantity = $item->activeCheckouts()->affectsQuantity()->sum('quantity');

                    if ($locationCounts->has($itemId)) {
                        $perLocation = $locationCounts->get($itemId);
                        $taggedLocationIds = $item->storageLocations->pluck('id');

                        if ($perLocation->keys()->diff($taggedLocationIds)->isNotEmpty()) {
                            throw ValidationException::withMessages([
                                'location_counts' => "One or more counted storage locations are not tagged on item #{$itemId}.",
                            ]);
                        }

                        // Counted = what's physically there now. Stock checked out from a location is
                        // still counted at that location until it's returned, so add it back.
                        $before = $item->pivotQuantities();
                        foreach ($perLocation as $storageLocationId => $countedAtLocation) {
                            $storageLocation = $item->storageLocations->firstWhere('id', $storageLocationId);
                            $checkedOutAtLocation = $item->checkedOutQuantityAt($storageLocation);

                            DB::table('item_storage_location')
                                ->where('item_id', $item->id)
                                ->where('storage_location_id', $storageLocationId)
                                ->update(['quantity' => $countedAtLocation + $checkedOutAtLocation, 'updated_at' => now()]);
                        }
                        $after = $item->pivotQuantities();
                        $item->recordPivotQuantityChanges($before, $after, 'Inventory count');

                        // Quantity on hand is the sum of every location, robots included (stock on a
                        // robot is on hand, just not available).
                        $countedQuantity = $perLocation->sum();
                        $newQuantityOnHand = array_sum($after);
                        $locationBreakdown = $item->storageLocations
                            ->map(fn ($loc) => "{$loc->path}=".($perLocation->get($loc->id) ?? $loc->pivot->quantity).($loc->isRobot() ? ' (robot)' : ''))
                            ->implode(', ');
                        $notes = "Inventory count: Quantity on Hand {$previousQuantityOnHand} -> {$newQuantityOnHand}; Counted Quantity {$countedQuantity}; Checked Out {$checkedOutQuantity}; Locations: {$locationBreakdown}.";
                    } else {
                        if ($item->quantity_split_by_location) {
                            throw ValidationException::withMessages([
                                'counts' => "\"{$item->name}\" tracks quantity per storage location; count it per location.",
                            ]);
                        }

                        $countedQuantity = $counts->get($itemId);
                        $newQuantityOnHand = $countedQuantity + $checkedOutQuantity;
                        $notes = "Inventory count: Quantity on Hand {$previousQuantityOnHand} -> {$newQuantityOnHand}; Counted Quantity {$countedQuantity}; Checked Out {$checkedOutQuantity}.";
                    }

                    $quantityChange = $newQuantityOnHand - $previousQuantityOnHand;

                    $item->update(['quantity_on_hand' => $newQuantityOnHand]);

                    ItemHistory::log(
                        $item,
                        'inventory_count',
                        Auth::user(),
                        $quantityChange,
                        $notes,
                        [
                            'previous_quantity_on_hand' => $previousQuantityOnHand,
                            'counted_quantity' => $countedQuantity,
                            'checked_out_quantity' => $checkedOutQuantity,
                            'new_quantity_on_hand' => $newQuantityOnHand,
                            'quantity_change' => $quantityChange,
                        ]
                    );

                    // Per-location counts can change a location's low-stock status even when the
                    // item's total doesn't change.
                    if ($quantityChange !== 0 || $locationCounts->has($itemId)) {
                        $changedItems->push($item);
                    }
                }
            });

            $changedItems->each(fn (Item $item) => $item->queueLowStockCheck());
        }, Auth::user());

        if ($countedItemIds->isEmpty() && $flaggedCount === 0) {
            return back()->with('warning', 'Nothing saved: those items are already flagged. Add a note to add to their review.');
        }

        $flaggedText = $flaggedCount.' item'.($flaggedCount === 1 ? '' : 's').' flagged for review.';
        $message = match (true) {
            $countedItemIds->isEmpty() => $flaggedText,
            $flaggedCount === 0 => 'Inventory counts saved successfully.',
            default => 'Inventory counts saved successfully; '.$flaggedText,
        };

        return back()->with('success', $message);
    }

    /**
     * Clear an item's review flag, with an optional resolution note.
     */
    public function resolveReview(Request $request, Location $location, Item $item)
    {
        Gate::authorize('manageInventory', $location);
        abort_if($item->location_id !== $location->id, 404);

        $validated = $request->validate([
            'resolution' => 'nullable|string|max:1000',
        ]);

        if (! $item->needs_review) {
            return back()->with('info', 'This item is not flagged for review.');
        }

        DB::transaction(function () use ($item, $validated) {
            $locked = Item::query()->whereKey($item->id)->lockForUpdate()->first();
            if ($locked->needs_review) {
                $locked->resolveReview(Auth::user(), $validated['resolution'] ?? null);
            }
        });

        return back()->with('success', 'Review resolved.');
    }

    /**
     * Flag a single item for review from its item page.
     */
    public function flagReview(Request $request, Location $location, Item $item)
    {
        Gate::authorize('manageInventory', $location);
        abort_if($item->location_id !== $location->id, 404);

        $validated = $request->validate([
            'note' => 'nullable|string|max:1000',
        ]);

        $note = trim((string) ($validated['note'] ?? ''));

        // Lock the row (like resolveReview) so a concurrent resolve or re-flag can't leave
        // needs_review and review_note out of step.
        $added = DB::transaction(function () use ($item, $note) {
            $locked = Item::query()->whereKey($item->id)->lockForUpdate()->first();

            if ($locked->needs_review && $note === '') {
                return false;
            }

            return $locked->flagForReview(Auth::user(), $note);
        });

        if (! $added) {
            throw ValidationException::withMessages([
                'note' => 'This item is already flagged. Enter a note to add to the review.',
            ]);
        }

        return back()->with('success', $item->needs_review ? 'Review note added.' : 'Item flagged for review.');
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

        // Apply storage location filter (with descendants, and/or items with no storage location)
        $this->applyStorageLocationFilter($query, $request);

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

        // Apply needs-review filter
        if ($request->boolean('needs_review')) {
            $query->where('needs_review', true);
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
                $item->price !== null ? UnitPrice::format($item->price) : '',
                $item->cost !== null ? UnitPrice::format($item->cost) : '',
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
        $robotLocationIds = collect();
        if (! empty($storageLocationIds)) {
            $validStorageLocations = \App\Models\StorageLocation::whereIn('id', $storageLocationIds)
                ->where('location_id', $location->id)
                ->get(['id', 'type']);
            if ($validStorageLocations->count() !== count($storageLocationIds)) {
                return back()->withErrors(['storage_location_ids' => 'One or more invalid storage locations selected.'])->withInput();
            }
            $robotLocationIds = $validStorageLocations->where('type', 'robot')->pluck('id');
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

        $storageLocationQuantities = $request->input('storage_location_quantities', []);
        $storageLocationThresholds = $request->input('storage_location_thresholds', []);
        // Split tracking is required (not just opted into) whenever a robot location is tagged,
        // since stock on a robot must be tracked separately: it's on hand but not available.
        $splitByLocation = count($storageLocationIds) >= 2 || $robotLocationIds->isNotEmpty();
        $this->validateStorageLocationQuantities($splitByLocation, $storageLocationIds, $storageLocationQuantities, (int) $validated['quantity_on_hand']);
        $validated['quantity_split_by_location'] = $splitByLocation;

        $item = $location->items()->create($validated);

        if ($request->filled('category_ids')) {
            $item->categories()->attach($request->input('category_ids'));
        }

        // Sync storage locations
        if (! empty($storageLocationIds)) {
            $item->storageLocations()->sync($storageLocationIds);
        }

        $this->applyStorageLocationQuantities($item, $storageLocationIds, $storageLocationQuantities, $storageLocationThresholds, $splitByLocation);

        // Only now: the check needs the per-location quantities, robots and thresholds.
        $item->queueLowStockCheck();

        // Sync vendors with pivot data
        if ($request->has('vendors')) {
            $vendorData = collect($request->input('vendors'))->mapWithKeys(function ($vendor) {
                return [$vendor['vendor_id'] => [
                    'item_number' => $vendor['item_number'] ?? null,
                    'vendor_sku' => $vendor['vendor_sku'] ?? null,
                    'pack_size' => self::packSizeFromInput($vendor),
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
            'reviewFlaggedByUser:id,name',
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
            'canCheckoutItems' => Gate::allows('checkoutItems', $location),
            'canViewHistory' => $canViewHistory,
            'reviewFlags' => $item->openReviewFlags(),
            // For "Put on robot": every robot on the team, and (for items not yet tracked per
            // location) the team's storage locations stock could be coming from.
            'robots' => $location->storageLocations()->robots()->orderBy('path')->get(['id', 'path'])
                ->map(fn ($robot) => $robot->only(['id', 'path'])),
            'spareStorageLocations' => $location->storageLocations()
                ->where('type', '!=', StorageLocation::TYPE_ROBOT)
                ->orderBy('path')
                ->get(['id', 'path'])
                ->map(fn ($storageLocation) => $storageLocation->only(['id', 'path'])),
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
        $robotLocationIds = collect();
        if (! empty($storageLocationIds)) {
            $validStorageLocations = \App\Models\StorageLocation::whereIn('id', $storageLocationIds)
                ->where('location_id', $location->id)
                ->get(['id', 'type']);
            if ($validStorageLocations->count() !== count($storageLocationIds)) {
                return back()->withErrors(['storage_location_ids' => 'One or more invalid storage locations selected.'])->withInput();
            }
            $robotLocationIds = $validStorageLocations->where('type', 'robot')->pluck('id');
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

        $storageLocationQuantities = $request->input('storage_location_quantities', []);
        $storageLocationThresholds = $request->input('storage_location_thresholds', []);
        // Split tracking is required (not just opted into) whenever a robot location is tagged,
        // since stock on a robot must be tracked separately: it's on hand but not available.
        $splitByLocation = count($storageLocationIds) >= 2 || $robotLocationIds->isNotEmpty();
        $this->validateStorageLocationQuantities($splitByLocation, $storageLocationIds, $storageLocationQuantities, (int) $validated['quantity_on_hand']);
        $this->validateSplittingKeepsStock($item, $splitByLocation, $storageLocationIds, $storageLocationQuantities);
        $this->validateRobotQuantitiesLeaveCheckoutsOut($item, $splitByLocation, $robotLocationIds->all(), $storageLocationQuantities, (int) $validated['quantity_on_hand']);
        $this->validatePackSizeKeepsUnits(
            $item,
            $request,
            (int) $validated['quantity_on_hand'],
            array_key_exists('restock_threshold', $validated) ? $validated['restock_threshold'] : $item->restock_threshold,
        );
        $validated['quantity_split_by_location'] = $splitByLocation;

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
        $pivotQuantitiesBefore = $item->pivotQuantities();
        $item->storageLocations()->sync($storageLocationIds);

        $this->applyStorageLocationQuantities($item, $storageLocationIds, $storageLocationQuantities, $storageLocationThresholds, $splitByLocation, $pivotQuantitiesBefore);
        $item->queueLowStockCheck();

        // Sync vendors with pivot data
        if ($request->has('vendors')) {
            $vendorData = collect($request->input('vendors'))->mapWithKeys(function ($vendor) {
                return [$vendor['vendor_id'] => [
                    'item_number' => $vendor['item_number'] ?? null,
                    'vendor_sku' => $vendor['vendor_sku'] ?? null,
                    'pack_size' => self::packSizeFromInput($vendor),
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
            'storage_location_id' => $item->quantity_split_by_location ? 'required|exists:storage_locations,id' : 'nullable|exists:storage_locations,id',
        ]);

        $storageLocation = null;
        if ($item->quantity_split_by_location) {
            $storageLocation = $item->storageLocations->firstWhere('id', (int) $validated['storage_location_id']);
            if ($storageLocation === null) {
                return back()->withErrors(['storage_location_id' => 'This item is not tagged at the selected storage location.'])->withInput();
            }
        }

        // Calculate what the new quantities would be after this adjustment. Every adjustment
        // changes quantity on hand; one at a robot location also changes what's deployed, so it
        // leaves available quantity unchanged.
        $newQuantityOnHand = $item->quantity_on_hand + $validated['amount'];
        $checkedOutQuantity = $item->checked_out_quantity;
        $pendingTransferQuantity = $item->pending_transfer_quantity;
        $newDeployedQuantity = $item->deployed_quantity + ($storageLocation?->isRobot() ? $validated['amount'] : 0);
        $newAvailableQuantity = $newQuantityOnHand - $checkedOutQuantity - $pendingTransferQuantity - $newDeployedQuantity;

        $newLocationAvailableQuantity = match (true) {
            $storageLocation === null => null,
            $storageLocation->isRobot() => $item->quantityAt($storageLocation) + $validated['amount'],
            default => $item->availableQuantityAt($storageLocation) + $validated['amount'],
        };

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

            // Priority 1b: Warn if the specific storage location would go negative
            if ($newLocationAvailableQuantity !== null && $newLocationAvailableQuantity < 0) {
                return back()->withErrors([
                    'negative_warning' => "⚠️ This adjustment will result in negative quantity at {$storageLocation->path}: {$newLocationAvailableQuantity}. ".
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

        // Both schedule a low-stock check.
        if ($storageLocation) {
            $item->adjustLocationQuantity($storageLocation, $validated['amount'], $validated['reason'] ?? 'Stock adjustment');
        } else {
            $item->adjustQuantity($validated['amount'], $validated['reason'] ?? null);
        }

        // Log stock adjustment in item history
        ItemHistory::log(
            $item,
            'stock_adjustment',
            Auth::user(),
            $validated['amount'],
            $validated['reason'] ?? null,
            $storageLocation ? [
                'storage_location_id' => $storageLocation->id,
                'storage_location_path' => $storageLocation->path,
                'amount' => $validated['amount'],
            ] : null
        );

        // Always redirect to show page, preserving returnUrl query parameter
        $showRoute = route('locations.items.show', [$location, $item]);
        if ($request->has('returnUrl')) {
            $showRoute .= '?returnUrl='.urlencode($request->query('returnUrl'));
        }

        return redirect($showRoute)
            ->with('success', 'Quantity adjusted successfully.');
    }

    /**
     * Move a quantity of an item from one storage location to another.
     */
    public function moveQuantity(Request $request, Location $location, Item $item, ItemStockMoveService $moveService)
    {
        Gate::authorize('adjustStock', $location);

        abort_if($item->location_id !== $location->id, 404);

        $validated = $request->validate([
            'from_storage_location_id' => 'required|exists:storage_locations,id|different:to_storage_location_id',
            'to_storage_location_id' => 'required|exists:storage_locations,id',
            'quantity' => 'required|integer|min:1',
            'reason' => 'nullable|string|max:255',
        ]);

        $from = StorageLocation::where('id', $validated['from_storage_location_id'])
            ->where('location_id', $location->id)
            ->firstOrFail();
        $to = StorageLocation::where('id', $validated['to_storage_location_id'])
            ->where('location_id', $location->id)
            ->firstOrFail();

        $moveService->moveQuantity($item, $from, $to, $validated['quantity'], Auth::user(), $validated['reason'] ?? null);

        $showRoute = route('locations.items.show', [$location, $item]);
        if ($request->has('returnUrl')) {
            $showRoute .= '?returnUrl='.urlencode($request->query('returnUrl'));
        }

        return redirect($showRoute)->with('success', 'Quantity moved successfully.');
    }

    /**
     * Put stock on a robot. Open to every member who can check items out, so students
     * mounting a part can record it in one step: the robot doesn't need to be one of the
     * item's storage locations yet, and an item with a single total starts tracking
     * quantity per location (see ItemStockMoveService::putOnRobot()).
     */
    public function putOnRobot(Request $request, Location $location, Item $item, ItemStockMoveService $moveService)
    {
        Gate::authorize('checkoutItems', $location);

        abort_if($item->location_id !== $location->id, 404);

        $validated = $request->validate([
            'robot_storage_location_id' => 'required|integer',
            'from_storage_location_id' => 'nullable|integer',
            'quantity' => 'required|integer|min:1',
            'reason' => 'nullable|string|max:255',
        ]);

        $robot = StorageLocation::where('id', $validated['robot_storage_location_id'])
            ->where('location_id', $location->id)
            ->first();
        if ($robot === null) {
            throw ValidationException::withMessages(['robot_storage_location_id' => 'Choose one of your team\'s robots.']);
        }

        $from = null;
        if (! empty($validated['from_storage_location_id'])) {
            $from = StorageLocation::where('id', $validated['from_storage_location_id'])
                ->where('location_id', $location->id)
                ->first();
            if ($from === null) {
                throw ValidationException::withMessages(['from_storage_location_id' => 'Choose one of your team\'s storage locations.']);
            }
        }

        $item->load(['storageLocations', 'activeCheckouts', 'outgoingTransferItems' => Item::pendingOutgoingTransferItemsEagerLoadConstraint()]);

        $moveService->putOnRobot($item, $robot, (int) $validated['quantity'], $from, Auth::user(), $validated['reason'] ?? null);

        $showRoute = route('locations.items.show', [$location, $item]);
        if ($request->has('returnUrl')) {
            $showRoute .= '?returnUrl='.urlencode($request->query('returnUrl'));
        }

        return redirect($showRoute)->with('success', "Put {$validated['quantity']} on {$robot->path}.");
    }

    /**
     * Take stock off a robot: back to storage, or removed as broken / used up. Open to
     * every member who can check items out (see ItemStockMoveService::takeOffRobot()).
     */
    public function takeOffRobot(Request $request, Location $location, Item $item, ItemStockMoveService $moveService)
    {
        Gate::authorize('checkoutItems', $location);

        abort_if($item->location_id !== $location->id, 404);

        $validated = $request->validate([
            'robot_storage_location_id' => 'required|integer',
            'outcome' => 'required|in:storage,discard',
            'to_storage_location_id' => 'nullable|integer',
            'quantity' => 'required|integer|min:1',
            'reason' => 'nullable|string|max:255',
            // 'back': return to the page it was submitted from (the robot parts page)
            'redirect' => 'nullable|in:back',
        ]);

        $robot = StorageLocation::where('id', $validated['robot_storage_location_id'])
            ->where('location_id', $location->id)
            ->first();
        if ($robot === null) {
            throw ValidationException::withMessages(['robot_storage_location_id' => 'Choose one of your team\'s robots.']);
        }

        $to = null;
        if ($validated['outcome'] === 'storage' && ! empty($validated['to_storage_location_id'])) {
            $to = StorageLocation::where('id', $validated['to_storage_location_id'])
                ->where('location_id', $location->id)
                ->first();
            if ($to === null) {
                throw ValidationException::withMessages(['to_storage_location_id' => 'Choose one of your team\'s storage locations.']);
            }
        }

        $item->load('storageLocations');

        $moveService->takeOffRobot(
            $item,
            $robot,
            (int) $validated['quantity'],
            $validated['outcome'] === 'discard',
            $to,
            Auth::user(),
            $validated['reason'] ?? null
        );

        $message = $validated['outcome'] === 'discard'
            ? "Removed {$validated['quantity']} from {$robot->path} as broken or used up."
            : "Took {$validated['quantity']} off {$robot->path}.";

        if (($validated['redirect'] ?? null) === 'back') {
            return back()->with('success', $message);
        }

        $showRoute = route('locations.items.show', [$location, $item]);
        if ($request->has('returnUrl')) {
            $showRoute .= '?returnUrl='.urlencode($request->query('returnUrl'));
        }

        return redirect($showRoute)->with('success', $message);
    }

    /**
     * Validate that per-location quantities sum to the item's total when split tracking is
     * enabled. Every location counts, robots included: stock on a robot is on hand, it just
     * isn't available.
     */
    private function validateStorageLocationQuantities(bool $splitByLocation, array $storageLocationIds, array $storageLocationQuantities, int $quantityOnHand): void
    {
        if (! $splitByLocation) {
            return;
        }

        $selectedIds = array_map('intval', $storageLocationIds);
        $sum = (int) collect($storageLocationQuantities)
            ->filter(fn ($qty, $storageLocationId) => in_array((int) $storageLocationId, $selectedIds, true))
            ->sum();

        if ($sum !== $quantityOnHand) {
            throw ValidationException::withMessages([
                'storage_location_quantities' => "Per-location quantities ({$sum}) must add up to the total quantity on hand ({$quantityOnHand}).",
            ]);
        }
    }

    /**
     * An unsplit item keeps its stock in quantity_on_hand alone; its per-location quantities
     * are all 0. Saving it with 2+ locations (or a robot) splits it, and the total becomes the
     * sum of the submitted per-location quantities. If those are all 0 while the item has
     * stock, the save would silently wipe that stock (the per-location counts were never
     * filled in), so refuse it and ask for them instead.
     *
     * @throws ValidationException
     */
    private function validateSplittingKeepsStock(Item $item, bool $splitByLocation, array $storageLocationIds, array $storageLocationQuantities): void
    {
        if (! $splitByLocation || $item->quantity_split_by_location || $item->quantity_on_hand <= 0) {
            return;
        }

        $selectedIds = array_map('intval', $storageLocationIds);
        $anyEntered = collect($storageLocationQuantities)
            ->contains(fn ($qty, $storageLocationId) => in_array((int) $storageLocationId, $selectedIds, true) && (int) $qty !== 0);

        if (! $anyEntered) {
            throw ValidationException::withMessages([
                'storage_location_quantities' => "This item has {$item->quantity_on_hand} on hand. Enter how many are at each storage location, or untick the locations it isn't in.",
            ]);
        }
    }

    /**
     * Stock is counted in single units, and a vendor pack size only changes how orders round up.
     * Setting a pack size on an item that already has stock is safe only if that stock was
     * counted in single units. An item counted in packs keeps a pack size of 1, or, at the
     * location being transitioned, goes through items:convert-to-units. The user confirms which.
     *
     * @throws ValidationException
     */
    private function validatePackSizeKeepsUnits(Item $item, UpdateItemRequest $request, int $quantityOnHand, mixed $restockThreshold): void
    {
        if (! $request->has('vendors') || $request->boolean('pack_size_units_confirmed')) {
            return;
        }

        $currentPackSizes = DB::table('item_vendor')->where('item_id', $item->id)->pluck('pack_size', 'vendor_id');

        $newlyPacked = collect($request->input('vendors', []))->contains(function ($vendor) use ($currentPackSizes) {
            $current = $currentPackSizes[$vendor['vendor_id'] ?? null] ?? null;

            return self::packSizeFromInput($vendor) > 1 && ($current === null || (int) $current <= 1);
        });

        if (! $newlyPacked) {
            return;
        }

        // Anything that will still hold a count can be in packs, not just stock: an empty item can
        // have a restock threshold, shopping list lines or open order lines that a pack size would
        // reinterpret. Stock and threshold are judged by the values being saved, so restocking an
        // empty item in the same save asks, and emptying one with nothing else left doesn't.
        $hasCounts = $quantityOnHand > 0
            || (int) $restockThreshold > 0
            || ShoppingListItem::where('item_id', $item->id)->exists()
            || PurchaseOrderItem::where('item_id', $item->id)
                ->whereHas('purchaseOrder', fn ($q) => $q->whereIn('status', ['draft', 'ordered', 'partially_received']))
                ->exists();

        if (! $hasCounts) {
            return;
        }

        $message = $quantityOnHand > 0
            ? "You're saving this item with {$quantityOnHand} on hand. A pack size means that count, the restock threshold and the shopping list are all single units, and orders round up to whole packs. "
                ."If {$quantityOnHand} is single units, confirm to save your changes. "
            : 'This item has a restock threshold, shopping list lines or open order lines. A pack size means those are all single units, and orders round up to whole packs. '
                .'If they are already single units, confirm to save your changes. ';

        throw ValidationException::withMessages([
            'pack_size_units_confirmed' => $message."If you've been counting packs, leave the pack size at 1 so they keep meaning packs.",
        ]);
    }

    /**
     * Stock that's checked out isn't on the shelf, so it can't be mounted on a robot: the
     * quantities put on robots must leave at least the open checkouts on non-robot
     * locations. Otherwise those units count as both checked out and deployed, and
     * available goes negative. (Marking a location as a robot and checking out from a
     * robot are refused for the same reason.)
     *
     * @param  array<int, int>  $robotLocationIds
     *
     * @throws ValidationException
     */
    private function validateRobotQuantitiesLeaveCheckoutsOut(Item $item, bool $splitByLocation, array $robotLocationIds, array $storageLocationQuantities, int $quantityOnHand): void
    {
        if (! $splitByLocation || empty($robotLocationIds)) {
            return;
        }

        $onRobots = (int) collect($storageLocationQuantities)
            ->filter(fn ($qty, $storageLocationId) => in_array((int) $storageLocationId, array_map('intval', $robotLocationIds), true))
            ->sum();
        $checkedOut = (int) $item->activeCheckouts()->affectsQuantity()->sum('quantity');

        if ($checkedOut > 0 && $onRobots > $quantityOnHand - $checkedOut) {
            $maxOnRobots = max(0, $quantityOnHand - $checkedOut);
            throw ValidationException::withMessages([
                'storage_location_quantities' => "{$checkedOut} of {$item->name} are checked out, so at most {$maxOnRobots} can be on robots. Keep the checked-out units on a storage location that isn't a robot, or check them in first.",
            ]);
        }
    }

    /**
     * Persist per-location quantities and restock thresholds onto the item's
     * storage-location pivot rows, recording a stock movement for each location whose
     * quantity changed. When not split, zero out quantity and clear thresholds on any
     * leftover pivot rows so stale numbers don't linger from a previous split that was
     * turned off.
     *
     * Call after syncing storage locations; $before should be read before the sync so
     * locations that were removed are recorded too.
     */
    private function applyStorageLocationQuantities(Item $item, array $storageLocationIds, array $storageLocationQuantities, array $storageLocationThresholds, bool $splitByLocation, array $before = []): void
    {
        if (! $splitByLocation) {
            DB::table('item_storage_location')->where('item_id', $item->id)->update([
                'quantity' => 0,
                'restock_threshold' => null,
                'updated_at' => now(),
            ]);

            return;
        }

        foreach (array_map('intval', $storageLocationIds) as $storageLocationId) {
            $quantity = (int) ($storageLocationQuantities[$storageLocationId] ?? 0);
            $threshold = $storageLocationThresholds[$storageLocationId] ?? null;
            $threshold = ($threshold === null || $threshold === '') ? null : (int) $threshold;

            DB::table('item_storage_location')
                ->where('item_id', $item->id)
                ->where('storage_location_id', $storageLocationId)
                ->update([
                    'quantity' => $quantity,
                    'restock_threshold' => $threshold,
                    'updated_at' => now(),
                ]);
        }

        $after = $item->pivotQuantities();
        $item->recordPivotQuantityChanges($before, $after, 'Edited on item form');

        // Checkouts made before the item was split have no location: count them against
        // its fullest non-robot location so per-location counts and moves don't lose them.
        $home = $item->storageLocations()->get()
            ->reject(fn (StorageLocation $location) => $location->isRobot())
            ->sortByDesc(fn (StorageLocation $location) => $after[$location->id] ?? 0)
            ->first();
        if ($home !== null) {
            $item->assignUnlocatedCheckoutsTo($home);
        }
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
        $categories = $this->categoryHierarchy->forLocation($location);

        $buildQuery = function (bool $applyStorageLocationFilter) use ($request, $location, $configureQuery, $defaultHideNoAvailable, $categories): array {
            $query = $this->newItemIndexQuery($location);

            if ($configureQuery !== null) {
                $configureQuery($query);
            }

            $hideNoAvailable = $this->applyItemIndexFilters($query, $request, $defaultHideNoAvailable, $applyStorageLocationFilter);

            // Filter by custom fields (AND logic - all conditions must match)
            if ($request->filled('custom_fields')) {
                $customFieldFilters = CustomFieldFilterService::parseFilters($request->input('custom_fields'));
                (new CustomFieldFilterService)->apply($query, $customFieldFilters, $location, $categories);
            }

            return [$query, $hideNoAvailable];
        };

        [$query, $hideNoAvailable] = $buildQuery(true);

        // The storage location options ignore the storage location filter itself, so picking a
        // location (or "No storage location") doesn't hide the other locations you could add.
        $storageLocationFilterActive = $request->filled('storage_location_ids') || $request->boolean('no_storage_location');
        $storageOptionsQuery = $storageLocationFilterActive ? $buildQuery(false)[0] : null;

        // Get total count before pagination for "X of Y items" display
        $totalCount = $location->items()->count();
        $filteredCount = $query->count();

        // Compute filtered metadata for dynamic filter options
        $filterMetadataService = new FilterMetadataService;
        $filteredMetadata = $filterMetadataService->computeFilteredMetadata($query, $location, $categories, $storageOptionsQuery);

        $items = $query->orderBy('name')->paginate(20)->withQueryString();
        $items->getCollection()->each->append('is_low_stock');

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
        $filters = $request->only(['search', 'category_ids', 'vendor_ids', 'storage_location_ids', 'no_storage_location', 'consumable', 'low_stock', 'low_available_stock', 'needs_review', 'custom_fields']);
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
    private function applyItemIndexFilters(Builder $query, Request $request, bool $defaultHideNoAvailable = true, bool $applyStorageLocationFilter = true): bool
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

        if ($applyStorageLocationFilter) {
            $this->applyStorageLocationFilter($query, $request);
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

        if ($request->boolean('needs_review')) {
            $query->where('needs_review', true);
        }

        if ($inventoryAge = $this->normalizeInventoryAgeFilter($request)) {
            $cutoff = now()->subDays($inventoryAge);
            // An item created inside the window was just entered with its real
            // quantity, so it counts as fresh even without an inventory count.
            $query->where('items.created_at', '<', $cutoff);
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

    /**
     * Filter by selected storage locations (including their descendants) and/or items with no
     * storage location. When both are chosen, an item matching either one is included.
     */
    private function applyStorageLocationFilter(Builder|\Illuminate\Database\Eloquent\Relations\Relation $query, Request $request): void
    {
        $storageLocationIds = $request->filled('storage_location_ids') ? (array) $request->input('storage_location_ids') : [];
        $noStorageLocation = $request->boolean('no_storage_location');

        if ($storageLocationIds === [] && ! $noStorageLocation) {
            return;
        }

        $expandedStorageLocationIds = $storageLocationIds !== [] ? StorageLocation::expandWithDescendants($storageLocationIds) : [];

        $query->where(function (Builder $q) use ($storageLocationIds, $expandedStorageLocationIds, $noStorageLocation) {
            // Locations were picked: always add this branch, even when none of them exist any
            // more (whereIn on an empty list matches nothing), so a stale id never widens the list.
            if ($storageLocationIds !== []) {
                $q->orWhereHas('storageLocations', function ($sub) use ($expandedStorageLocationIds) {
                    $sub->whereIn('storage_locations.id', $expandedStorageLocationIds);
                });
            }

            if ($noStorageLocation) {
                $q->orWhere(fn (Builder $none) => $none->withoutStorageLocation());
            }
        });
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
                $oldDisplay = $oldValue !== null ? '$'.UnitPrice::format($oldValue, ',') : '—';
                $newDisplay = $newValue !== null ? '$'.UnitPrice::format($newValue, ',') : '—';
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
     * The pack size submitted for one vendor row; a blank value means the item is sold individually.
     */
    private static function packSizeFromInput(array $vendor): int
    {
        $packSize = $vendor['pack_size'] ?? null;

        return ($packSize === null || $packSize === '') ? 1 : max(1, (int) $packSize);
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
                'pack_size' => (int) ($vendor->pivot->pack_size ?? 1),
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
                    'pack_size' => self::packSizeFromInput($vendorInfo),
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

            if ($old['pack_size'] !== $new['pack_size']) {
                $vendorChanges[] = "Pack size: {$old['pack_size']} → {$new['pack_size']}";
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
