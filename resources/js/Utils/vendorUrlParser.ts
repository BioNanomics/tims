/**
 * Vendor URL Parser
 *
 * Extracts vendor and product information from pasted URLs by:
 * 1. Matching the URL domain against vendor website fields
 * 2. Extracting product numbers using vendor-configured patterns (from database)
 */

export interface VendorUrlParseResult {
    vendor: { id: number; name: string } | null;
    productNumber: string | null;
    domain: string | null;
}

/**
 * Extract domain from URL, stripping www. and m. prefixes
 */
export function extractDomain(url: string): string | null {
    try {
        const parsed = new URL(url);
        return parsed.hostname.replace(/^(www\.|m\.)/i, '').toLowerCase();
    } catch {
        return null;
    }
}

/**
 * Match a URL against available vendors by comparing domains to vendor website fields
 */
export function matchVendorByWebsite<
    T extends { id: number; name: string; website?: string | null },
>(url: string, vendors: T[]): T | null {
    const domain = extractDomain(url);
    if (!domain) return null;

    return (
        vendors.find((vendor) => {
            if (!vendor.website) return false;
            const vendorDomain = extractDomain(vendor.website);
            return vendorDomain === domain;
        }) || null
    );
}

/**
 * Maximum allowed length for regex patterns to prevent complexity attacks.
 */
const MAX_PATTERN_LENGTH = 200;

/**
 * Patterns that indicate potentially dangerous regex constructs (ReDoS vectors).
 * These patterns can cause catastrophic backtracking.
 */
const DANGEROUS_PATTERNS = [
    /\(\?[^:)]/,           // Lookahead/lookbehind (except non-capturing groups)
    /\{[0-9]+,\s*\}/,      // Unbounded repetition like {5,}
    /(\+|\*)\s*(\+|\*)/,   // Nested quantifiers like ++, *+, +*, **
    /\(\.\*\)\+/,          // (.*)+
    /\(\.\+\)\+/,          // (.+)+
    /\(\.\*\)\*/,          // (.*)*
    /\(\.\+\)\*/,          // (.+)*
];

/**
 * Validate that a regex pattern is safe to execute.
 * Returns true if the pattern is considered safe, false otherwise.
 */
export function isPatternSafe(pattern: string): boolean {
    // Check length limit
    if (pattern.length > MAX_PATTERN_LENGTH) {
        return false;
    }

    // Check for dangerous patterns
    for (const dangerous of DANGEROUS_PATTERNS) {
        if (dangerous.test(pattern)) {
            return false;
        }
    }

    // Check for large repetition bounds (e.g., {100,200})
    const repetitionMatch = pattern.match(/\{(\d+),(\d+)\}/g);
    if (repetitionMatch) {
        for (const match of repetitionMatch) {
            const bounds = match.match(/\{(\d+),(\d+)\}/);
            if (bounds) {
                const min = parseInt(bounds[1], 10);
                const max = parseInt(bounds[2], 10);
                // Disallow large repetition ranges
                if (max > 100 || max - min > 50) {
                    return false;
                }
            }
        }
    }

    return true;
}

/**
 * Extract product number from URL using a custom regex pattern.
 * The pattern should contain a capture group for the product number.
 * Includes validation to prevent ReDoS attacks.
 */
export function extractProductNumberWithPattern(
    url: string,
    pattern: string,
): string | null {
    // Validate pattern safety before execution
    if (!isPatternSafe(pattern)) {
        console.warn('Unsafe regex pattern rejected:', pattern);
        return null;
    }

    try {
        const parsedUrl = new URL(url);
        const fullPath = parsedUrl.pathname + parsedUrl.search;
        const regex = new RegExp(pattern, 'i');
        const match = fullPath.match(regex);
        if (match?.[1]) {
            return match[1];
        }
    } catch {
        // Invalid URL or regex - return null
    }
    return null;
}

/**
 * Extract product number from URL using a vendor-configured pattern.
 * Returns null if no pattern is provided or if the pattern doesn't match.
 */
export function extractProductNumber(
    url: string,
    vendorPattern?: string | null,
): string | null {
    if (!vendorPattern) {
        return null;
    }
    return extractProductNumberWithPattern(url, vendorPattern);
}

/**
 * Parse a vendor URL and return matched vendor and product number.
 * If the matched vendor has a url_product_pattern, it will be used first.
 */
export function parseVendorUrl<
    T extends {
        id: number;
        name: string;
        website?: string | null;
        url_product_pattern?: string | null;
    },
>(url: string, vendors: T[]): VendorUrlParseResult {
    const domain = extractDomain(url);
    const vendor = matchVendorByWebsite(url, vendors);
    const productNumber = extractProductNumber(url, vendor?.url_product_pattern);

    return {
        vendor: vendor ? { id: vendor.id, name: vendor.name } : null,
        productNumber,
        domain,
    };
}

