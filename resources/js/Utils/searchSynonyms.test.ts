import { describe, it, expect } from 'vitest';
import {
    expandSynonyms,
    normalizeAndExpandQuery,
    getSynonymGroups,
    getSpaceRemovedQuery,
} from './searchSynonyms';

describe('searchSynonyms', () => {
    describe('getSynonymGroups', () => {
        it('should return array of synonym groups', () => {
            const groups = getSynonymGroups();
            expect(Array.isArray(groups)).toBe(true);
            expect(groups.length).toBeGreaterThan(0);
        });

        it('should include inch synonyms', () => {
            const groups = getSynonymGroups();
            const inchGroup = groups.find(group => group.includes('inch'));
            expect(inchGroup).toBeDefined();
            expect(inchGroup).toContain('in');
            expect(inchGroup).toContain('inches');
        });

        it('should include foot synonyms', () => {
            const groups = getSynonymGroups();
            const footGroup = groups.find(group => group.includes('foot'));
            expect(footGroup).toBeDefined();
            expect(footGroup).toContain('ft');
            expect(footGroup).toContain('feet');
        });

        it('should include pound synonyms', () => {
            const groups = getSynonymGroups();
            const poundGroup = groups.find(group => group.includes('pound'));
            expect(poundGroup).toBeDefined();
            expect(poundGroup).toContain('lb');
            expect(poundGroup).toContain('lbs');
            expect(poundGroup).toContain('pounds');
        });
    });

    describe('expandSynonyms', () => {
        it('should expand inch to synonym array', () => {
            const result = expandSynonyms(['inch']);
            expect(result).toHaveLength(1);
            expect(Array.isArray(result[0])).toBe(true);
            expect(result[0]).toContain('inch');
            expect(result[0]).toContain('in');
            expect(result[0]).toContain('inches');
        });

        it('should expand in to synonym array', () => {
            const result = expandSynonyms(['in']);
            expect(result).toHaveLength(1);
            expect(Array.isArray(result[0])).toBe(true);
            expect(result[0]).toContain('inch');
            expect(result[0]).toContain('in');
            expect(result[0]).toContain('inches');
        });

        it('should expand foot to synonym array', () => {
            const result = expandSynonyms(['foot']);
            expect(result).toHaveLength(1);
            expect(Array.isArray(result[0])).toBe(true);
            expect(result[0]).toContain('foot');
            expect(result[0]).toContain('ft');
            expect(result[0]).toContain('feet');
        });

        it('should expand ft to synonym array', () => {
            const result = expandSynonyms(['ft']);
            expect(result).toHaveLength(1);
            expect(Array.isArray(result[0])).toBe(true);
            expect(result[0]).toContain('foot');
            expect(result[0]).toContain('ft');
            expect(result[0]).toContain('feet');
        });

        it('should expand pound to synonym array', () => {
            const result = expandSynonyms(['pound']);
            expect(result).toHaveLength(1);
            expect(Array.isArray(result[0])).toBe(true);
            expect(result[0]).toContain('pound');
            expect(result[0]).toContain('lb');
            expect(result[0]).toContain('lbs');
            expect(result[0]).toContain('pounds');
        });

        it('should expand lb to synonym array', () => {
            const result = expandSynonyms(['lb']);
            expect(result).toHaveLength(1);
            expect(Array.isArray(result[0])).toBe(true);
            expect(result[0]).toContain('pound');
            expect(result[0]).toContain('lb');
            expect(result[0]).toContain('lbs');
            expect(result[0]).toContain('pounds');
        });

        it('should not expand non-synonym words', () => {
            const result = expandSynonyms(['pipe']);
            expect(result).toHaveLength(1);
            expect(result[0]).toBe('pipe');
        });

        it('should handle mixed synonym and non-synonym words', () => {
            const result = expandSynonyms(['1', 'inch', 'pipe']);
            expect(result).toHaveLength(3);
            expect(result[0]).toBe('1');
            expect(Array.isArray(result[1])).toBe(true);
            expect(result[1]).toContain('inch');
            expect(result[1]).toContain('in');
            expect(result[2]).toBe('pipe');
        });

        it('should handle multiple synonyms in one query', () => {
            const result = expandSynonyms(['6', 'foot', '2', 'inch', 'board']);
            expect(result).toHaveLength(5);
            expect(result[0]).toBe('6');
            expect(Array.isArray(result[1])).toBe(true);
            expect(result[1]).toContain('foot');
            expect(result[2]).toBe('2');
            expect(Array.isArray(result[3])).toBe(true);
            expect(result[3]).toContain('inch');
            expect(result[4]).toBe('board');
        });

        it('should handle empty array', () => {
            const result = expandSynonyms([]);
            expect(result).toEqual([]);
        });

        it('should expand gallon to synonym array', () => {
            const result = expandSynonyms(['gallon']);
            expect(result).toHaveLength(1);
            expect(Array.isArray(result[0])).toBe(true);
            expect(result[0]).toContain('gallon');
            expect(result[0]).toContain('gal');
            expect(result[0]).toContain('gallons');
        });

        it('should expand meter to synonym array', () => {
            const result = expandSynonyms(['meter']);
            expect(result).toHaveLength(1);
            expect(Array.isArray(result[0])).toBe(true);
            expect(result[0]).toContain('meter');
            expect(result[0]).toContain('m');
            expect(result[0]).toContain('meters');
        });
    });

    describe('normalizeAndExpandQuery', () => {
        it('should normalize and expand "1 inch pipe"', () => {
            const result = normalizeAndExpandQuery('1 inch pipe');
            expect(result).toHaveLength(3);
            expect(result[0]).toBe('1');
            expect(Array.isArray(result[1])).toBe(true);
            expect(result[1]).toContain('inch');
            expect(result[1]).toContain('in');
            expect(result[2]).toBe('pipe');
        });

        it('should normalize and expand "5 ft cable"', () => {
            const result = normalizeAndExpandQuery('5 ft cable');
            expect(result).toHaveLength(3);
            expect(result[0]).toBe('5');
            expect(Array.isArray(result[1])).toBe(true);
            expect(result[1]).toContain('foot');
            expect(result[1]).toContain('ft');
            expect(result[2]).toBe('cable');
        });

        it('should normalize and expand "10 lb weight"', () => {
            const result = normalizeAndExpandQuery('10 lb weight');
            expect(result).toHaveLength(3);
            expect(result[0]).toBe('10');
            expect(Array.isArray(result[1])).toBe(true);
            expect(result[1]).toContain('pound');
            expect(result[1]).toContain('lb');
            expect(result[2]).toBe('weight');
        });

        it('should handle uppercase input', () => {
            const result = normalizeAndExpandQuery('1 INCH PIPE');
            expect(result).toHaveLength(3);
            expect(result[0]).toBe('1');
            expect(Array.isArray(result[1])).toBe(true);
            expect(result[1]).toContain('inch');
            expect(result[2]).toBe('pipe');
        });

        it('should handle mixed case input', () => {
            const result = normalizeAndExpandQuery('5 Ft Cable');
            expect(result).toHaveLength(3);
            expect(result[0]).toBe('5');
            expect(Array.isArray(result[1])).toBe(true);
            expect(result[1]).toContain('ft');
            expect(result[2]).toBe('cable');
        });

        it('should remove special characters', () => {
            const result = normalizeAndExpandQuery('1" pipe');
            expect(result).toHaveLength(2);
            expect(result[0]).toBe('1');
            expect(result[1]).toBe('pipe');
        });

        it('should handle smart quotes', () => {
            const result = normalizeAndExpandQuery('1" pipe');
            expect(result).toHaveLength(2);
            expect(result[0]).toBe('1');
            expect(result[1]).toBe('pipe');
        });

        it('should handle degree symbols', () => {
            const result = normalizeAndExpandQuery('90° angle');
            expect(result).toHaveLength(2);
            expect(result[0]).toBe('90');
            expect(result[1]).toBe('angle');
        });

        it('should filter out single-character non-numeric words', () => {
            const result = normalizeAndExpandQuery('a 1 inch b pipe c');
            expect(result).toHaveLength(3);
            expect(result[0]).toBe('1');
            expect(Array.isArray(result[1])).toBe(true);
            expect(result[2]).toBe('pipe');
        });

        it('should keep single-digit numbers', () => {
            const result = normalizeAndExpandQuery('1 2 3');
            expect(result).toHaveLength(3);
            expect(result[0]).toBe('1');
            expect(result[1]).toBe('2');
            expect(result[2]).toBe('3');
        });

        it('should handle empty string', () => {
            const result = normalizeAndExpandQuery('');
            expect(result).toEqual([]);
        });

        it('should handle whitespace-only string', () => {
            const result = normalizeAndExpandQuery('   ');
            expect(result).toEqual([]);
        });

        it('should handle multiple spaces between words', () => {
            const result = normalizeAndExpandQuery('1    inch    pipe');
            expect(result).toHaveLength(3);
            expect(result[0]).toBe('1');
            expect(Array.isArray(result[1])).toBe(true);
            expect(result[2]).toBe('pipe');
        });

        it('should handle hyphens in words', () => {
            const result = normalizeAndExpandQuery('multi-purpose tool');
            expect(result).toHaveLength(2);
            expect(result[0]).toBe('multi-purpose');
            expect(result[1]).toBe('tool');
        });

        it('should expand multiple synonyms in one query', () => {
            const result = normalizeAndExpandQuery('6 foot 2 inch board');
            expect(result).toHaveLength(5);
            expect(result[0]).toBe('6');
            expect(Array.isArray(result[1])).toBe(true);
            expect(result[1]).toContain('foot');
            expect(result[2]).toBe('2');
            expect(Array.isArray(result[3])).toBe(true);
            expect(result[3]).toContain('inch');
            expect(result[4]).toBe('board');
        });

        it('should handle non-synonym words', () => {
            const result = normalizeAndExpandQuery('blue widget');
            expect(result).toHaveLength(2);
            expect(result[0]).toBe('blue');
            expect(result[1]).toBe('widget');
        });
    });

    describe('getSpaceRemovedQuery', () => {
        it('should remove spaces from query', () => {
            const result = getSpaceRemovedQuery('48 in');
            expect(result).toBe('48in');
        });

        it('should remove hyphens from query', () => {
            const result = getSpaceRemovedQuery('48-in');
            expect(result).toBe('48in');
        });

        it('should remove underscores from query', () => {
            const result = getSpaceRemovedQuery('48_in');
            expect(result).toBe('48in');
        });

        it('should handle multi-word queries', () => {
            const result = getSpaceRemovedQuery('can coder');
            expect(result).toBe('cancoder');
        });

        it('should handle hyphenated queries', () => {
            const result = getSpaceRemovedQuery('can-coder');
            expect(result).toBe('cancoder');
        });

        it('should convert to lowercase', () => {
            const result = getSpaceRemovedQuery('CANCoder');
            expect(result).toBe('cancoder');
        });

        it('should replace inch symbol with "in"', () => {
            const result = getSpaceRemovedQuery('48"');
            expect(result).toBe('48in');
        });

        it('should replace inch symbol in multi-word query', () => {
            const result = getSpaceRemovedQuery('48" pipe');
            expect(result).toBe('48inpipe');
        });

        it('should replace degree symbol with "deg"', () => {
            const result = getSpaceRemovedQuery('90°');
            expect(result).toBe('90deg');
        });

        it('should handle queries that are already space-free', () => {
            const result = getSpaceRemovedQuery('cancoder');
            expect(result).toBe('cancoder');
        });
    });
});

