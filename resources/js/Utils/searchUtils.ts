/**
 * Normalize and split a search query into individual words for fuzzy matching.
 * This matches the backend normalization logic in ItemController and GlobalItemSearchController.
 * 
 * @param query - The search query string
 * @returns Array of normalized search words
 */
export function normalizeAndSplitSearchQuery(query: string): string[] {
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

    return words;
}

/**
 * Check if a text matches all words in a search query (fuzzy matching).
 * Each word in the query must appear somewhere in the text.
 * 
 * @param text - The text to search in
 * @param searchWords - Array of normalized search words
 * @returns True if all words match
 */
export function fuzzyMatch(text: string, searchWords: string[]): boolean {
    if (!text || !searchWords || searchWords.length === 0) {
        return false;
    }

    const normalizedText = text.toLowerCase();
    
    // All words must match (AND logic)
    return searchWords.every(word => normalizedText.includes(word));
}

/**
 * Check if any of the provided texts match all words in a search query.
 * 
 * @param texts - Array of texts to search in (e.g., name, SKU, vendor numbers)
 * @param searchWords - Array of normalized search words
 * @returns True if any text matches all words
 */
export function fuzzyMatchAny(texts: (string | null | undefined)[], searchWords: string[]): boolean {
    if (!searchWords || searchWords.length === 0) {
        return false;
    }

    return texts.some(text => {
        if (!text) return false;
        return fuzzyMatch(text, searchWords);
    });
}

