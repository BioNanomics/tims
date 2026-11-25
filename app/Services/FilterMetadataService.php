<?php

namespace App\Services;

use App\Models\Category;
use App\Models\Location;
use App\Support\FractionParser;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Service to compute available filter options based on current filtered results.
 * This enables progressive filtering where options narrow down as filters are applied.
 */
class FilterMetadataService
{
    /**
     * Compute filtered metadata for categories, vendors, storage locations, and custom fields.
     *
     * @param  Builder|\Illuminate\Database\Eloquent\Relations\HasMany  $filteredQuery  The query with all current filters applied
     * @param  Location  $location  The location being filtered
     * @param  array|\Illuminate\Support\Collection  $categories  All categories with hierarchy
     * @param  Builder|null  $storageLocationOptionsQuery  The same query without the storage location filter, if one is active
     * @return array Filtered metadata
     */
    public function computeFilteredMetadata($filteredQuery, Location $location, $categories, $storageLocationOptionsQuery = null): array
    {
        // Convert Collection to array if needed
        if ($categories instanceof \Illuminate\Support\Collection) {
            $categories = $categories->all();
        }

        // Clone the query to avoid modifying the original
        $query = clone $filteredQuery;

        // Get all items that match current filters (without pagination)
        // We need to load relationships to compute available filter options
        $filteredItems = $query->with(['categories', 'vendors', 'storageLocations'])->get();

        return [
            'categories' => $this->getAvailableCategories($filteredItems, $categories),
            'vendors' => $this->getAvailableVendors($filteredItems),
            // When given, storage location options come from a query without the storage
            // location filter, so the tree doesn't narrow to its own selection. Only the
            // pivot ids are read for it, not whole items.
            'storageLocations' => $this->getAvailableStorageLocations(
                $storageLocationOptionsQuery !== null
                    ? DB::table('item_storage_location')
                        ->whereIn('item_id', (clone $storageLocationOptionsQuery)->select('items.id'))
                        ->distinct()
                        ->pluck('storage_location_id')
                        ->all()
                    : $filteredItems->flatMap(fn ($item) => $item->storageLocations->pluck('id'))->unique()->values()->all(),
                $location
            ),
            'customFieldOptions' => $this->getAvailableCustomFieldOptions($filteredItems, $categories),
        ];
    }

    /**
     * Get categories that have at least one item in the filtered results.
     *
     * @param  array  $categories  All categories with hierarchy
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
     * @return array|null Filtered storage locations with hierarchy
     */
    private function getAvailableStorageLocations(array $availableStorageLocationIds, Location $location): ?array
    {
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
     * Build custom field definitions from filtered categories, enriched with
     * filtered options, unique values, and text suggestions from metadata.
     *
     * This consolidates the metadata-building logic previously duplicated in
     * ItemController::index() and TrustedInventoryController::index().
     *
     * @param  array  $filteredCategories  Categories returned by computeFilteredMetadata
     * @param  array  $customFieldOptions  Custom field options from computeFilteredMetadata
     * @param  int  $maxUniqueValues  Maximum unique values to show in a filter dropdown
     * @return array Custom field definitions enriched with filter metadata
     */
    public function buildCustomFieldDefinitions(array $filteredCategories, array $customFieldOptions, int $maxUniqueValues = 15): array
    {
        // Get custom field definitions from FILTERED categories only (not all categories in location)
        // This ensures custom fields only appear when they're relevant to the current filtered results
        $allCustomFields = [];
        foreach ($filteredCategories as $category) {
            $fields = is_array($category)
                ? ($category['custom_fields'] ?? [])
                : ($category->custom_fields ?? []);

            if (! empty($fields)) {
                foreach ($fields as $field) {
                    $fieldName = $field['name'];
                    if (! isset($allCustomFields[$fieldName])) {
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
        foreach ($allCustomFields as $fieldName => &$field) {
            $fieldType = $field['type'] ?? 'text';

            // For select/multiselect fields, use filtered options
            if (in_array($fieldType, ['select', 'multiselect'])) {
                $field['filtered_options'] = $customFieldOptions[$fieldName] ?? [];
            }

            // For number fields, get unique values from filtered items if there are few distinct values
            if ($fieldType === 'number') {
                if (isset($customFieldOptions[$fieldName])) {
                    $filteredValues = $customFieldOptions[$fieldName];

                    // Group by decimal value, keeping track of all string representations
                    $valueGroups = [];
                    $unparseable = [];

                    foreach ($filteredValues as $storedValue) {
                        $decimal = FractionParser::parse($storedValue);
                        if ($decimal !== null) {
                            $key = (string) round($decimal, 6);
                            if (! isset($valueGroups[$key])) {
                                $valueGroups[$key] = [
                                    'decimal' => $decimal,
                                    'representations' => [],
                                ];
                            }
                            if (! in_array($storedValue, $valueGroups[$key]['representations'])) {
                                $valueGroups[$key]['representations'][] = $storedValue;
                            }
                        } else {
                            if (! in_array($storedValue, $unparseable)) {
                                $unparseable[] = $storedValue;
                            }
                        }
                    }

                    // Sort by decimal value and build the unique values array
                    usort($valueGroups, fn ($a, $b) => $a['decimal'] <=> $b['decimal']);

                    $uniqueValues = array_map(function ($group) {
                        return [
                            'decimal' => $group['decimal'],
                            'display' => $group['representations'][0],
                            'representations' => $group['representations'],
                        ];
                    }, $valueGroups);

                    // Add unparseable values at the end
                    foreach ($unparseable as $value) {
                        $uniqueValues[] = [
                            'decimal' => null,
                            'display' => $value,
                            'representations' => [$value],
                        ];
                    }

                    // Only provide unique values if there are few distinct values
                    if (count($uniqueValues) > 0 && count($uniqueValues) <= $maxUniqueValues) {
                        $field['unique_values'] = array_values($uniqueValues);
                    }
                } else {
                    $field['unique_values'] = [];
                }
            }

            // For text fields, provide filtered text values for autocomplete suggestions
            if ($fieldType === 'text') {
                $field['filtered_text_values'] = $customFieldOptions[$fieldName] ?? [];
            }
        }
        unset($field); // Break reference

        return array_values($allCustomFields);
    }

    /**
     * Get available custom field options based on filtered items.
     *
     * @return array Custom field options that exist in filtered items
     */
    private function getAvailableCustomFieldOptions(Collection $filteredItems, array $categories): array
    {
        $availableOptions = [];

        // Build a map of all custom field definitions
        $customFieldDefinitions = [];
        foreach ($categories as $category) {
            if (! empty($category['custom_fields'])) {
                foreach ($category['custom_fields'] as $field) {
                    $fieldName = $field['name'];
                    if (! isset($customFieldDefinitions[$fieldName])) {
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

                if (! empty($uniqueValues)) {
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

                if (! empty($uniqueValues)) {
                    $availableOptions[$fieldName] = array_keys($uniqueValues);
                    // Sort numerically
                    usort($availableOptions[$fieldName], function ($a, $b) {
                        $aNum = FractionParser::parse($a);
                        $bNum = FractionParser::parse($b);
                        if ($aNum === null) {
                            return 1;
                        }
                        if ($bNum === null) {
                            return -1;
                        }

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

                if (! empty($uniqueValues)) {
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
     * @param  array  $categories  All categories with hierarchy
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
                if (! in_array($currentId, $expandedIds)) {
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
     * @param  Collection  $allStorageLocations  Root storage locations with children loaded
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
                if (! in_array($currentId, $expandedIds)) {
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
     * @param  array  &$map  Reference to the map being built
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
                    'path' => $location->path,
                    'depth' => $location->depth,
                    'parent_id' => $location->parent_id,
                    'sort_order' => $location->sort_order,
                ];

                // Recursively filter children
                if ($location->children && $location->children->isNotEmpty()) {
                    $filteredChildren = $this->filterStorageLocationHierarchy($location->children, $availableIds);
                    if (! empty($filteredChildren)) {
                        $filteredLocation['children'] = $filteredChildren;
                    }
                }

                $filtered[] = $filteredLocation;
            }
        }

        return $filtered;
    }
}
