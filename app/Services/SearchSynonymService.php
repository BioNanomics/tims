<?php

namespace App\Services;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\Relation;

/**
 * Service for handling search term synonyms and abbreviations.
 * 
 * This service expands search terms to include common synonyms and abbreviations,
 * particularly for measurement units. For example, searching for "inch" will also
 * match items containing "in", '"', "inches", etc.
 */
class SearchSynonymService
{
    /**
     * Synonym groups - each array contains equivalent terms.
     * When any term in a group is found in a search query, all terms in that group
     * are considered for matching.
     */
    protected static array $synonymGroups = [
        // Length/Distance
        ['inch', 'in', 'inches'],
        ['foot', 'ft', 'feet'],
        ['yard', 'yd', 'yards'],
        ['millimeter', 'mm', 'millimeters'],
        ['centimeter', 'cm', 'centimeters'],
        ['meter', 'm', 'meters', 'metre', 'metres'],
        ['kilometer', 'km', 'kilometers', 'kilometres'],
        
        // Weight/Mass
        ['pound', 'lb', 'lbs', 'pounds'],
        ['ounce', 'oz', 'ounces'],
        ['gram', 'g', 'grams', 'gr'],
        ['kilogram', 'kg', 'kilograms', 'kgs'],
        ['milligram', 'mg', 'milligrams'],
        
        // Volume
        ['gallon', 'gal', 'gallons'],
        ['quart', 'qt', 'quarts'],
        ['pint', 'pt', 'pints'],
        ['liter', 'l', 'liters', 'litre', 'litres'],
        ['milliliter', 'ml', 'milliliters', 'millilitres'],
        
        // Temperature
        ['fahrenheit', 'f'],
        ['celsius', 'c'],
        
        // Angle
        ['degree', 'deg', 'degrees'],
        
        // Other common abbreviations
        ['diameter', 'dia', 'diam'],
        ['gauge', 'ga', 'gage'],
    ];

    /**
     * Expand search words to include synonyms.
     * 
     * For each word in the input array, if it matches any term in a synonym group,
     * the word is replaced with all terms from that group (OR logic).
     * 
     * Example:
     *   Input: ['1', 'inch', 'pipe']
     *   Output: ['1', ['inch', 'in', 'inches'], 'pipe']
     * 
     * @param array $words Array of normalized search words
     * @return array Array where each element is either a string or an array of synonyms
     */
    public static function expandSynonyms(array $words): array
    {
        $expanded = [];
        
        foreach ($words as $word) {
            $synonymGroup = self::findSynonymGroup($word);
            
            if ($synonymGroup !== null) {
                // Found a synonym group - include all synonyms
                $expanded[] = $synonymGroup;
            } else {
                // No synonyms found - keep the original word
                $expanded[] = $word;
            }
        }
        
        return $expanded;
    }

    /**
     * Find the synonym group that contains the given word.
     * 
     * @param string $word The word to search for
     * @return array|null The synonym group if found, null otherwise
     */
    protected static function findSynonymGroup(string $word): ?array
    {
        $wordLower = mb_strtolower($word);
        
        foreach (self::$synonymGroups as $group) {
            // Check if the word matches any term in this group
            foreach ($group as $synonym) {
                if (mb_strtolower($synonym) === $wordLower) {
                    return $group;
                }
            }
        }
        
        return null;
    }

    /**
     * Get all synonym groups (useful for frontend synchronization).
     * 
     * @return array Array of synonym groups
     */
    public static function getSynonymGroups(): array
    {
        return self::$synonymGroups;
    }

    /**
     * Normalize and split a search query into individual words with synonym expansion.
     * This is a helper method that combines normalization and synonym expansion.
     *
     * @param string $query The raw search query
     * @return array Array where each element is either a string or an array of synonyms
     */
    public static function normalizeAndExpandQuery(string $query): array
    {
        // Normalize the query:
        // 1. Convert to lowercase for case-insensitive matching
        $normalized = mb_strtolower($query, 'UTF-8');

        // 2. Replace common special characters with spaces or remove them
        $specialChars = ['"', "\u{201C}", "\u{201D}", '°', "'", '`', "\u{2018}", "\u{2019}"];
        $normalized = str_replace($specialChars, ' ', $normalized);

        // 3. Remove other non-alphanumeric characters except spaces and hyphens
        $normalized = preg_replace('/[^\p{L}\p{N}\s\-]/u', ' ', $normalized);

        // 4. Split on whitespace and filter out empty strings
        $words = preg_split('/\s+/', trim($normalized), -1, PREG_SPLIT_NO_EMPTY);

        // 5. Filter out very short words (single characters) unless they're numbers
        $words = array_filter($words, function ($word) {
            return strlen($word) > 1 || is_numeric($word);
        });

        $words = array_values($words);

        // 6. Expand synonyms
        return self::expandSynonyms($words);
    }

    /**
     * Get a space-removed version of the query for space-insensitive matching.
     * This removes all spaces, hyphens, and special characters to enable matching
     * queries like "48in" with database values like "48 inch pipe".
     *
     * Special handling for unit symbols:
     * - " (inch symbol) is replaced with "in" to match the synonym system
     * - ° (degree symbol) is replaced with "deg"
     *
     * @param string $query The raw search query
     * @return string The space-removed normalized query
     */
    public static function getSpaceRemovedQuery(string $query): string
    {
        // 1. Convert to lowercase
        $normalized = mb_strtolower($query, 'UTF-8');

        // 2. Replace unit symbols with their text equivalents (matching synonym system)
        $normalized = str_replace('"', 'in', $normalized);  // " → in (inches)
        $normalized = str_replace('°', 'deg', $normalized); // ° → deg (degrees)

        // 3. Replace other special characters with nothing
        $specialChars = ["\u{201C}", "\u{201D}", "'", '`', "\u{2018}", "\u{2019}"];
        $normalized = str_replace($specialChars, '', $normalized);

        // 4. Remove all non-alphanumeric characters (including spaces and hyphens)
        $normalized = preg_replace('/[^\p{L}\p{N}]/u', '', $normalized);

        return $normalized;
    }

    /**
     * Generate SQL expression to normalize a field for space-insensitive matching.
     * This creates nested REPLACE() calls to match the normalization in getSpaceRemovedQuery().
     *
     * @param string $field The database field name (e.g., 'name', 'sku')
     * @return string The SQL expression
     */
    public static function getSpaceRemovedFieldExpression(string $field): string
    {
        // Build nested REPLACE() calls to normalize the field
        $expression = "LOWER({$field})";

        // Replace unit symbols with their text equivalents (matching getSpaceRemovedQuery)
        $expression = "REPLACE({$expression}, '\"', 'in')";  // " → in (inches)
        $expression = "REPLACE({$expression}, '°', 'deg')";  // ° → deg (degrees)

        // Remove spaces, hyphens, underscores
        $expression = "REPLACE({$expression}, ' ', '')";
        $expression = "REPLACE({$expression}, '-', '')";
        $expression = "REPLACE({$expression}, '_', '')";

        return $expression;
    }

    /**
     * Apply search filtering to a query with word-by-word synonym matching
     * and space-insensitive matching.
     *
     * @param Builder $query The query builder to apply search to
     * @param string $search The raw search string
     * @param array $searchableColumns Direct column names to search (e.g., ['name', 'sku', 'notes'])
     * @param array $searchableRelations Relations to search, keyed by relation name with column arrays.
     *                                    Supports dot notation for nested relations.
     *                                    e.g., ['vendors' => ['item_vendor.item_number', 'item_vendor.vendor_sku']]
     */
    public static function applySearch(Builder|Relation $query, string $search, array $searchableColumns, array $searchableRelations = []): void
    {
        $searchWords = self::normalizeAndExpandQuery($search);
        $spaceRemovedQuery = self::getSpaceRemovedQuery($search);

        if (empty($searchWords) && empty($spaceRemovedQuery)) {
            return;
        }

        $query->where(function ($q) use ($searchWords, $spaceRemovedQuery, $searchableColumns, $searchableRelations) {
            // Word-by-word matching with synonym expansion
            if (!empty($searchWords)) {
                $q->where(function ($wordQ) use ($searchWords, $searchableColumns, $searchableRelations) {
                    foreach ($searchWords as $wordOrSynonyms) {
                        $wordQ->where(function ($subQ) use ($wordOrSynonyms, $searchableColumns, $searchableRelations) {
                            $words = is_array($wordOrSynonyms) ? $wordOrSynonyms : [$wordOrSynonyms];

                            foreach ($words as $word) {
                                $subQ->orWhere(function ($innerQ) use ($word, $searchableColumns, $searchableRelations) {
                                    foreach ($searchableColumns as $column) {
                                        $innerQ->orWhereRaw("LOWER({$column}) LIKE ?", ["%{$word}%"]);
                                    }

                                    foreach ($searchableRelations as $relation => $columns) {
                                        $innerQ->orWhereHas($relation, function ($relQ) use ($columns, $word) {
                                            foreach ($columns as $i => $column) {
                                                if ($i === 0) {
                                                    $relQ->whereRaw("LOWER({$column}) LIKE ?", ["%{$word}%"]);
                                                } else {
                                                    $relQ->orWhereRaw("LOWER({$column}) LIKE ?", ["%{$word}%"]);
                                                }
                                            }
                                        });
                                    }
                                });
                            }
                        });
                    }
                });
            }

            // Space-insensitive matching
            if (!empty($spaceRemovedQuery)) {
                $q->orWhere(function ($spaceQ) use ($spaceRemovedQuery, $searchableColumns, $searchableRelations) {
                    foreach ($searchableColumns as $column) {
                        $expr = self::getSpaceRemovedFieldExpression($column);
                        $spaceQ->orWhereRaw("{$expr} LIKE ?", ["%{$spaceRemovedQuery}%"]);
                    }

                    foreach ($searchableRelations as $relation => $columns) {
                        $spaceQ->orWhereHas($relation, function ($relQ) use ($columns, $spaceRemovedQuery) {
                            foreach ($columns as $i => $column) {
                                $expr = self::getSpaceRemovedFieldExpression($column);
                                if ($i === 0) {
                                    $relQ->whereRaw("{$expr} LIKE ?", ["%{$spaceRemovedQuery}%"]);
                                } else {
                                    $relQ->orWhereRaw("{$expr} LIKE ?", ["%{$spaceRemovedQuery}%"]);
                                }
                            }
                        });
                    }
                });
            }
        });
    }
}

