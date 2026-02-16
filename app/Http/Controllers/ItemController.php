<?php

namespace App\Http\Controllers;

use App\Models\Category;
use App\Models\Item;
use App\Models\ItemHistory;
use App\Models\Location;
use App\Models\StorageLocation;
use App\Services\FilterMetadataService;
use App\Services\ItemImportService;
use App\Services\SearchSynonymService;
use App\Support\FractionParser;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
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

    /**
     * Maximum depth to traverse when building category hierarchy.
     * Prevents infinite loops in case of circular references.
     */
    private const MAX_CATEGORY_DEPTH = 20;

    /**
     * Normalize quote characters in a string to straight quotes.
     * Converts curly/smart quotes to straight quotes for consistent comparison.
     */
    protected function normalizeQuotes(string $value): string
    {
        // Replace curly double quotes with straight quotes
        // U+201C (left) and U+201D (right)
        $value = str_replace([chr(0xE2).chr(0x80).chr(0x9C), chr(0xE2).chr(0x80).chr(0x9D)], '"', $value);
        // Replace curly single quotes with straight quotes
        // U+2018 (left) and U+2019 (right)
        $value = str_replace([chr(0xE2).chr(0x80).chr(0x98), chr(0xE2).chr(0x80).chr(0x99)], "'", $value);
        return $value;
    }

    /**
     * Validate custom field values against category field definitions.
     * Validates both required fields and type constraints.
     *
     * @param array $categoryIds The selected category IDs
     * @param array $customFieldValues The submitted custom field values
     * @return array Validation errors for custom fields
     */
    protected function validateCustomFields(array $categoryIds, array $customFieldValues): array
    {
        $errors = [];

        if (empty($categoryIds)) {
            return $errors;
        }

        // Get all custom field definitions from selected categories
        $categories = Category::whereIn('id', $categoryIds)->get();
        $allFields = [];

        foreach ($categories as $category) {
            if (is_array($category->custom_fields)) {
                foreach ($category->custom_fields as $field) {
                    $fieldName = $field['name'];
                    // Track all fields (if same field in multiple categories, use first definition)
                    // but if any instance is required, mark as required
                    if (!isset($allFields[$fieldName])) {
                        $allFields[$fieldName] = $field;
                    } elseif (!empty($field['required'])) {
                        $allFields[$fieldName]['required'] = true;
                    }
                }
            }
        }

        // Validate each field
        foreach ($allFields as $fieldName => $field) {
            $value = $customFieldValues[$fieldName] ?? null;
            $type = $field['type'] ?? 'text';
            $isRequired = !empty($field['required']);
            $options = $field['options'] ?? [];

            // DEBUG: Log what we're validating
            \Log::info("Custom field validation START", [
                'field_name' => $fieldName,
                'raw_value' => $value,
                'value_type' => gettype($value),
                'is_required' => $isRequired,
                'field_type' => $type,
                'options_count' => count($options),
            ]);

            // Trim string values to handle whitespace-only inputs
            if (is_string($value)) {
                $value = trim($value);
                // Normalize quote characters for consistent comparison
                $value = $this->normalizeQuotes($value);
                \Log::info("Custom field validation TRIMMED & NORMALIZED", [
                    'field_name' => $fieldName,
                    'normalized_value' => $value,
                ]);
            }

            // Normalize quote characters in options for select/multiselect fields
            if (in_array($type, ['select', 'multiselect']) && !empty($options)) {
                $options = array_map([$this, 'normalizeQuotes'], $options);
                \Log::info("Custom field validation OPTIONS NORMALIZED", [
                    'field_name' => $fieldName,
                    'normalized_options' => $options,
                ]);
            }

            // Check required fields
            if ($isRequired) {
                $isEmpty = $value === null || $value === '' || (is_array($value) && empty($value));
                \Log::info("Custom field validation REQUIRED CHECK", [
                    'field_name' => $fieldName,
                    'is_empty' => $isEmpty,
                ]);
                if ($isEmpty) {
                    $errors["custom_field_values.{$fieldName}"] = "The {$fieldName} field is required.";
                    continue; // Skip type validation for empty required fields
                }
            }

            // Skip type validation if value is empty and not required
            // This allows optional fields to be left blank
            if ($value === null || $value === '') {
                \Log::info("Custom field validation SKIPPED (empty optional)", [
                    'field_name' => $fieldName,
                    'value_is_null' => $value === null,
                    'value_is_empty_string' => $value === '',
                ]);
                continue;
            }

            // For array values (multiselect), skip if empty array
            if (is_array($value) && empty($value)) {
                \Log::info("Custom field validation SKIPPED (empty array)", [
                    'field_name' => $fieldName,
                ]);
                continue;
            }

            \Log::info("Custom field validation PROCEEDING to type validation", [
                'field_name' => $fieldName,
                'value' => $value,
                'type' => $type,
            ]);

            // Type-specific validation
            switch ($type) {
                case 'number':
                    // Accept same number/fraction formats as import service for consistency
                    // Supports decimals (1.25), simple fractions (3/4), mixed numbers (1-1/4)
                    if (!FractionParser::isValid($value)) {
                        $errors["custom_field_values.{$fieldName}"] = "The {$fieldName} field must be a number (decimals like '1.25' or fractions like '3/4' or '1-1/4').";
                    }
                    break;

                case 'date':
                    if (!$this->isValidDate($value)) {
                        $errors["custom_field_values.{$fieldName}"] = "The {$fieldName} field must be a valid date.";
                    }
                    break;

                case 'boolean':
                    // Accept same boolean-like values as import service for consistency
                    $boolValues = ['true', 'false', '1', '0', 'yes', 'no', 'y', 'n'];
                    if (!is_bool($value) && !is_int($value) && !in_array(strtolower(trim((string) $value)), $boolValues, true)) {
                        $errors["custom_field_values.{$fieldName}"] = "The {$fieldName} field must be true or false.";
                    }
                    break;

                case 'select':
                    \Log::info("Custom field validation SELECT", [
                        'field_name' => $fieldName,
                        'value' => $value,
                        'options' => $options,
                        'in_array_result' => in_array($value, $options, true),
                    ]);
                    if (!empty($options) && !in_array($value, $options, true)) {
                        \Log::error("Custom field validation SELECT FAILED", [
                            'field_name' => $fieldName,
                            'value' => $value,
                            'value_length' => strlen($value),
                            'options' => $options,
                        ]);
                        $errors["custom_field_values.{$fieldName}"] = "The {$fieldName} field must be one of: " . implode(', ', $options) . '.';
                    }
                    break;

                case 'multiselect':
                    if (!is_array($value)) {
                        $errors["custom_field_values.{$fieldName}"] = "The {$fieldName} field must be an array.";
                    } elseif (!empty($options)) {
                        $invalidValues = array_diff($value, $options);
                        if (!empty($invalidValues)) {
                            $errors["custom_field_values.{$fieldName}"] = "The {$fieldName} field contains invalid options: " . implode(', ', $invalidValues) . '.';
                        }
                    }
                    break;

                case 'text':
                default:
                    if (!is_string($value) && !is_numeric($value)) {
                        $errors["custom_field_values.{$fieldName}"] = "The {$fieldName} field must be text.";
                    }
                    break;
            }
        }

        return $errors;
    }

    /**
     * Check if a string is a valid date.
     */
    private function isValidDate(mixed $value): bool
    {
        if (!is_string($value)) {
            return false;
        }
        $timestamp = strtotime($value);
        return $timestamp !== false;
    }

    /**
     * Normalize custom field values based on their types.
     * Converts boolean-like values to actual PHP booleans for consistency.
     *
     * @param array $categoryIds The selected category IDs
     * @param array $customFieldValues The submitted custom field values
     * @return array Normalized custom field values
     */
    protected function normalizeCustomFieldValues(array $categoryIds, array $customFieldValues): array
    {
        if (empty($categoryIds) || empty($customFieldValues)) {
            return $customFieldValues;
        }

        // Get all custom field definitions from selected categories
        $categories = Category::whereIn('id', $categoryIds)->get();
        $fieldTypes = [];

        foreach ($categories as $category) {
            if (is_array($category->custom_fields)) {
                foreach ($category->custom_fields as $field) {
                    $fieldTypes[$field['name']] = $field['type'] ?? 'text';
                }
            }
        }

        // Normalize values based on field types
        $normalized = [];
        foreach ($customFieldValues as $fieldName => $value) {
            $type = $fieldTypes[$fieldName] ?? 'text';

            if ($type === 'boolean' && $value !== null && $value !== '') {
                // Convert boolean-like values to actual PHP boolean
                $normalized[$fieldName] = $this->parseBooleanValue($value);
            } elseif ($type === 'number' && $value !== null && $value !== '') {
                // Convert fraction/decimal values to float (e.g., "3/4" -> 0.75, "1-1/4" -> 1.25)
                $parsedValue = FractionParser::parse($value);
                $normalized[$fieldName] = $parsedValue !== null ? $parsedValue : $value;
            } else {
                $normalized[$fieldName] = $value;
            }
        }

        return $normalized;
    }

    /**
     * Convert a boolean-like value to actual boolean.
     * Matches the logic in ItemImportService for consistency.
     */
    protected function parseBooleanValue($value): bool
    {
        if (is_bool($value)) {
            return $value;
        }

        $falseValues = ['false', '0', 'no', 'n', ''];
        return !in_array(strtolower(trim((string) $value)), $falseValues, true);
    }

    /**
     * Display a listing of items for a location.
     */
    public function index(Request $request, Location $location): Response
    {
        Gate::authorize('view', $location);

        // Eager load relationships needed for available_quantity calculation to prevent N+1 queries
        $query = $location->items()->with([
            'categories',
            'vendors',
            'activeCheckouts',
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
            // Expand category IDs to include all descendant categories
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
            // Expand storage location IDs to include all descendant locations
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

        // Filter by low available stock (available_quantity <= restock_threshold)
        if ($request->boolean('low_available_stock')) {
            $query->whereNotNull('restock_threshold')
                ->whereRaw('quantity_on_hand - (
                    SELECT COALESCE(SUM(quantity), 0)
                    FROM item_checkouts
                    WHERE item_checkouts.item_id = items.id
                    AND item_checkouts.returned_at IS NULL
                    AND item_checkouts.is_tracking_only = false
                ) - (
                    SELECT COALESCE(SUM(
                        CASE
                            WHEN transfer_items.quantity_approved IS NOT NULL
                            THEN transfer_items.quantity_approved
                            ELSE transfer_items.quantity
                        END
                    ), 0)
                    FROM transfer_items
                    INNER JOIN transfers ON transfer_items.transfer_id = transfers.id
                    WHERE transfer_items.source_item_id = items.id
                    AND transfers.status IN (?, ?)
                    AND (
                        transfer_items.transfer_type = ?
                        OR (
                            transfer_items.transfer_type = ?
                            AND transfer_items.actual_return_at IS NULL
                        )
                    )
                ) <= restock_threshold', ['pending', 'approved', 'permanent', 'loan']);
        }

        // Filter to hide items with no available quantity
        // Default to true (hide items with no available quantity) unless explicitly set to false
        $hideNoAvailable = $request->boolean('hide_no_available', true);

        if ($hideNoAvailable) {
            $query->where(function ($q) {
                $q->whereRaw('quantity_on_hand - (
                    SELECT COALESCE(SUM(quantity), 0)
                    FROM item_checkouts
                    WHERE item_checkouts.item_id = items.id
                    AND item_checkouts.returned_at IS NULL
                ) - (
                    SELECT COALESCE(SUM(
                        CASE
                            WHEN transfer_items.quantity_approved IS NOT NULL
                            THEN transfer_items.quantity_approved
                            ELSE transfer_items.quantity
                        END
                    ), 0)
                    FROM transfer_items
                    INNER JOIN transfers ON transfer_items.transfer_id = transfers.id
                    WHERE transfer_items.source_item_id = items.id
                    AND transfers.status IN (?, ?)
                    AND (
                        transfer_items.transfer_type = ?
                        OR (
                            transfer_items.transfer_type = ?
                            AND transfer_items.actual_return_at IS NULL
                        )
                    )
                ) > 0', ['pending', 'approved', 'permanent', 'loan']);
            });
        }

        // Get all categories for the location with their hierarchy (needed for field type lookup)
        $categories = $this->getCategoriesWithHierarchy($location);

        // Filter by custom fields (AND logic - all conditions must match)
        if ($request->filled('custom_fields')) {
            $customFieldFilters = $request->input('custom_fields');

            // Decode JSON string if necessary (when coming from URL query params)
            if (is_string($customFieldFilters)) {
                $customFieldFilters = json_decode($customFieldFilters, true);
            }

            // Ensure we have a valid array
            if (!is_array($customFieldFilters)) {
                $customFieldFilters = [];
            }

            // Build a map of field types from categories
            $fieldTypes = [];
            foreach ($categories as $category) {
                if (!empty($category['custom_fields'])) {
                    foreach ($category['custom_fields'] as $field) {
                        $fieldTypes[$field['name']] = $field['type'];
                    }
                }
            }

            // Get valid field names to prevent SQL injection via JSON path manipulation
            $validFieldNames = array_keys($fieldTypes);

            foreach ($customFieldFilters as $fieldName => $filter) {
                // Security: Skip field names that don't exist in category definitions
                // This prevents JSON path injection attacks via malicious field names
                if (!in_array($fieldName, $validFieldNames, true)) {
                    continue;
                }

                $fieldType = $fieldTypes[$fieldName] ?? 'text';

                if (is_array($filter)) {
                    // Range filter (for numbers/dates)
                    $hasMin = isset($filter['min']) && $filter['min'] !== '' && $filter['min'] !== null;
                    $hasMax = isset($filter['max']) && $filter['max'] !== '' && $filter['max'] !== null;

                    if ($hasMin || $hasMax) {
                        if ($fieldType === 'number') {
                            // For number fields, we need to parse fractions for comparison
                            $minValue = $hasMin ? FractionParser::parse($filter['min']) : null;
                            $maxValue = $hasMax ? FractionParser::parse($filter['max']) : null;

                            // Filter in PHP for database compatibility and fraction parsing
                            $matchingIds = $location->items()
                                ->whereNotNull('custom_field_values')
                                ->get()
                                ->filter(function ($item) use ($fieldName, $minValue, $maxValue) {
                                    $storedValue = $item->custom_field_values[$fieldName] ?? null;
                                    $numericValue = FractionParser::parse($storedValue);
                                    if ($numericValue === null) {
                                        return false;
                                    }
                                    if ($minValue !== null && $numericValue < $minValue) {
                                        return false;
                                    }
                                    if ($maxValue !== null && $numericValue > $maxValue) {
                                        return false;
                                    }
                                    return true;
                                })
                                ->pluck('id')
                                ->all();

                            $query->whereIn('id', $matchingIds ?: [0]); // [0] ensures empty result if no matches
                        } else {
                            // For date/other fields, filter in PHP for database compatibility
                            $minFilter = $hasMin ? $filter['min'] : null;
                            $maxFilter = $hasMax ? $filter['max'] : null;
                            $matchingIds = $location->items()
                                ->whereNotNull('custom_field_values')
                                ->get()
                                ->filter(function ($item) use ($fieldName, $minFilter, $maxFilter) {
                                    $storedValue = $item->custom_field_values[$fieldName] ?? null;
                                    if ($storedValue === null) {
                                        return false;
                                    }
                                    if ($minFilter !== null && $storedValue < $minFilter) {
                                        return false;
                                    }
                                    if ($maxFilter !== null && $storedValue > $maxFilter) {
                                        return false;
                                    }
                                    return true;
                                })
                                ->pluck('id')
                                ->all();
                            $query->whereIn('id', $matchingIds ?: [0]);
                        }
                    }

                    // Multi-select: check if any of the selected values match
                    if (isset($filter['values']) && is_array($filter['values']) && !empty($filter['values'])) {
                        if ($fieldType === 'number') {
                            // For number fields, match by parsed decimal value - filter in PHP for database compatibility
                            $targetDecimals = array_map(fn($v) => FractionParser::parse($v), $filter['values']);
                            $targetDecimals = array_filter($targetDecimals, fn($v) => $v !== null);

                            $matchingIds = $location->items()
                                ->whereNotNull('custom_field_values')
                                ->get()
                                ->filter(function ($item) use ($fieldName, $targetDecimals) {
                                    $storedValue = $item->custom_field_values[$fieldName] ?? null;
                                    $numericValue = FractionParser::parse($storedValue);
                                    if ($numericValue === null) {
                                        return false;
                                    }
                                    // Check if this value matches any of the target decimals (with small epsilon for float comparison)
                                    foreach ($targetDecimals as $target) {
                                        if (abs($numericValue - $target) < 0.0001) {
                                            return true;
                                        }
                                    }
                                    return false;
                                })
                                ->pluck('id')
                                ->all();

                            $query->whereIn('id', $matchingIds ?: [0]);
                        } else {
                            // For non-number fields, use exact string match - filter in PHP for database compatibility
                            $filterValues = $filter['values'];
                            $matchingIds = $location->items()
                                ->whereNotNull('custom_field_values')
                                ->get()
                                ->filter(function ($item) use ($fieldName, $filterValues) {
                                    $storedValue = $item->custom_field_values[$fieldName] ?? null;
                                    if ($storedValue === null) {
                                        return false;
                                    }
                                    // Check if storedValue is an array (multiselect) or single value
                                    if (is_array($storedValue)) {
                                        // Check if any of the filter values exist in the stored array
                                        return count(array_intersect($filterValues, $storedValue)) > 0;
                                    } else {
                                        // Check if stored value matches any filter value
                                        return in_array($storedValue, $filterValues, true);
                                    }
                                })
                                ->pluck('id')
                                ->all();
                            $query->whereIn('id', $matchingIds ?: [0]);
                        }
                    }
                } elseif ($filter !== '' && $filter !== null) {
                    // Boolean filter
                    if ($filter === 'true' || $filter === 'false' || is_bool($filter)) {
                        $boolValue = $filter === 'true' || $filter === true;
                        // Filter in PHP for database compatibility
                        $matchingIds = $location->items()
                            ->whereNotNull('custom_field_values')
                            ->get()
                            ->filter(function ($item) use ($fieldName, $boolValue) {
                                $storedValue = $item->custom_field_values[$fieldName] ?? null;
                                if ($storedValue === null) {
                                    return false;
                                }
                                return (bool) $storedValue === $boolValue;
                            })
                            ->pluck('id')
                            ->all();
                        $query->whereIn('id', $matchingIds ?: [0]);
                    } else {
                        // Text search (partial match) - filter in PHP for database compatibility
                        $matchingIds = $location->items()
                            ->whereNotNull('custom_field_values')
                            ->get()
                            ->filter(function ($item) use ($fieldName, $filter) {
                                $storedValue = $item->custom_field_values[$fieldName] ?? null;
                                if ($storedValue === null) {
                                    return false;
                                }
                                // Case-insensitive partial match
                                return stripos((string) $storedValue, $filter) !== false;
                            })
                            ->pluck('id')
                            ->all();
                        $query->whereIn('id', $matchingIds ?: [0]);
                    }
                }
            }
        }

        // Get total count before pagination for "X of Y items" display
        $totalCount = $location->items()->count();
        $filteredCount = $query->count();

        // Compute filtered metadata for dynamic filter options
        $filterMetadataService = new FilterMetadataService();
        $filteredMetadata = $filterMetadataService->computeFilteredMetadata($query, $location, $categories);

        $items = $query->orderBy('name')->paginate(20)->withQueryString();

        // Use filtered metadata for categories, vendors, and storage locations
        $vendorsWithItems = $filteredMetadata['vendors'];
        $storageLocations = $filteredMetadata['storageLocations'];
        $filteredCategories = $filteredMetadata['categories'];

        // Get custom field definitions from FILTERED categories only (not all categories in location)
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

                    // Group by decimal value, keeping track of all string representations
                    $valueGroups = [];
                    $unparseable = []; // Track values that can't be parsed

                    foreach ($filteredValues as $storedValue) {
                        $decimal = FractionParser::parse($storedValue);
                        if ($decimal !== null) {
                            $key = (string) round($decimal, 6); // Use rounded string as key for grouping
                            if (!isset($valueGroups[$key])) {
                                $valueGroups[$key] = [
                                    'decimal' => $decimal,
                                    'representations' => [],
                                ];
                            }
                            // Track unique string representations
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

                    // Sort by decimal value and build the unique values array
                    usort($valueGroups, fn($a, $b) => $a['decimal'] <=> $b['decimal']);

                    // Create unique_values array with display info
                    // Format: [{ decimal: 1.25, display: "1-1/4", representations: ["1-1/4", "1.25"] }]
                    $uniqueValues = array_map(function ($group) {
                        // Use the first representation as the display value
                        $display = $group['representations'][0];
                        return [
                            'decimal' => $group['decimal'],
                            'display' => $display,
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

                    // Only provide unique values if there are few distinct values
                    if (count($uniqueValues) > 0 && count($uniqueValues) <= self::MAX_UNIQUE_VALUES_FOR_FILTER_LIST) {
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
        unset($field); // Break reference

        // Build filters array with actual values used
        $filters = $request->only(['search', 'category_ids', 'vendor_ids', 'storage_location_ids', 'consumable', 'low_stock', 'low_available_stock', 'custom_fields']);
        $filters['hide_no_available'] = $hideNoAvailable;

        return Inertia::render('Locations/Items/Index', [
            'location' => $location,
            'items' => $items,
            'filters' => $filters,
            'canManageInventory' => Gate::allows('manageInventory', $location),
            'categories' => $filteredCategories,
            'vendors' => $vendorsWithItems,
            'storageLocations' => $storageLocations,
            'storageLocationMode' => $location->storage_location_mode,
            'customFieldDefinitions' => array_values($allCustomFields),
            'totalCount' => $totalCount,
            'filteredCount' => $filteredCount,
        ]);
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

        // Split search query into words and expand synonyms
        $searchWords = SearchSynonymService::normalizeAndExpandQuery($query);

        // Search items in this location with fuzzy matching
        $items = $location->items();

        if (!empty($searchWords)) {
            $items->where(function ($q) use ($searchWords) {
                // For each word (or synonym group), it must appear in at least one of the searchable fields
                foreach ($searchWords as $wordOrSynonyms) {
                    $q->where(function ($subQ) use ($wordOrSynonyms) {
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
            $search = $this->normalizeQuotes($request->input('search'));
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
            $query->whereNotNull('restock_threshold')
                ->whereRaw('quantity_on_hand - (
                    SELECT COALESCE(SUM(quantity), 0)
                    FROM item_checkouts
                    WHERE item_checkouts.item_id = items.id
                    AND item_checkouts.returned_at IS NULL
                    AND item_checkouts.is_tracking_only = false
                ) - (
                    SELECT COALESCE(SUM(
                        CASE
                            WHEN transfer_items.quantity_approved IS NOT NULL
                            THEN transfer_items.quantity_approved
                            ELSE transfer_items.quantity
                        END
                    ), 0)
                    FROM transfer_items
                    INNER JOIN transfers ON transfer_items.transfer_id = transfers.id
                    WHERE transfer_items.source_item_id = items.id
                    AND transfers.status IN (?, ?)
                    AND (
                        transfer_items.transfer_type = ?
                        OR (
                            transfer_items.transfer_type = ?
                            AND transfer_items.actual_return_at IS NULL
                        )
                    )
                ) <= restock_threshold', ['pending', 'approved', 'permanent', 'loan']);
        }

        // Apply custom field filters
        if ($request->filled('custom_fields')) {
            $customFieldFilters = $request->input('custom_fields');

            // Decode JSON string if necessary (when coming from URL query params)
            if (is_string($customFieldFilters)) {
                $customFieldFilters = json_decode($customFieldFilters, true);
            }

            // Ensure we have a valid array
            if (!is_array($customFieldFilters)) {
                $customFieldFilters = [];
            }

            foreach ($customFieldFilters as $fieldName => $filter) {
                // Get field definition to determine type
                $fieldDef = null;
                $categories = Category::where('location_id', $location->id)
                    ->whereNotNull('custom_fields')
                    ->get();

                foreach ($categories as $category) {
                    $customFields = $category->custom_fields ?? [];
                    foreach ($customFields as $field) {
                        if ($field['name'] === $fieldName) {
                            $fieldDef = $field;
                            break 2;
                        }
                    }
                }

                if (!$fieldDef) {
                    continue;
                }

                $fieldType = $fieldDef['type'] ?? 'text';

                if (is_array($filter)) {
                    // Range filter (for numbers/dates)
                    $hasMin = isset($filter['min']) && $filter['min'] !== '' && $filter['min'] !== null;
                    $hasMax = isset($filter['max']) && $filter['max'] !== '' && $filter['max'] !== null;

                    if ($hasMin || $hasMax) {
                        if ($fieldType === 'number') {
                            // Parse min/max as fractions/decimals
                            $minValue = $hasMin ? FractionParser::parse($filter['min']) : null;
                            $maxValue = $hasMax ? FractionParser::parse($filter['max']) : null;

                            // Filter in PHP for database compatibility and fraction parsing
                            $matchingIds = $location->items()
                                ->whereNotNull('custom_field_values')
                                ->get()
                                ->filter(function ($item) use ($fieldName, $minValue, $maxValue) {
                                    $storedValue = $item->custom_field_values[$fieldName] ?? null;
                                    $numericValue = FractionParser::parse($storedValue);
                                    if ($numericValue === null) {
                                        return false;
                                    }
                                    if ($minValue !== null && $numericValue < $minValue) {
                                        return false;
                                    }
                                    if ($maxValue !== null && $numericValue > $maxValue) {
                                        return false;
                                    }
                                    return true;
                                })
                                ->pluck('id')
                                ->all();

                            $query->whereIn('id', $matchingIds ?: [0]); // [0] ensures empty result if no matches
                        } else {
                            // For date/other fields, filter in PHP for database compatibility
                            $minFilter = $hasMin ? $filter['min'] : null;
                            $maxFilter = $hasMax ? $filter['max'] : null;
                            $matchingIds = $location->items()
                                ->whereNotNull('custom_field_values')
                                ->get()
                                ->filter(function ($item) use ($fieldName, $minFilter, $maxFilter) {
                                    $storedValue = $item->custom_field_values[$fieldName] ?? null;
                                    if ($storedValue === null) {
                                        return false;
                                    }
                                    if ($minFilter !== null && $storedValue < $minFilter) {
                                        return false;
                                    }
                                    if ($maxFilter !== null && $storedValue > $maxFilter) {
                                        return false;
                                    }
                                    return true;
                                })
                                ->pluck('id')
                                ->all();
                            $query->whereIn('id', $matchingIds ?: [0]);
                        }
                    }

                    // Multi-select: check if any of the selected values match
                    if (isset($filter['values']) && is_array($filter['values']) && !empty($filter['values'])) {
                        if ($fieldType === 'number') {
                            // For number fields, match by parsed decimal value - filter in PHP for database compatibility
                            $targetDecimals = array_map(fn($v) => FractionParser::parse($v), $filter['values']);
                            $targetDecimals = array_filter($targetDecimals, fn($v) => $v !== null);

                            $matchingIds = $location->items()
                                ->whereNotNull('custom_field_values')
                                ->get()
                                ->filter(function ($item) use ($fieldName, $targetDecimals) {
                                    $storedValue = $item->custom_field_values[$fieldName] ?? null;
                                    $numericValue = FractionParser::parse($storedValue);
                                    if ($numericValue === null) {
                                        return false;
                                    }
                                    // Check if this value matches any of the target decimals (with small epsilon for float comparison)
                                    foreach ($targetDecimals as $target) {
                                        if (abs($numericValue - $target) < 0.0001) {
                                            return true;
                                        }
                                    }
                                    return false;
                                })
                                ->pluck('id')
                                ->all();

                            $query->whereIn('id', $matchingIds ?: [0]);
                        } else {
                            // For non-number fields, use exact string match - filter in PHP for database compatibility
                            $filterValues = $filter['values'];
                            $matchingIds = $location->items()
                                ->whereNotNull('custom_field_values')
                                ->get()
                                ->filter(function ($item) use ($fieldName, $filterValues) {
                                    $storedValue = $item->custom_field_values[$fieldName] ?? null;
                                    if ($storedValue === null) {
                                        return false;
                                    }
                                    // Check if storedValue is an array (multiselect) or single value
                                    if (is_array($storedValue)) {
                                        // Check if any of the filter values exist in the stored array
                                        return count(array_intersect($filterValues, $storedValue)) > 0;
                                    } else {
                                        // Check if stored value matches any filter value
                                        return in_array($storedValue, $filterValues, true);
                                    }
                                })
                                ->pluck('id')
                                ->all();
                            $query->whereIn('id', $matchingIds ?: [0]);
                        }
                    }
                } elseif ($filter !== '' && $filter !== null) {
                    // Boolean filter
                    if ($filter === 'true' || $filter === 'false' || is_bool($filter)) {
                        $boolValue = $filter === 'true' || $filter === true;
                        // Filter in PHP for database compatibility
                        $matchingIds = $location->items()
                            ->whereNotNull('custom_field_values')
                            ->get()
                            ->filter(function ($item) use ($fieldName, $boolValue) {
                                $storedValue = $item->custom_field_values[$fieldName] ?? null;
                                if ($storedValue === null) {
                                    return false;
                                }
                                return (bool) $storedValue === $boolValue;
                            })
                            ->pluck('id')
                            ->all();
                        $query->whereIn('id', $matchingIds ?: [0]);
                    } else {
                        // Text search (partial match) - filter in PHP for database compatibility
                        $matchingIds = $location->items()
                            ->whereNotNull('custom_field_values')
                            ->get()
                            ->filter(function ($item) use ($fieldName, $filter) {
                                $storedValue = $item->custom_field_values[$fieldName] ?? null;
                                if ($storedValue === null) {
                                    return false;
                                }
                                // Case-insensitive partial match
                                return stripos((string) $storedValue, $filter) !== false;
                            })
                            ->pluck('id')
                            ->all();
                        $query->whereIn('id', $matchingIds ?: [0]);
                    }
                }
            }
        }

        // Get all items (no pagination)
        $items = $query->orderBy('name')->get();

        // Generate CSV
        $importService = new ItemImportService();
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
        $filename = 'items-export-' . str_replace(' ', '-', strtolower($location->name)) . '-' . date('Y-m-d') . '.csv';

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
            fn() => $this->getCategoriesWithHierarchy($location)
        );

        $vendors = \App\Models\Vendor::forLocation($location->id)->orderBy('name')->get();

        // Optimized storage location loading with caching (5 levels deep)
        $storageLocations = Cache::remember(
            "location.{$location->id}.storage_locations.tree",
            1800, // 30 minutes
            function () use ($location) {
                return $location->rootStorageLocations()
                    ->with(['children' => function ($query) {
                        $query->orderBy('sort_order')->orderBy('name')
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
                            }]);
                    }])
                    ->get();
            }
        );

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
    public function store(Request $request, Location $location)
    {
        Gate::authorize('manageInventory', $location);

        $validated = $request->validate([
            'name' => 'required|string|max:255',
            'sku' => 'nullable|string|max:255',
            'price' => 'nullable|numeric|min:0',
            'cost' => 'nullable|numeric|min:0',
            'quantity_on_hand' => 'required|integer|min:0',
            'restock_threshold' => 'nullable|integer|min:0',
            'consumable' => 'required|boolean',
            'notes' => 'nullable|string',
            'storage_location' => 'nullable|string|max:255',
            'storage_location_ids' => 'nullable|array',
            'storage_location_ids.*' => 'exists:storage_locations,id',
            'custom_field_values' => 'nullable|array',
            'category_ids' => 'nullable|array',
            'category_ids.*' => 'exists:categories,id',
            'vendors' => 'nullable|array',
            'vendors.*.vendor_id' => 'required|exists:vendors,id',
            'vendors.*.item_number' => 'nullable|string|max:255',
            'vendors.*.vendor_sku' => 'nullable|string|max:255',
            'vendors.*.product_link' => 'nullable|url',
            'vendors.*.preference' => 'nullable|in:preferred,discouraged',
        ]);

        // Validate storage_location_ids belong to this location
        $storageLocationIds = $request->input('storage_location_ids', []);
        if (!empty($storageLocationIds)) {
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
        $customFieldErrors = $this->validateCustomFields($categoryIds, $customFieldValues);

        if (!empty($customFieldErrors)) {
            return back()->withErrors($customFieldErrors)->withInput();
        }

        // Normalize custom field values (e.g., convert boolean-like values to actual booleans)
        $validated['custom_field_values'] = $this->normalizeCustomFieldValues($categoryIds, $customFieldValues);

        $item = $location->items()->create($validated);

        if ($request->filled('category_ids')) {
            $item->categories()->attach($request->input('category_ids'));
        }

        // Sync storage locations
        if (!empty($storageLocationIds)) {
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
            fn() => $this->getCategoriesWithHierarchy($location)
        );

        $vendors = \App\Models\Vendor::forLocation($location->id)->orderBy('name')->get();

        // Optimized storage location loading with caching (5 levels deep)
        $storageLocations = Cache::remember(
            "location.{$location->id}.storage_locations.tree",
            1800, // 30 minutes
            function () use ($location) {
                return $location->rootStorageLocations()
                    ->with(['children' => function ($query) {
                        $query->orderBy('sort_order')->orderBy('name')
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
                            }]);
                    }])
                    ->get();
            }
        );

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
    public function update(Request $request, Location $location, Item $item)
    {
        Gate::authorize('manageInventory', $location);

        abort_if($item->location_id !== $location->id, 404);

        $validated = $request->validate([
            'name' => 'required|string|max:255',
            'sku' => 'nullable|string|max:255',
            'price' => 'nullable|numeric|min:0',
            'cost' => 'nullable|numeric|min:0',
            'quantity_on_hand' => 'required|integer|min:0',
            'restock_threshold' => 'nullable|integer|min:0',
            'consumable' => 'required|boolean',
            'notes' => 'nullable|string',
            'storage_location' => 'nullable|string|max:255',
            'storage_location_ids' => 'nullable|array',
            'storage_location_ids.*' => 'exists:storage_locations,id',
            'custom_field_values' => 'nullable|array',
            'category_ids' => 'nullable|array',
            'category_ids.*' => 'exists:categories,id',
            'vendors' => 'nullable|array',
            'vendors.*.vendor_id' => 'required|exists:vendors,id',
            'vendors.*.item_number' => 'nullable|string|max:255',
            'vendors.*.vendor_sku' => 'nullable|string|max:255',
            'vendors.*.product_link' => 'nullable|url',
            'vendors.*.preference' => 'nullable|in:preferred,discouraged',
        ]);

        // Validate storage_location_ids belong to this location
        $storageLocationIds = $request->input('storage_location_ids', []);
        if (!empty($storageLocationIds)) {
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
        $customFieldErrors = $this->validateCustomFields($categoryIds, $customFieldValues);

        if (!empty($customFieldErrors)) {
            return back()->withErrors($customFieldErrors)->withInput();
        }

        // Normalize custom field values (e.g., convert boolean-like values to actual booleans)
        $validated['custom_field_values'] = $this->normalizeCustomFieldValues($categoryIds, $customFieldValues);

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
            $showRoute .= '?returnUrl=' . urlencode($request->query('returnUrl'));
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
                    'negative_warning' => "⚠️ This adjustment will result in negative inventory: {$newQuantityOnHand} items on hand. " .
                        "Current quantity on hand: {$item->quantity_on_hand}. " .
                        "Adjustment amount: {$validated['amount']}. " .
                        "This means you'll be recording inventory you don't physically have. " .
                        "Please confirm you want to proceed.",
                ])->withInput();
            }

            // Priority 2: Warn if available quantity would go negative (but quantity on hand is still positive)
            if ($newAvailableQuantity < 0) {
                return back()->withErrors([
                    'negative_warning' => "⚠️ This adjustment will result in negative available quantity: {$newAvailableQuantity} items available. " .
                        "Current quantity on hand: {$item->quantity_on_hand}. " .
                        "Currently checked out: {$checkedOutQuantity}. " .
                        "Pending transfers: {$pendingTransferQuantity}. " .
                        "New quantity on hand: {$newQuantityOnHand}. " .
                        "This means you'll have more items committed than physically available. " .
                        "Please confirm you want to proceed.",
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
            $showRoute .= '?returnUrl=' . urlencode($request->query('returnUrl'));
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

    /**
     * Get categories with hierarchy data for tree display.
     * Uses memoization to compute paths efficiently in a single pass.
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

        // Memoization cache for computed paths: [id => ['depth' => int, 'path_parts' => array]]
        $pathCache = [];

        // Helper function to compute path with memoization
        $computePath = function ($categoryId) use ($categoryMap, &$pathCache, &$computePath) {
            // Return cached result if available
            if (isset($pathCache[$categoryId])) {
                return $pathCache[$categoryId];
            }

            $category = $categoryMap[$categoryId] ?? null;
            if (!$category) {
                return ['depth' => 0, 'path_parts' => []];
            }

            // Base case: no parent
            if ($category->parent_id === null || !isset($categoryMap[$category->parent_id])) {
                $pathCache[$categoryId] = ['depth' => 0, 'path_parts' => [$category->name]];
                return $pathCache[$categoryId];
            }

            // Recursive case: get parent's path and extend it
            $parentPath = $computePath($category->parent_id);

            // Safety check for max depth (prevents infinite loops from circular references)
            if ($parentPath['depth'] >= self::MAX_CATEGORY_DEPTH) {
                $pathCache[$categoryId] = ['depth' => $parentPath['depth'], 'path_parts' => [$category->name]];
                return $pathCache[$categoryId];
            }

            $pathCache[$categoryId] = [
                'depth' => $parentPath['depth'] + 1,
                'path_parts' => array_merge($parentPath['path_parts'], [$category->name]),
            ];
            return $pathCache[$categoryId];
        };

        return $categories->map(function ($category) use ($computePath) {
            $pathData = $computePath($category->id);

            return [
                'id' => $category->id,
                'name' => $category->name,
                'parent_id' => $category->parent_id,
                'custom_fields' => $category->custom_fields,
                'depth' => $pathData['depth'],
                'full_path' => implode(' > ', $pathData['path_parts']),
            ];
        })->sortBy('full_path')->values();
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
                $oldDisplay = $oldValue !== null ? '$' . number_format($oldValue, 2) : '—';
                $newDisplay = $newValue !== null ? '$' . number_format($newValue, 2) : '—';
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
                $oldDisplay = $oldValue !== null ? (string)$oldValue : '—';
                $newDisplay = $newValue !== null ? (string)$newValue : '—';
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
            $newCategoryNames = collect($newCategoryIds)->map(fn($id) => $newCategories[$id] ?? "ID:{$id}")->toArray();

            $added = array_diff($newCategoryNames, $oldCategoryNames);
            $removed = array_diff($oldCategoryNames, $newCategoryNames);

            if (!empty($added) || !empty($removed)) {
                $changeParts = [];
                if (!empty($removed)) {
                    $changeParts[] = 'Removed: ' . implode(', ', $removed);
                }
                if (!empty($added)) {
                    $changeParts[] = 'Added: ' . implode(', ', $added);
                }
                $changes[] = 'Categories: ' . implode('; ', $changeParts);
            }
        }

        // Track storage location changes
        $oldStorageLocationIds = $item->storageLocations->pluck('id')->sort()->values()->toArray();
        $newStorageLocationIdsSorted = collect($newStorageLocationIds)->sort()->values()->toArray();

        if ($oldStorageLocationIds != $newStorageLocationIdsSorted) {
            $oldStorageNames = $item->storageLocations->pluck('path')->toArray();
            $newStorageLocations = \App\Models\StorageLocation::whereIn('id', $newStorageLocationIds)->pluck('path', 'id');
            $newStorageNames = collect($newStorageLocationIds)->map(fn($id) => $newStorageLocations[$id] ?? "ID:{$id}")->toArray();

            $added = array_diff($newStorageNames, $oldStorageNames);
            $removed = array_diff($oldStorageNames, $newStorageNames);

            if (!empty($added) || !empty($removed)) {
                $changeParts = [];
                if (!empty($removed)) {
                    $changeParts[] = 'Removed: ' . implode(', ', $removed);
                }
                if (!empty($added)) {
                    $changeParts[] = 'Added: ' . implode(', ', $added);
                }
                $changes[] = 'Storage Locations: ' . implode('; ', $changeParts);
            }
        }

        // Track vendor changes
        $this->trackVendorChanges($item, $newVendors, $changes);

        return !empty($changes) ? implode(', ', $changes) : 'No changes detected';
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
        if (!empty($addedVendorIds)) {
            $addedNames = collect($addedVendorIds)->map(fn($id) => $newVendorData[$id]['name'])->toArray();
            $changes[] = 'Vendors Added: ' . implode(', ', $addedNames);
        }

        // Find removed vendors
        $removedVendorIds = array_diff(array_keys($oldVendors), array_keys($newVendorData));
        if (!empty($removedVendorIds)) {
            $removedNames = collect($removedVendorIds)->map(fn($id) => $oldVendors[$id]['name'])->toArray();
            $changes[] = 'Vendors Removed: ' . implode(', ', $removedNames);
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

            if (!empty($vendorChanges)) {
                $changes[] = "Vendor '{$old['name']}': " . implode(', ', $vendorChanges);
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
        return (string)$value;
    }
}
