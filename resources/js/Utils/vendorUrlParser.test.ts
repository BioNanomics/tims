import { describe, it, expect } from 'vitest';
import {
    extractDomain,
    matchVendorByWebsite,
    extractProductNumber,
    parseVendorUrl,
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
    describe('REV Robotics', () => {
        it('extracts product number from URL', () => {
            expect(extractProductNumber('https://www.revrobotics.com/rev-21-2520/')).toBe('REV-21-2520');
        });

        it('extracts product number without trailing slash', () => {
            expect(extractProductNumber('https://www.revrobotics.com/rev-21-2520')).toBe('REV-21-2520');
        });

        it('handles lowercase input and transforms to uppercase', () => {
            expect(extractProductNumber('https://www.revrobotics.com/REV-21-2520/')).toBe('REV-21-2520');
        });
    });

    describe('McMaster-Carr', () => {
        it('extracts product number from URL', () => {
            expect(extractProductNumber('https://www.mcmaster.com/91251A518/')).toBe('91251A518');
        });

        it('extracts from catalog URL pattern', () => {
            expect(extractProductNumber('https://www.mcmaster.com/catalog/123/456/91251A518')).toBe('91251A518');
        });
    });

    describe('AndyMark', () => {
        it('extracts am- pattern product number', () => {
            expect(extractProductNumber('https://www.andymark.com/products/am-3461')).toBe('am-3461');
        });
    });

    describe('VEX Robotics', () => {
        it('extracts VEX product number', () => {
            expect(extractProductNumber('https://www.vexrobotics.com/276-4847.html')).toBe('276-4847');
        });
    });

    describe('West Coast Products', () => {
        it('extracts WCP product number', () => {
            expect(extractProductNumber('https://www.wcproducts.com/products/wcp-0925')).toBe('WCP-0925');
        });
    });

    describe('ThriftyBot', () => {
        it('extracts product slug', () => {
            expect(extractProductNumber('https://www.thethriftybot.com/products/thrifty-swerve-module')).toBe('thrifty-swerve-module');
        });
    });

    describe('SparkFun', () => {
        it('extracts product ID', () => {
            expect(extractProductNumber('https://www.sparkfun.com/products/14574')).toBe('14574');
        });
    });

    describe('Adafruit', () => {
        it('extracts product ID', () => {
            expect(extractProductNumber('https://www.adafruit.com/product/4295')).toBe('4295');
        });
    });

    describe('unknown vendors', () => {
        it('returns null for unknown vendor URLs', () => {
            expect(extractProductNumber('https://unknown-vendor.com/product/123')).toBeNull();
        });

        it('returns null for invalid URLs', () => {
            expect(extractProductNumber('not-a-url')).toBeNull();
        });
    });
});

describe('parseVendorUrl', () => {
    const vendors = [
        { id: 1, name: 'REV Robotics', website: 'https://www.revrobotics.com' },
        { id: 2, name: 'McMaster-Carr', website: 'https://www.mcmaster.com' },
        { id: 3, name: 'AndyMark', website: 'https://www.andymark.com' },
    ];

    describe('full parsing', () => {
        it('parses REV Robotics URL with vendor and product number', () => {
            const result = parseVendorUrl('https://www.revrobotics.com/rev-21-2520/', vendors);
            expect(result.vendor?.id).toBe(1);
            expect(result.vendor?.name).toBe('REV Robotics');
            expect(result.productNumber).toBe('REV-21-2520');
            expect(result.domain).toBe('revrobotics.com');
        });

        it('parses McMaster-Carr URL with vendor and product number', () => {
            const result = parseVendorUrl('https://www.mcmaster.com/91251A518/', vendors);
            expect(result.vendor?.id).toBe(2);
            expect(result.productNumber).toBe('91251A518');
        });
    });

    describe('partial matches', () => {
        it('matches vendor but not product number for non-product pages', () => {
            const result = parseVendorUrl('https://www.revrobotics.com/about-us/', vendors);
            expect(result.vendor?.id).toBe(1);
            expect(result.productNumber).toBeNull();
        });

        it('extracts product number but no vendor match for unknown vendor', () => {
            // SparkFun is not in our vendor list but we can still extract product numbers
            const result = parseVendorUrl('https://www.sparkfun.com/products/14574', vendors);
            expect(result.vendor).toBeNull();
            expect(result.productNumber).toBe('14574');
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
            expect(result.productNumber).toBe('REV-21-2520');
        });

        it('handles URLs with hash fragments', () => {
            const result = parseVendorUrl('https://www.mcmaster.com/91251A518/#reviews', vendors);
            expect(result.productNumber).toBe('91251A518');
        });

        it('handles empty vendor list', () => {
            const result = parseVendorUrl('https://www.revrobotics.com/rev-21-2520/', []);
            expect(result.vendor).toBeNull();
            expect(result.productNumber).toBe('REV-21-2520');
        });
    });
});

