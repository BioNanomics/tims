# Vendor URL Parsing Implementation Plan

## Overview

Implement automatic URL parsing in the item vendor dialog that detects when a user pastes a vendor product URL and auto-populates:
1. **Vendor selection** - by matching the URL domain against existing vendor `website` fields
2. **Product/Item number** - by extracting from URL path using vendor-specific patterns

---

## Current State

### Relevant Components
- `resources/js/Pages/Locations/Items/Create.vue` - Item creation form
- `resources/js/Pages/Locations/Items/Edit.vue` - Item edit form
- `resources/js/Components/VendorSelectWithCreate.vue` - Vendor dropdown with create option

### Existing Vendor Data Structure
```typescript
interface Vendor {
    id: number;
    name: string;
    is_global: boolean;
    website?: string;  // e.g., "https://www.revrobotics.com"
}
```

### Current Vendor Website Data (from VendorSeeder)
| Vendor | Website |
|--------|---------|
| REV Robotics | https://www.revrobotics.com |
| AndyMark | https://www.andymark.com |
| VEX Robotics | https://www.vexrobotics.com |
| West Coast Products | https://www.wcproducts.com |
| McMaster-Carr | https://www.mcmaster.com |

---

## Proposed Implementation

### Architecture

```
┌─────────────────────────────────────────────────────────────────┐
│  Product Link Input (paste event)                               │
└─────────────────────────────────────────────────────────────────┘
                              │
                              ▼
┌─────────────────────────────────────────────────────────────────┐
│  vendorUrlParser.ts                                             │
│  ├── extractDomain(url) → "revrobotics.com"                     │
│  ├── matchVendorByWebsite(url, vendors[]) → Vendor | null       │
│  └── extractProductNumber(url, vendorName) → string | null      │
└─────────────────────────────────────────────────────────────────┘
                              │
                              ▼
┌─────────────────────────────────────────────────────────────────┐
│  Auto-populate Form Fields                                      │
│  ├── vendor_id → matched vendor's ID                            │
│  └── item_number → extracted product number                     │
└─────────────────────────────────────────────────────────────────┘
```

### Core Logic

#### 1. Domain Matching (Uses Existing Vendor Data)
```typescript
function extractDomain(url: string): string | null {
    try {
        const parsed = new URL(url);
        return parsed.hostname.replace(/^www\./, '').toLowerCase();
    } catch {
        return null;
    }
}

function matchVendorByWebsite(url: string, vendors: Vendor[]): Vendor | null {
    const domain = extractDomain(url);
    if (!domain) return null;
    
    return vendors.find(vendor => {
        if (!vendor.website) return false;
        const vendorDomain = extractDomain(vendor.website);
        return vendorDomain === domain;
    }) || null;
}
```

#### 2. Product Number Extraction (Vendor-Specific Patterns)
```typescript
// Only needed for vendors where we want to extract product numbers
const PRODUCT_PATTERNS: Record<string, ProductPattern[]> = {
    'revrobotics.com': [{
        regex: /\/(rev-[\d]+-[\d]+)\/?/i,
        transform: (m) => m.toUpperCase()  // REV-21-2520
    }],
    'mcmaster.com': [{
        regex: /\/(\d+[A-Z]\d+)\/?/i,
        transform: (m) => m.toUpperCase()  // 91251A518
    }],
    'andymark.com': [{
        regex: /\/(am-\d+)\/?/i,
        transform: (m) => m.toLowerCase()  // am-3461
    }],
    // Extensible - add more patterns as needed
};

function extractProductNumber(url: string): string | null {
    const domain = extractDomain(url);
    if (!domain) return null;
    
    const patterns = PRODUCT_PATTERNS[domain];
    if (!patterns) return null;
    
    const pathname = new URL(url).pathname;
    for (const pattern of patterns) {
        const match = pathname.match(pattern.regex);
        if (match?.[1]) {
            return pattern.transform ? pattern.transform(match[1]) : match[1];
        }
    }
    return null;
}
```

---

## Implementation Tasks

### Phase 1: Core Utility (2-3 hours)

| Task | Description |
|------|-------------|
| 1.1 | Create `resources/js/Utils/vendorUrlParser.ts` with domain extraction and vendor matching |
| 1.2 | Add product number extraction patterns for initial vendors |
| 1.3 | Create `resources/js/Utils/vendorUrlParser.test.ts` with unit tests |

### Phase 2: UI Integration (2-3 hours)

| Task | Description |
|------|-------------|
| 2.1 | Add `@paste` handler to Product Link input in `Create.vue` |
| 2.2 | Implement auto-populate logic for vendor_id and item_number |
| 2.3 | Apply same changes to `Edit.vue` |
| 2.4 | Add subtle visual feedback when auto-population occurs |

### Phase 3: Enhanced Patterns (1-2 hours)

| Task | Description |
|------|-------------|
| 3.1 | Add patterns for VEX, WCP, McMaster-Carr |
| 3.2 | Add patterns for common electronics suppliers (Digi-Key, Mouser, SparkFun) |
| 3.3 | Document pattern format for future additions |

**Total Estimate: 5-8 hours**

---

## File Changes

### New Files
| File | Purpose |
|------|---------|
| `resources/js/Utils/vendorUrlParser.ts` | URL parsing and vendor matching logic |
| `resources/js/Utils/vendorUrlParser.test.ts` | Unit tests |

### Modified Files
| File | Changes |
|------|---------|
| `resources/js/Pages/Locations/Items/Create.vue` | Add paste handler, auto-populate logic |
| `resources/js/Pages/Locations/Items/Edit.vue` | Same as Create.vue |

---

## Detailed Implementation

### vendorUrlParser.ts

```typescript
/**
 * Vendor URL Parser
 * Extracts vendor and product information from pasted URLs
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

// Product number extraction patterns by domain
// Only define patterns for vendors where URL structure is predictable
const PRODUCT_PATTERNS: Record<string, ProductPattern[]> = {
    'revrobotics.com': [
        { regex: /\/(rev-[\d]+-[\d]+)\/?$/i, transform: (m) => m.toUpperCase() },
    ],
    'andymark.com': [
        { regex: /\/(am-\d+[a-z]?)\/?$/i, transform: (m) => m.toLowerCase() },
    ],
    'vexrobotics.com': [
        { regex: /\/(\d{3}-\d{4})/i },  // 276-4847
    ],
    'wcproducts.com': [
        { regex: /\/(wcp-\d+)\/?$/i, transform: (m) => m.toUpperCase() },
    ],
    'mcmaster.com': [
        { regex: /\/(\d+[A-Z]\d+)\/?$/i, transform: (m) => m.toUpperCase() },
    ],
    'thethriftybot.com': [
        { regex: /\/products\/([\w-]+)\/?$/i },
    ],
    'digikey.com': [
        { regex: /\/(?:en\/)?products\/detail\/[^\/]+\/([^\/]+)/i },
    ],
    'mouser.com': [
        { regex: /\/ProductDetail\/([^\/\?]+)/i },
    ],
    'sparkfun.com': [
        { regex: /\/products\/(\d+)/i, transform: (m) => `SEN-${m}` },
    ],
    'adafruit.com': [
        { regex: /\/product\/(\d+)/i },
    ],
    'pololu.com': [
        { regex: /\/product\/(\d+)/i },
    ],
    'grainger.com': [
        { regex: /\/product\/([A-Z0-9]+)/i, transform: (m) => m.toUpperCase() },
    ],
};

/**
 * Extract domain from URL, stripping www. prefix
 */
export function extractDomain(url: string): string | null {
    try {
        const parsed = new URL(url);
        return parsed.hostname.replace(/^www\./, '').toLowerCase();
    } catch {
        return null;
    }
}

/**
 * Match a URL against available vendors by comparing domains
 */
export function matchVendorByWebsite<T extends { id: number; name: string; website?: string | null }>(
    url: string,
    vendors: T[]
): T | null {
    const domain = extractDomain(url);
    if (!domain) return null;

    return vendors.find(vendor => {
        if (!vendor.website) return false;
        const vendorDomain = extractDomain(vendor.website);
        return vendorDomain === domain;
    }) || null;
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
        const pathname = new URL(url).pathname;
        for (const pattern of patterns) {
            const match = pathname.match(pattern.regex);
            if (match?.[1]) {
                return pattern.transform ? pattern.transform(match[1]) : match[1];
            }
        }
    } catch {
        // Invalid URL
    }
    return null;
}

/**
 * Parse a vendor URL and return matched vendor and product number
 */
export function parseVendorUrl<T extends { id: number; name: string; website?: string | null }>(
    url: string,
    vendors: T[]
): VendorUrlParseResult {
    const domain = extractDomain(url);
    const vendor = matchVendorByWebsite(url, vendors);
    const productNumber = extractProductNumber(url);

    return {
        vendor: vendor ? { id: vendor.id, name: vendor.name } : null,
        productNumber,
        domain,
    };
}
```

---

## Vue Component Integration

### Changes to Create.vue / Edit.vue

```vue
<script setup lang="ts">
import { parseVendorUrl } from '@/Utils/vendorUrlParser';

// ... existing code ...

// Handle paste event on product link field
const handleProductLinkPaste = (event: ClipboardEvent, index: number) => {
    const pastedText = event.clipboardData?.getData('text')?.trim();
    if (!pastedText) return;

    // Only process if it looks like a URL
    if (!pastedText.startsWith('http://') && !pastedText.startsWith('https://')) {
        return;
    }

    const result = parseVendorUrl(pastedText, localVendors.value);
    const vendorAssoc = form.vendors[index];

    // Auto-select vendor if matched and not already selected
    if (result.vendor && !vendorAssoc.vendor_id) {
        vendorAssoc.vendor_id = result.vendor.id;
    }

    // Auto-fill product number if extracted and field is empty
    if (result.productNumber && !vendorAssoc.item_number) {
        vendorAssoc.item_number = result.productNumber;
    }
};
</script>

<template>
    <!-- Product Link field with paste handler -->
    <TextInput
        :id="`product_link_${index}`"
        v-model="vendorAssoc.product_link"
        type="url"
        class="mt-1 block w-full text-sm"
        placeholder="https://..."
        @paste="handleProductLinkPaste($event, index)"
    />
</template>
```

---

## Product Number Patterns Reference

| Vendor | Example URL | Pattern | Extracted |
|--------|-------------|---------|-----------|
| Rev Robotics | `/rev-21-2520/` | `/(rev-[\d]+-[\d]+)/` | `REV-21-2520` |
| AndyMark | `/am-3461/` | `/(am-\d+[a-z]?)/` | `am-3461` |
| VEX Robotics | `/276-4847.html` | `/(\d{3}-\d{4})/` | `276-4847` |
| West Coast Products | `/WCP-0925/` | `/(wcp-\d+)/` | `WCP-0925` |
| McMaster-Carr | `/91251A518/` | `/(\d+[A-Z]\d+)/` | `91251A518` |
| Digi-Key | `/products/detail/.../296-1395-ND/` | `/detail\/[^\/]+\/([^\/]+)/` | `296-1395-ND` |
| Mouser | `/ProductDetail/556-ATMEGA328P-PU` | `/ProductDetail\/([^\/\?]+)/` | `556-ATMEGA328P` |
| SparkFun | `/products/14574` | `/products\/(\d+)/` | `SEN-14574` |
| Adafruit | `/product/4295` | `/product\/(\d+)/` | `4295` |
| Pololu | `/product/1475` | `/product\/(\d+)/` | `1475` |
| Grainger | `/product/1RUE2` | `/product\/([A-Z0-9]+)/` | `1RUE2` |

---

## Edge Cases

| Edge Case | Handling |
|-----------|----------|
| URL with query params | Parse pathname only, ignore query string |
| URL with trailing slash | Patterns handle optional trailing slash |
| Vendor not in system | Return `vendor: null`, still try to extract product # |
| No product pattern defined | Return `productNumber: null`, vendor still matched |
| Invalid URL | Return all nulls, no error thrown |
| Field already has value | Don't overwrite existing values |
| Mobile/regional URLs | Domain matching handles `m.` prefix stripping |

---

## Testing Strategy

### Unit Tests (vendorUrlParser.test.ts)

```typescript
describe('vendorUrlParser', () => {
    describe('extractDomain', () => {
        it('extracts domain without www prefix', () => {
            expect(extractDomain('https://www.revrobotics.com/rev-21-2520/')).toBe('revrobotics.com');
            expect(extractDomain('https://mcmaster.com/91251A518/')).toBe('mcmaster.com');
        });

        it('returns null for invalid URLs', () => {
            expect(extractDomain('not-a-url')).toBeNull();
            expect(extractDomain('')).toBeNull();
        });
    });

    describe('matchVendorByWebsite', () => {
        const vendors = [
            { id: 1, name: 'Rev Robotics', website: 'https://www.revrobotics.com' },
            { id: 2, name: 'McMaster-Carr', website: 'https://www.mcmaster.com' },
        ];

        it('matches vendor by domain', () => {
            const result = matchVendorByWebsite('https://www.revrobotics.com/rev-21-2520/', vendors);
            expect(result?.id).toBe(1);
        });

        it('returns null for unmatched domains', () => {
            const result = matchVendorByWebsite('https://unknown-vendor.com/product', vendors);
            expect(result).toBeNull();
        });
    });

    describe('extractProductNumber', () => {
        it('extracts Rev Robotics product numbers', () => {
            expect(extractProductNumber('https://www.revrobotics.com/rev-21-2520/')).toBe('REV-21-2520');
        });

        it('extracts McMaster-Carr product numbers', () => {
            expect(extractProductNumber('https://www.mcmaster.com/91251A518/')).toBe('91251A518');
        });

        it('returns null for unknown vendors', () => {
            expect(extractProductNumber('https://unknown.com/product/123')).toBeNull();
        });
    });
});
```

---

## Future Enhancements

### 1. Database-Driven Product Patterns
Add a `url_product_pattern` column to the `vendors` table allowing admins to define extraction patterns per vendor without code changes.

### 2. Visual Feedback
Show a small toast/badge when auto-population occurs:
> "✓ Detected Rev Robotics - REV-21-2520"

### 3. Bulk Import
Allow pasting multiple URLs to create multiple vendor associations at once.

### 4. Browser Extension
Create a browser extension with "Add to TIMS" button that appears on vendor product pages.

---

*Document created: 2024-12-22*
*Status: Ready for implementation*

