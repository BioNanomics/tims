<?php

namespace App\Http\Controllers;

use App\Models\Category;
use App\Models\Location;
use App\Models\StorageLocation;
use App\Models\TrustRelationship;
use App\Services\CustomFieldFilterService;
use App\Services\FilterMetadataService;
use App\Services\SearchSynonymService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;

class TrustedInventoryController extends Controller
{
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
            'activeCheckouts.user',
            'outgoingTransferItems' => function ($query) {
                $query->whereHas('transfer', function ($q) {
                    $q->where('status', 'pending');
                })
                ->where(function ($q) {
                    $q->where('transfer_type', 'permanent')
                      ->orWhere(function ($subQ) {
                          $subQ->where('transfer_type', 'loan')
                               ->whereNull('actual_return_at');
                      });
                })
                ->with('transfer:id,status');
            }
        ]);

        // Search across name, SKU, and description with fuzzy matching
        if ($request->filled('search')) {
            $search = $request->input('search');

            // Split search query into words and expand synonyms
            $searchWords = SearchSynonymService::normalizeAndExpandQuery($search);

            // Get space-removed version for space-insensitive matching
            $spaceRemovedQuery = SearchSynonymService::getSpaceRemovedQuery($search);

            if (!empty($searchWords) || !empty($spaceRemovedQuery)) {
                $query->where(function ($q) use ($searchWords, $spaceRemovedQuery) {
                    // Word-by-word matching with synonym expansion (existing behavior)
                    if (!empty($searchWords)) {
                        $q->where(function ($wordQ) use ($searchWords) {
                            // For each word (or synonym group), it must appear in at least one of the searchable fields
                            // Note: We use LOWER() for case-insensitive matching across all databases
                            foreach ($searchWords as $wordOrSynonyms) {
                                $wordQ->where(function ($subQ) use ($wordOrSynonyms) {
                                    // Handle both single words and synonym arrays
                                    $words = is_array($wordOrSynonyms) ? $wordOrSynonyms : [$wordOrSynonyms];

                                    // At least one synonym must match (OR logic within synonym group)
                                    foreach ($words as $word) {
                                        $subQ->orWhere(function ($innerQ) use ($word) {
                                            $innerQ->whereRaw('LOWER(name) LIKE ?', ["%{$word}%"])
                                                 ->orWhereRaw('LOWER(sku) LIKE ?', ["%{$word}%"])
                                                 ->orWhereRaw('LOWER(notes) LIKE ?', ["%{$word}%"])
                                                 ->orWhereHas('vendors', function ($vq) use ($word) {
                                                     $vq->whereRaw('LOWER(item_vendor.item_number) LIKE ?', ["%{$word}%"])
                                                        ->orWhereRaw('LOWER(item_vendor.vendor_sku) LIKE ?', ["%{$word}%"]);
                                                 });
                                        });
                                    }
                                });
                            }
                        });
                    }

                    // Space-insensitive matching (new behavior)
                    // Matches queries like "48in" with database values like "48 inch pipe"
                    if (!empty($spaceRemovedQuery)) {
                        $q->orWhere(function ($spaceQ) use ($spaceRemovedQuery) {
                            $nameExpr = SearchSynonymService::getSpaceRemovedFieldExpression('name');
                            $skuExpr = SearchSynonymService::getSpaceRemovedFieldExpression('sku');
                            $notesExpr = SearchSynonymService::getSpaceRemovedFieldExpression('notes');

                            $spaceQ->whereRaw("{$nameExpr} LIKE ?", ["%{$spaceRemovedQuery}%"])
                                   ->orWhereRaw("{$skuExpr} LIKE ?", ["%{$spaceRemovedQuery}%"])
                                   ->orWhereRaw("{$notesExpr} LIKE ?", ["%{$spaceRemovedQuery}%"]);
                        });
                    }
                });
            }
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
        $categories = $this->getCategoriesWithHierarchy($trustedLocation);

        // Filter by custom fields (AND logic - all conditions must match)
        if ($request->filled('custom_fields')) {
            $customFieldFilters = CustomFieldFilterService::parseFilters($request->input('custom_fields'));
            (new CustomFieldFilterService())->apply($query, $customFieldFilters, $trustedLocation, $categories);
        }

        // Get total count before pagination for "X of Y items" display
        $totalCount = $trustedLocation->items()->count();
        $filteredCount = $query->count();

        // Compute filtered metadata for dynamic filter options
        $filterMetadataService = new FilterMetadataService();
        $filteredMetadata = $filterMetadataService->computeFilteredMetadata($query, $trustedLocation, $categories);

        $items = $query->orderBy('name')->paginate(20)->withQueryString();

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
            // For initiating transfers from trusted inventory
            'currentUserLocations' => $currentUserLocations,
            'canInitiateTransfer' => count($currentUserLocations) > 0,
        ]);
    }

    /**
     * Get categories with hierarchy data for tree display.
     *
     * @return \Illuminate\Support\Collection
     */
    private function getCategoriesWithHierarchy(Location $location)
    {
        // Fetch all categories with their parent relationships
        $categories = $location->categories()
            ->select(['id', 'name', 'parent_id', 'custom_fields'])
            ->orderBy('name')
            ->get();

        // Build hierarchy data: compute depth and full_path for each category
        $categoryMap = $categories->keyBy('id');

        return $categories->map(function ($category) use ($categoryMap) {
            // Compute depth and full_path by traversing up the tree
            $depth = 0;
            $pathParts = [$category->name];
            $currentId = $category->parent_id;

            while ($currentId !== null && isset($categoryMap[$currentId])) {
                $parent = $categoryMap[$currentId];
                $pathParts[] = $parent->name;
                $currentId = $parent->parent_id;
                $depth++;
                // Safety: prevent infinite loops
                if ($depth > 20) {
                    break;
                }
            }

            return [
                'id' => $category->id,
                'name' => $category->name,
                'parent_id' => $category->parent_id,
                'custom_fields' => $category->custom_fields,
                'depth' => $depth,
                'full_path' => implode(' > ', array_reverse($pathParts)),
            ];
        })->sortBy('full_path')->values();
    }

    /**
     * Get user's locations that have an active trust relationship with the trusted location.
     *
     * @param  \App\Models\User  $user
     * @param  \App\Models\Location  $trustedLocation
     * @return array<int, array{id: int, name: string}>
     */
    private function getUserLocationsWithTrust($user, Location $trustedLocation): array
    {
        if (!$user) {
            return [];
        }

        // Get user's locations where they have at least inventory_manager role
        $userLocations = $user->locations()
            ->wherePivotIn('role', ['admin', 'inventory_manager'])
            ->get();

        $result = [];

        foreach ($userLocations as $location) {
            // Check if there's an active trust relationship between this location and the trusted location
            $hasTrust = TrustRelationship::where('status', 'approved')
                ->whereNull('revoked_at')
                ->where(function ($query) use ($location, $trustedLocation) {
                    $query->where(function ($q) use ($location, $trustedLocation) {
                        $q->where('requester_location_id', $location->id)
                            ->where('requested_location_id', $trustedLocation->id);
                    })->orWhere(function ($q) use ($location, $trustedLocation) {
                        $q->where('requester_location_id', $trustedLocation->id)
                            ->where('requested_location_id', $location->id);
                    });
                })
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
