import { describe, it, expect } from 'vitest';
import {
    normalizeAndSplitSearchQuery,
    fuzzyMatch,
    fuzzyMatchAny,
} from './searchUtils';

describe('searchUtils', () => {
    describe('normalizeAndSplitSearchQuery', () => {
        it('should normalize and expand "1 inch pipe"', () => {
            const result = normalizeAndSplitSearchQuery('1 inch pipe');
            expect(result).toHaveLength(3);
            expect(result[0]).toBe('1');
            expect(Array.isArray(result[1])).toBe(true);
            expect(result[1]).toContain('inch');
            expect(result[1]).toContain('in');
            expect(result[2]).toBe('pipe');
        });

        it('should normalize and expand "5 ft cable"', () => {
            const result = normalizeAndSplitSearchQuery('5 ft cable');
            expect(result).toHaveLength(3);
            expect(result[0]).toBe('5');
            expect(Array.isArray(result[1])).toBe(true);
            expect(result[1]).toContain('foot');
            expect(result[1]).toContain('ft');
            expect(result[2]).toBe('cable');
        });

        it('should handle empty string', () => {
            const result = normalizeAndSplitSearchQuery('');
            expect(result).toEqual([]);
        });
    });

    describe('fuzzyMatch', () => {
        it('should match when all words are present', () => {
            const text = '1 inch PVC pipe';
            const searchWords = ['1', 'inch', 'pipe'];
            expect(fuzzyMatch(text, searchWords)).toBe(true);
        });

        it('should match with synonym array - inch matches in', () => {
            const text = '1 inch PVC pipe';
            const searchWords = ['1', ['inch', 'in', 'inches'], 'pipe'];
            expect(fuzzyMatch(text, searchWords)).toBe(true);
        });

        it('should match with synonym array - in matches inch', () => {
            const text = '1 in PVC pipe';
            const searchWords = ['1', ['inch', 'in', 'inches'], 'pipe'];
            expect(fuzzyMatch(text, searchWords)).toBe(true);
        });

        it('should match with synonym array - foot matches ft', () => {
            const text = '6 foot ladder';
            const searchWords = ['6', ['foot', 'ft', 'feet'], 'ladder'];
            expect(fuzzyMatch(text, searchWords)).toBe(true);
        });

        it('should match with synonym array - ft matches foot', () => {
            const text = '6 ft ladder';
            const searchWords = ['6', ['foot', 'ft', 'feet'], 'ladder'];
            expect(fuzzyMatch(text, searchWords)).toBe(true);
        });

        it('should match with synonym array - pound matches lb', () => {
            const text = '5 pound dumbbell';
            const searchWords = ['5', ['pound', 'lb', 'lbs', 'pounds'], 'dumbbell'];
            expect(fuzzyMatch(text, searchWords)).toBe(true);
        });

        it('should match with synonym array - lb matches pound', () => {
            const text = '5 lb dumbbell';
            const searchWords = ['5', ['pound', 'lb', 'lbs', 'pounds'], 'dumbbell'];
            expect(fuzzyMatch(text, searchWords)).toBe(true);
        });

        it('should not match when a word is missing', () => {
            const text = '1 inch pipe';
            const searchWords = ['1', 'inch', 'copper'];
            expect(fuzzyMatch(text, searchWords)).toBe(false);
        });

        it('should not match when synonym group has no matches', () => {
            const text = '1 meter pipe';
            const searchWords = ['1', ['inch', 'in', 'inches'], 'pipe'];
            expect(fuzzyMatch(text, searchWords)).toBe(false);
        });

        it('should be case-insensitive', () => {
            const text = '1 INCH PIPE';
            const searchWords = ['1', 'inch', 'pipe'];
            expect(fuzzyMatch(text, searchWords)).toBe(true);
        });

        it('should match partial words', () => {
            const text = 'painting supplies';
            const searchWords = ['paint'];
            expect(fuzzyMatch(text, searchWords)).toBe(true);
        });

        it('should handle multiple synonym arrays', () => {
            const text = '6 foot by 2 inch board';
            const searchWords = [
                '6',
                ['foot', 'ft', 'feet'],
                '2',
                ['inch', 'in', 'inches'],
                'board'
            ];
            expect(fuzzyMatch(text, searchWords)).toBe(true);
        });

        it('should handle empty search words', () => {
            const text = '1 inch pipe';
            const searchWords: (string | string[])[] = [];
            expect(fuzzyMatch(text, searchWords)).toBe(true);
        });

        it('should handle empty text', () => {
            const text = '';
            const searchWords = ['inch'];
            expect(fuzzyMatch(text, searchWords)).toBe(false);
        });
    });

    describe('fuzzyMatchAny', () => {
        it('should match when any field contains all search words', () => {
            const fields = ['1 inch pipe', 'copper tubing', 'PVC'];
            const searchWords = ['1', 'inch', 'pipe'];
            expect(fuzzyMatchAny(fields, searchWords)).toBe(true);
        });

        it('should match with synonym arrays', () => {
            const fields = ['1 inch pipe', 'copper tubing'];
            const searchWords = ['1', ['inch', 'in', 'inches'], 'pipe'];
            expect(fuzzyMatchAny(fields, searchWords)).toBe(true);
        });

        it('should match when synonym is in different field', () => {
            const fields = ['1 in pipe', 'copper tubing'];
            const searchWords = ['1', ['inch', 'in', 'inches'], 'pipe'];
            expect(fuzzyMatchAny(fields, searchWords)).toBe(true);
        });

        it('should not match when no field contains all words', () => {
            const fields = ['1 inch', 'copper pipe'];
            const searchWords = ['1', 'inch', 'pipe'];
            expect(fuzzyMatchAny(fields, searchWords)).toBe(false);
        });
    });

    describe('fuzzyMatch with space-insensitive matching', () => {
        it('should match "48in" with item named \'48"\' (inch symbol)', () => {
            const text = '48"';
            const searchWords = ['48in']; // Won't match word-by-word
            const originalQuery = '48in';
            expect(fuzzyMatch(text, searchWords, originalQuery)).toBe(true);
        });

        it('should match "48in" with "48 inch pipe" via space-insensitive matching', () => {
            const text = '48 inch pipe';
            const searchWords = ['48in']; // Won't match word-by-word
            const originalQuery = '48in';
            expect(fuzzyMatch(text, searchWords, originalQuery)).toBe(true);
        });

        it('should match "cancoder" with "CAN Coder Module" via space-insensitive matching', () => {
            const text = 'CAN Coder Module';
            const searchWords = ['cancoder']; // Won't match word-by-word
            const originalQuery = 'cancoder';
            expect(fuzzyMatch(text, searchWords, originalQuery)).toBe(true);
        });

        it('should match "can coder" with "CANCoder" via space-insensitive matching', () => {
            const text = 'CANCoder';
            const searchWords = ['can', 'coder']; // Won't match word-by-word
            const originalQuery = 'can coder';
            expect(fuzzyMatch(text, searchWords, originalQuery)).toBe(true);
        });

        it('should match "can-coder" with "CAN Coder" via space-insensitive matching', () => {
            const text = 'CAN Coder';
            const searchWords = ['can-coder']; // Won't match word-by-word
            const originalQuery = 'can-coder';
            expect(fuzzyMatch(text, searchWords, originalQuery)).toBe(true);
        });

        it('should still work with word-by-word matching when space-insensitive does not match', () => {
            const text = '48 inch pipe';
            const searchWords = ['48', 'inch'];
            const originalQuery = '48 inch';
            expect(fuzzyMatch(text, searchWords, originalQuery)).toBe(true);
        });

        it('should return false when neither word-by-word nor space-insensitive matches', () => {
            const text = '48 inch pipe';
            const searchWords = ['cancoder'];
            const originalQuery = 'cancoder';
            expect(fuzzyMatch(text, searchWords, originalQuery)).toBe(false);
        });
    });

    describe('fuzzyMatchAny with space-insensitive matching', () => {
        it('should match "48in" with any field containing "48 inch"', () => {
            const fields = ['48 inch pipe', 'copper tube'];
            const searchWords = ['48in'];
            const originalQuery = '48in';
            expect(fuzzyMatchAny(fields, searchWords, originalQuery)).toBe(true);
        });

        it('should match "cancoder" with any field containing "CAN Coder"', () => {
            const fields = ['Motor Controller', 'CAN Coder Module'];
            const searchWords = ['cancoder'];
            const originalQuery = 'cancoder';
            expect(fuzzyMatchAny(fields, searchWords, originalQuery)).toBe(true);
        });

        it('should return false when no field matches', () => {
            const fields = ['Motor Controller', 'Sensor Module'];
            const searchWords = ['cancoder'];
            const originalQuery = 'cancoder';
            expect(fuzzyMatchAny(fields, searchWords, originalQuery)).toBe(false);
        });
    });
});
