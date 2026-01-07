import { describe, it, expect } from 'vitest';
import {
    extractDomain,
    matchVendorByWebsite,
    extractProductNumber,
    extractProductNumberWithPattern,
    parseVendorUrl,
    isPatternSafe,
} from './vendorUrlParser';

describe('extractDomain', () => {
    describe('basic domain extraction', () => {
        it('extracts domain from full URL', () => {
            expect(extractDomain('https://www.revrobotics.com/rev-21-2520/')).toBe('revrobotics.com');
        });

        it('strips www. prefix', () => {
            expect(extractDomain('https://www.mcmaster.com/91251A518/')).toBe('mcmaster.com');
        });

        it('strips m. prefix (mobile)', () => {
            expect(extractDomain('https://m.mcmaster.com/91251A518/')).toBe('mcmaster.com');
        });

        it('handles URLs without www prefix', () => {
            expect(extractDomain('https://mcmaster.com/91251A518/')).toBe('mcmaster.com');
        });

        it('handles http URLs', () => {
            expect(extractDomain('http://revrobotics.com/product')).toBe('revrobotics.com');
        });

        it('handles subdomains', () => {
            expect(extractDomain('https://store.revrobotics.com/product')).toBe('store.revrobotics.com');
        });
    });

    describe('edge cases', () => {
        it('returns null for invalid URLs', () => {
            expect(extractDomain('not-a-url')).toBeNull();
        });

        it('returns null for empty string', () => {
            expect(extractDomain('')).toBeNull();
        });

        it('returns null for relative URLs', () => {
            expect(extractDomain('/product/123')).toBeNull();
        });
    });
});

describe('matchVendorByWebsite', () => {
    const vendors = [
        { id: 1, name: 'REV Robotics', website: 'https://www.revrobotics.com' },
        { id: 2, name: 'McMaster-Carr', website: 'https://www.mcmaster.com' },
        { id: 3, name: 'AndyMark', website: 'https://www.andymark.com' },
        { id: 4, name: 'No Website Vendor', website: null },
        { id: 5, name: 'Empty Website', website: '' },
    ];

    describe('successful matching', () => {
        it('matches REV Robotics by domain', () => {
            const result = matchVendorByWebsite('https://www.revrobotics.com/rev-21-2520/', vendors);
            expect(result?.id).toBe(1);
            expect(result?.name).toBe('REV Robotics');
        });

        it('matches McMaster-Carr by domain', () => {
            const result = matchVendorByWebsite('https://www.mcmaster.com/91251A518/', vendors);
            expect(result?.id).toBe(2);
        });

        it('matches without www prefix', () => {
            const result = matchVendorByWebsite('https://revrobotics.com/product', vendors);
            expect(result?.id).toBe(1);
        });

        it('matches mobile URLs', () => {
            const result = matchVendorByWebsite('https://m.mcmaster.com/product', vendors);
            expect(result?.id).toBe(2);
        });
    });

    describe('no match scenarios', () => {
        it('returns null for unmatched domains', () => {
            const result = matchVendorByWebsite('https://unknown-vendor.com/product', vendors);
            expect(result).toBeNull();
        });

        it('returns null for invalid URLs', () => {
            const result = matchVendorByWebsite('not-a-url', vendors);
            expect(result).toBeNull();
        });

        it('returns null for empty vendor list', () => {
            const result = matchVendorByWebsite('https://revrobotics.com/product', []);
            expect(result).toBeNull();
        });

        it('skips vendors with null website', () => {
            const result = matchVendorByWebsite('https://revrobotics.com/product', [
                { id: 4, name: 'No Website Vendor', website: null },
            ]);
            expect(result).toBeNull();
        });
    });
});

describe('extractProductNumber', () => {
    it('extracts product number when pattern is provided', () => {
        const pattern = '\\/products\\/(\\d+)';
        expect(extractProductNumber('https://example.com/products/14574', pattern)).toBe('14574');
    });

    it('returns null when no pattern is provided', () => {
        expect(extractProductNumber('https://example.com/products/14574')).toBeNull();
        expect(extractProductNumber('https://example.com/products/14574', null)).toBeNull();
        expect(extractProductNumber('https://example.com/products/14574', '')).toBeNull();
    });

    it('returns null when pattern does not match', () => {
        const pattern = '\\/items\\/(\\d+)';
        expect(extractProductNumber('https://example.com/products/14574', pattern)).toBeNull();
    });

    it('returns null for invalid URLs', () => {
        const pattern = '\\/products\\/(\\d+)';
        expect(extractProductNumber('not-a-url', pattern)).toBeNull();
    });
});

describe('parseVendorUrl', () => {
    const vendors = [
        { id: 1, name: 'REV Robotics', website: 'https://www.revrobotics.com', url_product_pattern: '\\/([a-z]+-\\d+-\\d+)\\/?(?:\\?|$)' },
        { id: 2, name: 'McMaster-Carr', website: 'https://www.mcmaster.com', url_product_pattern: '\\/(\\d+[A-Z]\\d+)\\/?(?:\\?|$)' },
        { id: 3, name: 'AndyMark', website: 'https://www.andymark.com', url_product_pattern: null },
    ];

    describe('full parsing with vendor patterns', () => {
        it('parses REV Robotics URL with vendor and product number', () => {
            const result = parseVendorUrl('https://www.revrobotics.com/rev-21-2520/', vendors);
            expect(result.vendor?.id).toBe(1);
            expect(result.vendor?.name).toBe('REV Robotics');
            expect(result.productNumber).toBe('rev-21-2520');
            expect(result.domain).toBe('revrobotics.com');
        });

        it('parses McMaster-Carr URL with vendor and product number', () => {
            const result = parseVendorUrl('https://www.mcmaster.com/91251A518/', vendors);
            expect(result.vendor?.id).toBe(2);
            expect(result.productNumber).toBe('91251A518');
        });
    });

    describe('partial matches', () => {
        it('matches vendor but returns null product number when no pattern configured', () => {
            const result = parseVendorUrl('https://www.andymark.com/products/am-1234', vendors);
            expect(result.vendor?.id).toBe(3);
            expect(result.productNumber).toBeNull();
        });

        it('matches vendor but returns null product number for non-matching URLs', () => {
            const result = parseVendorUrl('https://www.revrobotics.com/about-us/', vendors);
            expect(result.vendor?.id).toBe(1);
            expect(result.productNumber).toBeNull();
        });

        it('returns null product number for unknown vendors (no pattern to use)', () => {
            const result = parseVendorUrl('https://www.sparkfun.com/products/14574', vendors);
            expect(result.vendor).toBeNull();
            expect(result.productNumber).toBeNull();
        });
    });

    describe('no matches', () => {
        it('returns nulls for completely unknown URL', () => {
            const result = parseVendorUrl('https://example.com/page', vendors);
            expect(result.vendor).toBeNull();
            expect(result.productNumber).toBeNull();
            expect(result.domain).toBe('example.com');
        });

        it('returns nulls for invalid URL', () => {
            const result = parseVendorUrl('not-a-url', vendors);
            expect(result.vendor).toBeNull();
            expect(result.productNumber).toBeNull();
            expect(result.domain).toBeNull();
        });
    });

    describe('edge cases', () => {
        it('handles URLs with query parameters', () => {
            const result = parseVendorUrl('https://www.revrobotics.com/rev-21-2520/?qty=10', vendors);
            expect(result.vendor?.id).toBe(1);
            expect(result.productNumber).toBe('rev-21-2520');
        });

        it('handles URLs with hash fragments', () => {
            const result = parseVendorUrl('https://www.mcmaster.com/91251A518/#reviews', vendors);
            expect(result.productNumber).toBe('91251A518');
        });

        it('handles empty vendor list', () => {
            const result = parseVendorUrl('https://www.revrobotics.com/rev-21-2520/', []);
            expect(result.vendor).toBeNull();
            expect(result.productNumber).toBeNull();
        });
    });
});

describe('extractProductNumberWithPattern', () => {
    it('extracts product number using custom pattern', () => {
        const url = 'https://example.com/items/SKU-12345';
        const pattern = '\\/items\\/(SKU-\\d+)';
        expect(extractProductNumberWithPattern(url, pattern)).toBe('SKU-12345');
    });

    it('returns null for non-matching pattern', () => {
        const url = 'https://example.com/products/abc';
        const pattern = '\\/items\\/(\\d+)';
        expect(extractProductNumberWithPattern(url, pattern)).toBeNull();
    });

    it('returns null for invalid regex pattern', () => {
        const url = 'https://example.com/products/123';
        const pattern = '[invalid(regex';
        expect(extractProductNumberWithPattern(url, pattern)).toBeNull();
    });

    it('returns null for invalid URL', () => {
        const url = 'not-a-url';
        const pattern = '\\/products\\/(\\d+)';
        expect(extractProductNumberWithPattern(url, pattern)).toBeNull();
    });

    it('handles query string patterns', () => {
        const url = 'https://example.com/view?item=ABC123&qty=5';
        const pattern = '[?&]item=([A-Z0-9]+)';
        expect(extractProductNumberWithPattern(url, pattern)).toBe('ABC123');
    });
});

describe('vendor-provided patterns', () => {
    it('uses vendor pattern when provided to extractProductNumber', () => {
        const url = 'https://example.com/custom/PROD-999';
        const vendorPattern = '\\/custom\\/(PROD-\\d+)';
        expect(extractProductNumber(url, vendorPattern)).toBe('PROD-999');
    });

    it('returns null when vendor pattern does not match', () => {
        const url = 'https://www.mcmaster.com/91251A518/';
        const vendorPattern = '\\/nonexistent\\/(\\d+)';
        expect(extractProductNumber(url, vendorPattern)).toBeNull();
    });

    it('uses vendor pattern in parseVendorUrl', () => {
        const vendors = [
            {
                id: 1,
                name: 'Custom Vendor',
                website: 'https://customvendor.com',
                url_product_pattern: '\\/item\\/(CV-\\d+)',
            },
        ];
        const result = parseVendorUrl('https://customvendor.com/item/CV-12345', vendors);
        expect(result.vendor?.id).toBe(1);
        expect(result.productNumber).toBe('CV-12345');
    });

    it('returns null when vendor has no custom pattern', () => {
        const vendors = [
            {
                id: 1,
                name: 'REV Robotics',
                website: 'https://www.revrobotics.com',
                url_product_pattern: null,
            },
        ];
        const result = parseVendorUrl(
            'https://www.revrobotics.com/rev-21-2520/',
            vendors,
        );
        expect(result.vendor?.id).toBe(1);
        expect(result.productNumber).toBeNull();
    });

    it('returns null when vendor has empty string pattern', () => {
        const vendors = [
            {
                id: 1,
                name: 'REV Robotics',
                website: 'https://www.revrobotics.com',
                url_product_pattern: '',
            },
        ];
        const result = parseVendorUrl(
            'https://www.revrobotics.com/rev-21-2520/',
            vendors,
        );
        expect(result.vendor?.id).toBe(1);
        expect(result.productNumber).toBeNull();
    });
});

describe('isPatternSafe', () => {
    describe('accepts safe patterns', () => {
        it('accepts simple patterns', () => {
            expect(isPatternSafe('\\/products\\/(\\d+)')).toBe(true);
        });

        it('accepts patterns with basic quantifiers', () => {
            expect(isPatternSafe('\\/items\\/([a-z]+)')).toBe(true);
        });

        it('accepts patterns with character classes', () => {
            expect(isPatternSafe('\\/(SKU-[A-Z0-9]+)\\/?')).toBe(true);
        });

        it('accepts patterns with alternation', () => {
            expect(isPatternSafe('\\/(item|product)\\/(\\d+)')).toBe(true);
        });

        it('accepts patterns with non-capturing groups', () => {
            expect(isPatternSafe('\\/([a-z]+-\\d+-\\d+)\\/?(?:\\?|$)')).toBe(true);
        });

        it('accepts patterns with small repetition bounds', () => {
            expect(isPatternSafe('\\/([A-Z]{2,10})')).toBe(true);
        });
    });

    describe('rejects dangerous patterns (ReDoS prevention)', () => {
        it('rejects patterns exceeding max length', () => {
            const longPattern = 'a'.repeat(201);
            expect(isPatternSafe(longPattern)).toBe(false);
        });

        it('rejects lookahead patterns', () => {
            expect(isPatternSafe('(?=.*foo)')).toBe(false);
        });

        it('rejects lookbehind patterns', () => {
            expect(isPatternSafe('(?<=foo)bar')).toBe(false);
        });

        it('rejects negative lookahead patterns', () => {
            expect(isPatternSafe('(?!foo)bar')).toBe(false);
        });

        it('rejects nested quantifiers (++)', () => {
            expect(isPatternSafe('a++')).toBe(false);
        });

        it('rejects nested quantifiers (*+)', () => {
            expect(isPatternSafe('a*+')).toBe(false);
        });

        it('rejects nested quantifiers (+*)', () => {
            expect(isPatternSafe('a+*')).toBe(false);
        });

        it('rejects nested quantifiers (**)', () => {
            expect(isPatternSafe('a**')).toBe(false);
        });

        it('rejects (.*)+', () => {
            expect(isPatternSafe('(.*)+x')).toBe(false);
        });

        it('rejects (.+)+', () => {
            expect(isPatternSafe('(.+)+x')).toBe(false);
        });

        it('rejects (.*)*', () => {
            expect(isPatternSafe('(.*)*x')).toBe(false);
        });

        it('rejects (.+)*', () => {
            expect(isPatternSafe('(.+)*x')).toBe(false);
        });

        it('rejects unbounded repetition {5,}', () => {
            expect(isPatternSafe('a{5,}')).toBe(false);
        });

        it('rejects large repetition bounds', () => {
            expect(isPatternSafe('a{1,200}')).toBe(false);
        });

        it('rejects wide repetition ranges', () => {
            expect(isPatternSafe('a{10,100}')).toBe(false);
        });
    });

    describe('edge cases', () => {
        it('accepts pattern at exact max length', () => {
            const exactLengthPattern = 'a'.repeat(200);
            expect(isPatternSafe(exactLengthPattern)).toBe(true);
        });

        it('accepts small repetition ranges', () => {
            expect(isPatternSafe('a{1,10}')).toBe(true);
        });

        it('accepts empty pattern', () => {
            expect(isPatternSafe('')).toBe(true);
        });
    });
});

describe('extractProductNumberWithPattern ReDoS protection', () => {
    it('rejects unsafe patterns and returns null', () => {
        const url = 'https://example.com/products/12345';
        const unsafePattern = '(.*)+x';
        expect(extractProductNumberWithPattern(url, unsafePattern)).toBeNull();
    });

    it('rejects patterns over max length', () => {
        const url = 'https://example.com/products/12345';
        const longPattern = '\\/products\\/(' + 'a'.repeat(200) + ')';
        expect(extractProductNumberWithPattern(url, longPattern)).toBeNull();
    });

    it('processes safe patterns normally', () => {
        const url = 'https://example.com/products/12345';
        const safePattern = '\\/products\\/(\\d+)';
        expect(extractProductNumberWithPattern(url, safePattern)).toBe('12345');
    });
});

