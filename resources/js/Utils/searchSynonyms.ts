/**
 * Search synonym handling for frontend search.
 * This matches the backend SearchSynonymService logic.
 */

/**
 * Synonym groups - each array contains equivalent terms.
 * When any term in a group is found in a search query, all terms in that group
 * are considered for matching.
 * 
 * IMPORTANT: Keep this synchronized with app/Services/SearchSynonymService.php
 */
const synonymGroups: string[][] = [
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
 * Find the synonym group that contains the given word.
 * 
 * @param word - The word to search for
 * @returns The synonym group if found, null otherwise
 */
function findSynonymGroup(word: string): string[] | null {
    const wordLower = word.toLowerCase();
    
    for (const group of synonymGroups) {
        if (group.some(synonym => synonym.toLowerCase() === wordLower)) {
            return group;
        }
    }
    
    return null;
}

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
 * @param words - Array of normalized search words
 * @returns Array where each element is either a string or an array of synonyms
 */
export function expandSynonyms(words: string[]): (string | string[])[] {
    const expanded: (string | string[])[] = [];
    
    for (const word of words) {
        const synonymGroup = findSynonymGroup(word);
        
        if (synonymGroup !== null) {
            // Found a synonym group - include all synonyms
            expanded.push(synonymGroup);
        } else {
            // No synonyms found - keep the original word
            expanded.push(word);
        }
    }
    
    return expanded;
}

/**
 * Normalize and split a search query, then expand synonyms.
 * This matches the backend SearchSynonymService::normalizeAndExpandQuery logic.
 *
 * @param query - The raw search query string
 * @returns Array of normalized search words (may include synonym arrays)
 */
export function normalizeAndExpandQuery(query: string): (string | string[])[] {
    if (!query || typeof query !== 'string') {
        return [];
    }

    // Convert to lowercase for case-insensitive matching
    let normalized = query.toLowerCase();

    // Replace special characters with spaces
    // This includes quotes (both regular and smart), degree symbols, apostrophes, etc.
    normalized = normalized
        .replace(/["""''`°]/g, ' ')  // Replace quotes, degree symbols, apostrophes with spaces
        .replace(/[^\w\s-]/g, ' ')    // Remove non-alphanumeric characters except spaces and hyphens
        .trim();

    // Split on whitespace and filter out empty strings and very short words (except numbers)
    const words = normalized
        .split(/\s+/)
        .filter(word => {
            if (!word) return false;
            // Keep numbers even if single character (e.g., "1")
            if (/^\d+$/.test(word)) return true;
            // Filter out single-character non-numeric words
            return word.length > 1;
        });

    // Expand synonyms
    return expandSynonyms(words);
}

/**
 * Get all synonym groups (useful for testing/debugging).
 *
 * @returns Array of synonym groups
 */
export function getSynonymGroups(): string[][] {
    return synonymGroups;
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
 * IMPORTANT: Keep this synchronized with SearchSynonymService::getSpaceRemovedQuery()
 *
 * @param query - The raw search query
 * @returns The space-removed normalized query
 */
export function getSpaceRemovedQuery(query: string): string {
    // 1. Convert to lowercase
    let normalized = query.toLowerCase();

    // 2. Replace unit symbols with their text equivalents (matching synonym system)
    normalized = normalized.replace(/"/g, 'in');   // " → in (inches)
    normalized = normalized.replace(/°/g, 'deg');  // ° → deg (degrees)

    // 3. Replace other special characters with nothing
    const specialChars = ['\u201C', '\u201D', "'", '`', '\u2018', '\u2019'];
    specialChars.forEach(char => {
        normalized = normalized.replace(new RegExp(char, 'g'), '');
    });

    // 4. Remove all non-alphanumeric characters (including spaces and hyphens)
    normalized = normalized.replace(/[^\p{L}\p{N}]/gu, '');

    return normalized;
}
