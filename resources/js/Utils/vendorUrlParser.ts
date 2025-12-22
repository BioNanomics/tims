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
 * Extract product number from URL using a custom regex pattern.
 * The pattern should contain a capture group for the product number.
 */
export function extractProductNumberWithPattern(
    url: string,
    pattern: string,
): string | null {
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

