import { normalizeAndExpandQuery, getSpaceRemovedQuery } from './searchSynonyms';

/**
 * Normalize and split a search query into individual words for fuzzy matching.
 * This matches the backend normalization logic and expands synonyms.
 *
 * @param query - The search query string
 * @returns Array of normalized search words (may include synonym arrays)
 */
export function normalizeAndSplitSearchQuery(query: string): (string | string[])[] {
    return normalizeAndExpandQuery(query);
}

/**
 * Check if a text matches all words in a search query (fuzzy matching).
 * Each word (or synonym group) in the query must appear somewhere in the text.
 * Also supports space-insensitive matching when originalQuery is provided.
 *
 * @param text - The text to search in
 * @param searchWords - Array of normalized search words (may include synonym arrays)
 * @param originalQuery - Optional original query for space-insensitive matching
 * @returns True if all words match OR space-insensitive match succeeds
 */
export function fuzzyMatch(text: string, searchWords: (string | string[])[], originalQuery?: string): boolean {
    // Empty text never matches
    if (!text) {
        return false;
    }

    // Empty search words means no filter - everything matches
    if (!searchWords || searchWords.length === 0) {
        return true;
    }

    const normalizedText = text.toLowerCase();

    // Word-by-word matching (existing behavior)
    const wordMatch = searchWords.every(wordOrSynonyms => {
        // Handle both single words and synonym arrays
        const words = Array.isArray(wordOrSynonyms) ? wordOrSynonyms : [wordOrSynonyms];

        // At least one synonym must match (OR logic within synonym group)
        return words.some(word => normalizedText.includes(word));
    });

    // Space-insensitive matching (new behavior)
    // Matches queries like "48in" with text like "48 inch pipe" or "48""
    if (originalQuery) {
        const spaceRemovedQuery = getSpaceRemovedQuery(originalQuery);

        // Normalize text the same way as the query:
        // 1. Replace unit symbols with text equivalents
        // 2. Remove spaces, hyphens, underscores
        let spaceRemovedText = text.toLowerCase();
        spaceRemovedText = spaceRemovedText.replace(/"/g, 'in');   // " → in (inches)
        spaceRemovedText = spaceRemovedText.replace(/°/g, 'deg');  // ° → deg (degrees)
        spaceRemovedText = spaceRemovedText.replace(/[\s\-_]/g, '');

        const spaceMatch = spaceRemovedText.includes(spaceRemovedQuery);
        return wordMatch || spaceMatch;
    }

    return wordMatch;
}

/**
 * Check if any of the provided texts match all words in a search query.
 *
 * @param texts - Array of texts to search in (e.g., name, SKU, vendor numbers)
 * @param searchWords - Array of normalized search words (may include synonym arrays)
 * @param originalQuery - Optional original query for space-insensitive matching
 * @returns True if any text matches all words
 */
export function fuzzyMatchAny(texts: (string | null | undefined)[], searchWords: (string | string[])[], originalQuery?: string): boolean {
    if (!searchWords || searchWords.length === 0) {
        return false;
    }

    return texts.some(text => {
        if (!text) return false;
        return fuzzyMatch(text, searchWords, originalQuery);
    });
}
