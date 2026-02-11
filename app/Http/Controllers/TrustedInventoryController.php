<?php

namespace App\Http\Controllers;

use App\Models\Category;
use App\Models\Location;
use App\Models\StorageLocation;
use App\Models\TrustRelationship;
use App\Services\FilterMetadataService;
use App\Services\SearchSynonymService;
use App\Support\FractionParser;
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
                    $q->whereIn('status', ['pending', 'approved']);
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
            $customFieldFilters = $request->input('custom_fields');

            // Build a map of field types from categories
            $fieldTypes = [];
            foreach ($categories as $category) {
                if (!empty($category['custom_fields'])) {
                    foreach ($category['custom_fields'] as $field) {
                        $fieldTypes[$field['name']] = $field['type'];
                    }
                }
            }

            foreach ($customFieldFilters as $fieldName => $filter) {
                $fieldType = $fieldTypes[$fieldName] ?? 'text';

                if (is_array($filter)) {
                    // Value list filter (for number fields with unique values or multiselect)
                    if (isset($filter['values']) && is_array($filter['values']) && !empty($filter['values'])) {
                        $filterValues = $filter['values'];
                        if ($fieldType === 'number') {
                            // For number fields, match against decimal values
                            $query->where(function ($q) use ($fieldName, $filterValues, $trustedLocation) {
                                $matchingIds = $trustedLocation->items()
                                    ->whereNotNull('custom_field_values')
                                    ->get()
                                    ->filter(function ($item) use ($fieldName, $filterValues) {
                                        $values = $item->custom_field_values ?? [];
                                        if (!isset($values[$fieldName])) {
                                            return false;
                                        }
                                        $itemDecimal = FractionParser::parse($values[$fieldName]);
                                        if ($itemDecimal === null) {
                                            return false;
                                        }
                                        foreach ($filterValues as $filterVal) {
                                            $filterDecimal = floatval($filterVal);
                                            if (abs($itemDecimal - $filterDecimal) < 0.0001) {
                                                return true;
                                            }
                                        }
                                        return false;
                                    })
                                    ->pluck('id')
                                    ->all();
                                $q->whereIn('id', $matchingIds ?: [0]);
                            });
                        } else {
                            // For multiselect fields
                            $query->where(function ($q) use ($fieldName, $filterValues) {
                                foreach ($filterValues as $filterValue) {
                                    $q->orWhereRaw(
                                        "JSON_CONTAINS(JSON_EXTRACT(custom_field_values, ?), ?)",
                                        ['$."' . $fieldName . '"', json_encode($filterValue)]
                                    );
                                }
                            });
                        }
                    }

                    // Range filter (for numbers/dates)
                    $hasMin = isset($filter['min']) && $filter['min'] !== '' && $filter['min'] !== null;
                    $hasMax = isset($filter['max']) && $filter['max'] !== '' && $filter['max'] !== null;

                    if ($hasMin || $hasMax) {
                        if ($fieldType === 'number') {
                            $minValue = $hasMin ? FractionParser::parse($filter['min']) : null;
                            $maxValue = $hasMax ? FractionParser::parse($filter['max']) : null;

                            $matchingIds = $trustedLocation->items()
                                ->whereNotNull('custom_field_values')
                                ->get()
                                ->filter(function ($item) use ($fieldName, $minValue, $maxValue) {
                                    $values = $item->custom_field_values ?? [];
                                    if (!isset($values[$fieldName])) {
                                        return false;
                                    }
                                    $itemValue = FractionParser::parse($values[$fieldName]);
                                    if ($itemValue === null) {
                                        return false;
                                    }
                                    if ($minValue !== null && $itemValue < $minValue) {
                                        return false;
                                    }
                                    if ($maxValue !== null && $itemValue > $maxValue) {
                                        return false;
                                    }
                                    return true;
                                })
                                ->pluck('id')
                                ->all();

                            $query->whereIn('id', $matchingIds ?: [0]);
                        } else {
                            // Date range filter
                            if ($hasMin) {
                                $query->whereRaw(
                                    "JSON_UNQUOTE(JSON_EXTRACT(custom_field_values, ?)) >= ?",
                                    ['$."' . $fieldName . '"', $filter['min']]
                                );
                            }
                            if ($hasMax) {
                                $query->whereRaw(
                                    "JSON_UNQUOTE(JSON_EXTRACT(custom_field_values, ?)) <= ?",
                                    ['$."' . $fieldName . '"', $filter['max']]
                                );
                            }
                        }
                    }
                } else {
                    // Simple value filter (text, select, boolean)
                    if ($filter !== '' && $filter !== null) {
                        if ($fieldType === 'boolean') {
                            $boolValue = ($filter === 'true' || $filter === true) ? 'true' : 'false';
                            $query->whereRaw(
                                "JSON_EXTRACT(custom_field_values, ?) = ?",
                                ['$."' . $fieldName . '"', $boolValue]
                            );
                        } else {
                            $query->whereRaw(
                                "JSON_UNQUOTE(JSON_EXTRACT(custom_field_values, ?)) LIKE ?",
                                ['$."' . $fieldName . '"', '%' . $filter . '%']
                            );
                        }
                    }
                }
            }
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

        // Build custom field definitions from FILTERED categories only (not all categories in location)
        // This ensures custom fields only appear when they're relevant to the current filtered results
        $allCustomFields = [];
        foreach ($filteredCategories as $category) {
            if (!empty($category['custom_fields'])) {
                foreach ($category['custom_fields'] as $field) {
                    $fieldName = $field['name'];
                    if (!isset($allCustomFields[$fieldName])) {
                        $allCustomFields[$fieldName] = $field;
                    } else {
                        // Merge options for select/multiselect fields
                        if (isset($field['options']) && is_array($field['options'])) {
                            $existingOptions = $allCustomFields[$fieldName]['options'] ?? [];
                            $allCustomFields[$fieldName]['options'] = array_unique(
                                array_merge($existingOptions, $field['options'])
                            );
                        }
                    }
                }
            }
        }

        // Apply filtered custom field options from metadata service
        $maxUniqueValuesForList = 15;
        foreach ($allCustomFields as $fieldName => &$field) {
            $fieldType = $field['type'] ?? 'text';

            // For select/multiselect fields, use filtered options
            if (in_array($fieldType, ['select', 'multiselect'])) {
                if (isset($filteredMetadata['customFieldOptions'][$fieldName])) {
                    $field['filtered_options'] = $filteredMetadata['customFieldOptions'][$fieldName];
                } else {
                    $field['filtered_options'] = [];
                }
            }

            // For number fields, get unique values from filtered items if there are few distinct values
            if ($fieldType === 'number') {
                if (isset($filteredMetadata['customFieldOptions'][$fieldName])) {
                    $filteredValues = $filteredMetadata['customFieldOptions'][$fieldName];

                    $valueGroups = [];
                    $unparseable = []; // Track values that can't be parsed

                    foreach ($filteredValues as $storedValue) {
                        $decimal = FractionParser::parse($storedValue);
                        if ($decimal !== null) {
                            $key = (string) round($decimal, 6);
                            if (!isset($valueGroups[$key])) {
                                $valueGroups[$key] = [
                                    'decimal' => $decimal,
                                    'representations' => [],
                                ];
                            }
                            if (!in_array($storedValue, $valueGroups[$key]['representations'])) {
                                $valueGroups[$key]['representations'][] = $storedValue;
                            }
                        } else {
                            // Include unparseable values as-is so they appear in filter options
                            if (!in_array($storedValue, $unparseable)) {
                                $unparseable[] = $storedValue;
                            }
                        }
                    }

                    usort($valueGroups, fn($a, $b) => $a['decimal'] <=> $b['decimal']);

                    $uniqueValues = array_map(function ($group) {
                        return [
                            'decimal' => $group['decimal'],
                            'display' => $group['representations'][0],
                            'representations' => $group['representations'],
                        ];
                    }, $valueGroups);

                    // Add unparseable values at the end (they'll appear after sorted numeric values)
                    foreach ($unparseable as $value) {
                        $uniqueValues[] = [
                            'decimal' => null,
                            'display' => $value,
                            'representations' => [$value],
                        ];
                    }

                    if (count($uniqueValues) > 0 && count($uniqueValues) <= $maxUniqueValuesForList) {
                        $field['unique_values'] = array_values($uniqueValues);
                    }
                } else {
                    $field['unique_values'] = [];
                }
            }

            // For text fields, provide filtered text values for autocomplete suggestions
            if ($fieldType === 'text') {
                if (isset($filteredMetadata['customFieldOptions'][$fieldName])) {
                    $field['filtered_text_values'] = $filteredMetadata['customFieldOptions'][$fieldName];
                } else {
                    $field['filtered_text_values'] = [];
                }
            }
        }
        unset($field);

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
            'customFieldDefinitions' => array_values($allCustomFields),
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
