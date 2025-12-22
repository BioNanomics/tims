/**
 * Vendor URL Parser
 *
 * Extracts vendor and product information from pasted URLs by:
 * 1. Matching the URL domain against vendor website fields
 * 2. Extracting product numbers using vendor-specific patterns
 */

export interface VendorUrlParseResult {
    vendor: { id: number; name: string } | null;
    productNumber: string | null;
    domain: string | null;
}

interface ProductPattern {
    regex: RegExp;
    transform?: (match: string) => string;
}

/**
 * Product number extraction patterns by domain.
 * Only define patterns for vendors where URL structure is predictable.
 */
const PRODUCT_PATTERNS: Record<string, ProductPattern[]> = {
    'revrobotics.com': [
        // https://www.revrobotics.com/rev-21-2520/
        // The (?:\?|$) allows matching before query string or at end
        { regex: /\/(rev-[\d]+-[\d]+)\/?(?:\?|$)/i, transform: (m) => m.toUpperCase() },
    ],
    'andymark.com': [
        // https://www.andymark.com/products/am-3461
        { regex: /\/(am-\d+[a-z]?)\/?(?:\?|$)/i, transform: (m) => m.toLowerCase() },
        { regex: /\/products\/(am-\d+[a-z]?)/i, transform: (m) => m.toLowerCase() },
    ],
    'vexrobotics.com': [
        // https://www.vexrobotics.com/276-4847.html
        { regex: /\/(\d{3}-\d{4})(?:\.html)?/i },
    ],
    'wcproducts.com': [
        // https://wcproducts.com/products/wcp-0925
        { regex: /\/(wcp-\d+)\/?(?:\?|$)/i, transform: (m) => m.toUpperCase() },
        { regex: /\/products\/(wcp-\d+)/i, transform: (m) => m.toUpperCase() },
    ],
    'mcmaster.com': [
        // https://www.mcmaster.com/91251A518/
        { regex: /\/(\d+[A-Z]\d+)\/?(?:\?|$)/i, transform: (m) => m.toUpperCase() },
        // https://www.mcmaster.com/catalog/123/456/91251A518
        { regex: /\/catalog\/[\d\/]*(\d+[A-Z]\d+)/i, transform: (m) => m.toUpperCase() },
    ],
    'thethriftybot.com': [
        // https://www.thethriftybot.com/products/thrifty-swerve-module
        { regex: /\/products\/([\w-]+)\/?(?:\?|$)/i },
    ],
    'digikey.com': [
        // https://www.digikey.com/en/products/detail/texas-instruments/296-1395-ND/123
        { regex: /\/products\/detail\/[^\/]+\/([^\/]+)/i },
    ],
    'mouser.com': [
        // https://www.mouser.com/ProductDetail/556-ATMEGA328P-PU
        { regex: /\/ProductDetail\/([^\/\?]+)/i },
    ],
    'sparkfun.com': [
        // https://www.sparkfun.com/products/14574
        { regex: /\/products\/(\d+)/i },
    ],
    'adafruit.com': [
        // https://www.adafruit.com/product/4295
        { regex: /\/product\/(\d+)/i },
    ],
    'pololu.com': [
        // https://www.pololu.com/product/1475
        { regex: /\/product\/(\d+)/i },
    ],
    'grainger.com': [
        // https://www.grainger.com/product/1RUE2
        { regex: /\/product\/([A-Z0-9]+)/i, transform: (m) => m.toUpperCase() },
    ],
    'swervedrivespecialties.com': [
        // https://www.swervedrivespecialties.com/products/mk4i-swerve-module
        { regex: /\/products\/([\w-]+)\/?(?:\?|$)/i },
    ],
    'playingwithfusion.com': [
        // https://www.playingwithfusion.com/productview.php?pdid=133
        { regex: /[?&]pdid=(\d+)/i },
    ],
};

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
 * Extract product number from URL using vendor-specific patterns
 */
export function extractProductNumber(url: string): string | null {
    const domain = extractDomain(url);
    if (!domain) return null;

    const patterns = PRODUCT_PATTERNS[domain];
    if (!patterns) return null;

    try {
        const parsedUrl = new URL(url);
        const fullPath = parsedUrl.pathname + parsedUrl.search;

        for (const pattern of patterns) {
            const match = fullPath.match(pattern.regex);
            if (match?.[1]) {
                return pattern.transform ? pattern.transform(match[1]) : match[1];
            }
        }
    } catch {
        // Invalid URL - return null
    }
    return null;
}

/**
 * Parse a vendor URL and return matched vendor and product number
 */
export function parseVendorUrl<
    T extends { id: number; name: string; website?: string | null },
>(url: string, vendors: T[]): VendorUrlParseResult {
    const domain = extractDomain(url);
    const vendor = matchVendorByWebsite(url, vendors);
    const productNumber = extractProductNumber(url);

    return {
        vendor: vendor ? { id: vendor.id, name: vendor.name } : null,
        productNumber,
        domain,
    };
}

