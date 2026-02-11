<?php

namespace App\Services;

use App\Models\Category;
use App\Models\Location;
use App\Models\StorageLocation;
use App\Support\FractionParser;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/**
 * Service to compute available filter options based on current filtered results.
 * This enables progressive filtering where options narrow down as filters are applied.
 */
class FilterMetadataService
{
    /**
     * Compute filtered metadata for categories, vendors, storage locations, and custom fields.
     *
     * @param Builder|\Illuminate\Database\Eloquent\Relations\HasMany $filteredQuery The query with all current filters applied
     * @param Location $location The location being filtered
     * @param array|\Illuminate\Support\Collection $categories All categories with hierarchy
     * @return array Filtered metadata
     */
    public function computeFilteredMetadata($filteredQuery, Location $location, $categories): array
    {
        // Convert Collection to array if needed
        if ($categories instanceof \Illuminate\Support\Collection) {
            $categories = $categories->all();
        }

        // Clone the query to avoid modifying the original
        $query = clone $filteredQuery;

        // DEBUG: Check all items in location vs filtered items
        $allItemsInLocation = $location->items()->get();
        $allLengthValues = [];
        $lengthValuesByCategory = [];
        foreach ($allItemsInLocation as $item) {
            $values = $item->custom_field_values ?? [];
            if (isset($values['Length']) && $values['Length'] !== '' && $values['Length'] !== null) {
                $lengthValue = $values['Length'];
                $allLengthValues[$lengthValue] = true;

                // Track which categories have which values
                $categoryNames = $item->categories->pluck('name')->toArray();
                $categoryKey = empty($categoryNames) ? 'NO_CATEGORY' : implode(', ', $categoryNames);
                if (!isset($lengthValuesByCategory[$categoryKey])) {
                    $lengthValuesByCategory[$categoryKey] = [];
                }
                $lengthValuesByCategory[$categoryKey][$lengthValue] = true;
            }
        }
        \Log::info('FilterMetadataService - ALL items in location', [
            'total_items_in_location' => $allItemsInLocation->count(),
            'all_length_values' => array_keys($allLengthValues),
            'all_length_count' => count($allLengthValues),
            'length_values_by_category' => array_map(fn($vals) => array_keys($vals), $lengthValuesByCategory),
        ]);

        // Get all items that match current filters (without pagination)
        // We need to load relationships to compute available filter options
        $filteredItems = $query->with(['categories', 'vendors', 'storageLocations'])->get();

        return [
            'categories' => $this->getAvailableCategories($filteredItems, $categories),
            'vendors' => $this->getAvailableVendors($filteredItems),
            'storageLocations' => $this->getAvailableStorageLocations($filteredItems, $location),
            'customFieldOptions' => $this->getAvailableCustomFieldOptions($filteredItems, $categories),
        ];
    }

    /**
     * Get categories that have at least one item in the filtered results.
     *
     * @param Collection $filteredItems
     * @param array $categories All categories with hierarchy
     * @return array Filtered categories
     */
    private function getAvailableCategories(Collection $filteredItems, array $categories): array
    {
        // Get all category IDs from filtered items
        $availableCategoryIds = $filteredItems->flatMap(function ($item) {
            return $item->categories->pluck('id');
        })->unique()->values()->all();

        // Also include all ancestor categories of available categories
        // This ensures parent categories are shown if any descendant has items
        $expandedCategoryIds = $this->expandWithAncestors($availableCategoryIds, $categories);

        // Filter categories to only those that are available
        return array_values(array_filter($categories, function ($category) use ($expandedCategoryIds) {
            return in_array($category['id'], $expandedCategoryIds);
        }));
    }

    /**
     * Get vendors that have at least one item in the filtered results.
     *
     * @param Collection $filteredItems
     * @return array Filtered vendors
     */
    private function getAvailableVendors(Collection $filteredItems): array
    {
        // Get all unique vendors from filtered items
        $vendors = $filteredItems->flatMap(function ($item) {
            return $item->vendors;
        })->unique('id')->sortBy('name')->values();

        return $vendors->map(function ($vendor) {
            return [
                'id' => $vendor->id,
                'name' => $vendor->name,
            ];
        })->all();
    }

    /**
     * Get storage locations that contain at least one item in the filtered results.
     *
     * @param Collection $filteredItems
     * @param Location $location
     * @return array|null Filtered storage locations with hierarchy
     */
    private function getAvailableStorageLocations(Collection $filteredItems, Location $location): ?array
    {
        // Get all storage location IDs from filtered items
        $availableStorageLocationIds = $filteredItems->flatMap(function ($item) {
            return $item->storageLocations->pluck('id');
        })->unique()->values()->all();

        if (empty($availableStorageLocationIds)) {
            return null;
        }

        // Get all storage locations for the location with full hierarchy
        $allStorageLocations = $location->rootStorageLocations()
            ->with(['children' => function ($query) {
                $query->orderBy('sort_order')->orderBy('name')
                    ->with(['children' => function ($query) {
                        $query->orderBy('sort_order')->orderBy('name')
                            ->with(['children' => function ($query) {
                                $query->orderBy('sort_order')->orderBy('name')
                                    ->with(['children' => function ($query) {
                                        $query->orderBy('sort_order')->orderBy('name');
                                    }]);
                            }]);
                    }]);
            }])
            ->get();

        // Also include all ancestor storage locations
        // This ensures parent locations are shown if any descendant has items
        $expandedStorageLocationIds = $this->expandStorageLocationsWithAncestors(
            $availableStorageLocationIds,
            $allStorageLocations
        );

        // Filter the hierarchy to only include available storage locations
        return $this->filterStorageLocationHierarchy($allStorageLocations, $expandedStorageLocationIds);
    }

    /**
     * Get available custom field options based on filtered items.
     *
     * @param Collection $filteredItems
     * @param array $categories
     * @return array Custom field options that exist in filtered items
     */
    private function getAvailableCustomFieldOptions(Collection $filteredItems, array $categories): array
    {
        $availableOptions = [];

        // Build a map of all custom field definitions
        $customFieldDefinitions = [];
        foreach ($categories as $category) {
            if (!empty($category['custom_fields'])) {
                foreach ($category['custom_fields'] as $field) {
                    $fieldName = $field['name'];
                    if (!isset($customFieldDefinitions[$fieldName])) {
                        $customFieldDefinitions[$fieldName] = $field;
                    }
                }
            }
        }

        // For each field, collect unique values from filtered items
        foreach ($customFieldDefinitions as $fieldName => $field) {
            $fieldType = $field['type'] ?? 'text';

            if (in_array($fieldType, ['select', 'multiselect'])) {
                $uniqueValues = [];

                foreach ($filteredItems as $item) {
                    $values = $item->custom_field_values ?? [];
                    if (isset($values[$fieldName])) {
                        $value = $values[$fieldName];

                        if ($fieldType === 'multiselect' && is_array($value)) {
                            foreach ($value as $v) {
                                if ($v !== '' && $v !== null) {
                                    $uniqueValues[$v] = true;
                                }
                            }
                        } elseif ($value !== '' && $value !== null) {
                            $uniqueValues[$value] = true;
                        }
                    }
                }

                if (!empty($uniqueValues)) {
                    $availableOptions[$fieldName] = array_keys($uniqueValues);
                    sort($availableOptions[$fieldName]);
                }
            } elseif ($fieldType === 'number') {
                // For number fields, collect unique values for the value list filter
                $uniqueValues = [];

                foreach ($filteredItems as $item) {
                    $values = $item->custom_field_values ?? [];
                    if (isset($values[$fieldName])) {
                        $value = $values[$fieldName];
                        // Convert numeric values to strings for consistent handling
                        if (is_numeric($value)) {
                            $value = (string) $value;
                        }
                        if ($value !== '' && $value !== null) {
                            $uniqueValues[$value] = true;
                        }
                    }
                }

                // DEBUG: Log what we collected
                if ($fieldName === 'Length') {
                    \Log::info('FilterMetadataService - Length field debug', [
                        'total_items_checked' => $filteredItems->count(),
                        'unique_values_found' => array_keys($uniqueValues),
                        'unique_count' => count($uniqueValues),
                    ]);
                }

                if (!empty($uniqueValues)) {
                    $availableOptions[$fieldName] = array_keys($uniqueValues);
                    // Sort numerically
                    usort($availableOptions[$fieldName], function ($a, $b) {
                        $aNum = FractionParser::parse($a);
                        $bNum = FractionParser::parse($b);
                        if ($aNum === null) return 1;
                        if ($bNum === null) return -1;
                        return $aNum <=> $bNum;
                    });
                }
            } elseif ($fieldType === 'text') {
                // For text fields, collect unique values to provide autocomplete suggestions
                $uniqueValues = [];

                foreach ($filteredItems as $item) {
                    $values = $item->custom_field_values ?? [];
                    if (isset($values[$fieldName])) {
                        $value = $values[$fieldName];
                        if ($value !== '' && $value !== null && is_string($value)) {
                            // Trim and normalize the value
                            $trimmedValue = trim($value);
                            if ($trimmedValue !== '') {
                                $uniqueValues[$trimmedValue] = true;
                            }
                        }
                    }
                }

                if (!empty($uniqueValues)) {
                    $availableOptions[$fieldName] = array_keys($uniqueValues);
                    // Sort alphabetically (case-insensitive)
                    usort($availableOptions[$fieldName], function ($a, $b) {
                        return strcasecmp($a, $b);
                    });
                }
            }
        }

        return $availableOptions;
    }

    /**
     * Expand category IDs to include all ancestors.
     *
     * @param array $categoryIds
     * @param array $categories All categories with hierarchy
     * @return array Expanded category IDs including ancestors
     */
    private function expandWithAncestors(array $categoryIds, array $categories): array
    {
        $categoryMap = [];
        foreach ($categories as $category) {
            $categoryMap[$category['id']] = $category;
        }

        $expandedIds = [];
        foreach ($categoryIds as $categoryId) {
            $expandedIds[] = $categoryId;

            // Walk up the tree to include all ancestors
            $currentId = $categoryMap[$categoryId]['parent_id'] ?? null;
            while ($currentId !== null && isset($categoryMap[$currentId])) {
                if (!in_array($currentId, $expandedIds)) {
                    $expandedIds[] = $currentId;
                }
                $currentId = $categoryMap[$currentId]['parent_id'] ?? null;
            }
        }

        return $expandedIds;
    }

    /**
     * Expand storage location IDs to include all ancestors.
     *
     * @param array $storageLocationIds
     * @param Collection $allStorageLocations Root storage locations with children loaded
     * @return array Expanded storage location IDs including ancestors
     */
    private function expandStorageLocationsWithAncestors(array $storageLocationIds, Collection $allStorageLocations): array
    {
        // Build a flat map of all storage locations
        $storageLocationMap = [];
        $this->buildStorageLocationMap($allStorageLocations, $storageLocationMap);

        $expandedIds = [];
        foreach ($storageLocationIds as $locationId) {
            $expandedIds[] = $locationId;

            // Walk up the tree to include all ancestors
            $currentId = $storageLocationMap[$locationId]['parent_id'] ?? null;
            while ($currentId !== null && isset($storageLocationMap[$currentId])) {
                if (!in_array($currentId, $expandedIds)) {
                    $expandedIds[] = $currentId;
                }
                $currentId = $storageLocationMap[$currentId]['parent_id'] ?? null;
            }
        }

        return $expandedIds;
    }

    /**
     * Build a flat map of storage locations from hierarchical structure.
     *
     * @param Collection $storageLocations
     * @param array &$map Reference to the map being built
     */
    private function buildStorageLocationMap(Collection $storageLocations, array &$map): void
    {
        foreach ($storageLocations as $location) {
            $map[$location->id] = [
                'id' => $location->id,
                'parent_id' => $location->parent_id,
            ];

            if ($location->children && $location->children->isNotEmpty()) {
                $this->buildStorageLocationMap($location->children, $map);
            }
        }
    }

    /**
     * Filter storage location hierarchy to only include available locations.
     *
     * @param Collection $storageLocations
     * @param array $availableIds
     * @return array Filtered hierarchy
     */
    private function filterStorageLocationHierarchy(Collection $storageLocations, array $availableIds): array
    {
        $filtered = [];

        foreach ($storageLocations as $location) {
            if (in_array($location->id, $availableIds)) {
                $filteredLocation = [
                    'id' => $location->id,
                    'name' => $location->name,
                    'parent_id' => $location->parent_id,
                    'sort_order' => $location->sort_order,
                ];

                // Recursively filter children
                if ($location->children && $location->children->isNotEmpty()) {
                    $filteredChildren = $this->filterStorageLocationHierarchy($location->children, $availableIds);
                    if (!empty($filteredChildren)) {
                        $filteredLocation['children'] = $filteredChildren;
                    }
                }

                $filtered[] = $filteredLocation;
            }
        }

        return $filtered;
    }
}


