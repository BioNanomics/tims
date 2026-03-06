<?php

namespace App\Services;

use App\Models\Location;
use App\Support\FractionParser;
use Illuminate\Support\Collection;

/**
 * Service to apply custom field filters to item queries.
 * Consolidates the custom field filtering logic that was previously
 * duplicated across ItemController::index(), ItemController::export(),
 * and TrustedInventoryController::index().
 */
class CustomFieldFilterService
{
    /**
     * Apply custom field filters to an item query.
     *
     * @param \Illuminate\Database\Eloquent\Builder|\Illuminate\Database\Eloquent\Relations\HasMany $query
     * @param array $customFieldFilters Associative array of fieldName => filter value/config
     * @param Location $location The location whose items are being filtered
     * @param array|Collection $categories Categories with hierarchy (must include 'custom_fields')
     */
    public function apply($query, array $customFieldFilters, Location $location, $categories): void
    {
        // Build a map of field types from categories
        $fieldTypes = self::buildFieldTypesMap($categories);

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
                $this->applyArrayFilter($query, $fieldName, $filter, $fieldType, $location);
            } elseif ($filter !== '' && $filter !== null) {
                $this->applyScalarFilter($query, $fieldName, $filter, $location);
            }
        }
    }

    /**
     * Parse custom field filters from a request input value.
     * Handles both JSON strings (from URL query params) and arrays.
     *
     * @param mixed $input Raw request input
     * @return array Parsed filter array
     */
    public static function parseFilters($input): array
    {
        if (is_string($input)) {
            $input = json_decode($input, true);
        }

        return is_array($input) ? $input : [];
    }

    /**
     * Build a map of field names to field types from categories.
     *
     * @param array|Collection $categories
     * @return array<string, string> Associative array of fieldName => fieldType
     */
    public static function buildFieldTypesMap($categories): array
    {
        if ($categories instanceof Collection) {
            $categories = $categories->all();
        }

        $fieldTypes = [];
        foreach ($categories as $category) {
            $fields = is_array($category)
                ? ($category['custom_fields'] ?? [])
                : ($category->custom_fields ?? []);

            if (!empty($fields)) {
                foreach ($fields as $field) {
                    $fieldTypes[$field['name']] = $field['type'];
                }
            }
        }

        return $fieldTypes;
    }

    /**
     * Apply an array-based filter (range or value list).
     */
    private function applyArrayFilter($query, string $fieldName, array $filter, string $fieldType, Location $location): void
    {
        // Range filter (for numbers/dates)
        $hasMin = isset($filter['min']) && $filter['min'] !== '' && $filter['min'] !== null;
        $hasMax = isset($filter['max']) && $filter['max'] !== '' && $filter['max'] !== null;

        if ($hasMin || $hasMax) {
            if ($fieldType === 'number') {
                $this->applyNumberRangeFilter($query, $fieldName, $filter, $hasMin, $hasMax, $location);
            } else {
                $this->applyGenericRangeFilter($query, $fieldName, $filter, $hasMin, $hasMax, $location);
            }
        }

        // Multi-select: check if any of the selected values match
        if (isset($filter['values']) && is_array($filter['values']) && !empty($filter['values'])) {
            if ($fieldType === 'number') {
                $this->applyNumberValueListFilter($query, $fieldName, $filter['values'], $location);
            } else {
                $this->applyNonNumberValueListFilter($query, $fieldName, $filter['values'], $location);
            }
        }
    }

    /**
     * Apply a scalar filter (boolean or text search).
     */
    private function applyScalarFilter($query, string $fieldName, $filter, Location $location): void
    {
        if ($filter === 'true' || $filter === 'false' || is_bool($filter)) {
            $this->applyBooleanFilter($query, $fieldName, $filter, $location);
        } else {
            $this->applyTextSearchFilter($query, $fieldName, $filter, $location);
        }
    }

    /**
     * Apply a number range filter using FractionParser.
     */
    private function applyNumberRangeFilter($query, string $fieldName, array $filter, bool $hasMin, bool $hasMax, Location $location): void
    {
        $minValue = $hasMin ? FractionParser::parse($filter['min']) : null;
        $maxValue = $hasMax ? FractionParser::parse($filter['max']) : null;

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

        $query->whereIn('id', $matchingIds ?: [0]);
    }

    /**
     * Apply a generic (date/other) range filter.
     */
    private function applyGenericRangeFilter($query, string $fieldName, array $filter, bool $hasMin, bool $hasMax, Location $location): void
    {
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

    /**
     * Apply a value list filter for number fields (decimal matching with epsilon).
     */
    private function applyNumberValueListFilter($query, string $fieldName, array $values, Location $location): void
    {
        $targetDecimals = array_map(fn($v) => FractionParser::parse($v), $values);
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
    }

    /**
     * Apply a value list filter for non-number fields (exact string matching).
     */
    private function applyNonNumberValueListFilter($query, string $fieldName, array $filterValues, Location $location): void
    {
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
                    return count(array_intersect($filterValues, $storedValue)) > 0;
                } else {
                    return in_array($storedValue, $filterValues, true);
                }
            })
            ->pluck('id')
            ->all();

        $query->whereIn('id', $matchingIds ?: [0]);
    }

    /**
     * Apply a boolean filter.
     */
    private function applyBooleanFilter($query, string $fieldName, $filter, Location $location): void
    {
        $boolValue = $filter === 'true' || $filter === true;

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
    }

    /**
     * Apply a text search filter (case-insensitive partial match).
     */
    private function applyTextSearchFilter($query, string $fieldName, string $filter, Location $location): void
    {
        $matchingIds = $location->items()
            ->whereNotNull('custom_field_values')
            ->get()
            ->filter(function ($item) use ($fieldName, $filter) {
                $storedValue = $item->custom_field_values[$fieldName] ?? null;
                if ($storedValue === null) {
                    return false;
                }
                return stripos((string) $storedValue, $filter) !== false;
            })
            ->pluck('id')
            ->all();

        $query->whereIn('id', $matchingIds ?: [0]);
    }
}
