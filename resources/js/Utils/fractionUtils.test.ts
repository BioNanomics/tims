import { describe, it, expect } from 'vitest';
import {
    parseFraction,
    decimalToFraction,
    formatNumberDisplay,
    isValidFractionInput,
    getValueRepresentations,
} from './fractionUtils';

describe('parseFraction', () => {
    describe('simple fractions', () => {
        it('parses 1/2 correctly', () => {
            expect(parseFraction('1/2')).toBe(0.5);
        });

        it('parses 3/4 correctly', () => {
            expect(parseFraction('3/4')).toBe(0.75);
        });

        it('parses 1/4 correctly', () => {
            expect(parseFraction('1/4')).toBe(0.25);
        });

        it('parses 5/8 correctly', () => {
            expect(parseFraction('5/8')).toBe(0.625);
        });

        it('parses 3/8 correctly', () => {
            expect(parseFraction('3/8')).toBe(0.375);
        });

        it('parses 7/16 correctly', () => {
            expect(parseFraction('7/16')).toBe(0.4375);
        });
    });

    describe('mixed numbers', () => {
        it('parses 1-1/4 correctly', () => {
            expect(parseFraction('1-1/4')).toBe(1.25);
        });

        it('parses 2-1/2 correctly', () => {
            expect(parseFraction('2-1/2')).toBe(2.5);
        });

        it('parses 3-3/8 correctly', () => {
            expect(parseFraction('3-3/8')).toBe(3.375);
        });

        it('parses 1 1/4 with space correctly', () => {
            expect(parseFraction('1 1/4')).toBe(1.25);
        });

        it('parses 10-3/4 correctly', () => {
            expect(parseFraction('10-3/4')).toBe(10.75);
        });
    });

    describe('decimal values', () => {
        it('parses 1.25 correctly', () => {
            expect(parseFraction('1.25')).toBe(1.25);
        });

        it('parses 0.5 correctly', () => {
            expect(parseFraction('0.5')).toBe(0.5);
        });

        it('parses whole numbers correctly', () => {
            expect(parseFraction('5')).toBe(5);
        });

        it('handles number input directly', () => {
            expect(parseFraction(3.5)).toBe(3.5);
        });
    });

    describe('negative numbers', () => {
        it('parses negative decimals', () => {
            expect(parseFraction('-1.5')).toBe(-1.5);
        });

        it('parses negative fractions', () => {
            expect(parseFraction('-3/4')).toBe(-0.75);
        });

        it('parses negative mixed numbers', () => {
            expect(parseFraction('-2-1/4')).toBe(-2.25);
        });
    });

    describe('edge cases', () => {
        it('returns null for empty string', () => {
            expect(parseFraction('')).toBeNull();
        });

        it('returns null for null input', () => {
            expect(parseFraction(null)).toBeNull();
        });

        it('returns null for undefined input', () => {
            expect(parseFraction(undefined)).toBeNull();
        });

        it('returns null for invalid input', () => {
            expect(parseFraction('abc')).toBeNull();
        });

        it('returns null for division by zero', () => {
            expect(parseFraction('1/0')).toBeNull();
        });

        it('handles whitespace', () => {
            expect(parseFraction('  1/2  ')).toBe(0.5);
        });
    });
});

describe('decimalToFraction', () => {
    it('converts 0.5 to 1/2', () => {
        expect(decimalToFraction(0.5)).toBe('1/2');
    });

    it('converts 0.25 to 1/4', () => {
        expect(decimalToFraction(0.25)).toBe('1/4');
    });

    it('converts 0.75 to 3/4', () => {
        expect(decimalToFraction(0.75)).toBe('3/4');
    });

    it('converts 1.25 to 1-1/4', () => {
        expect(decimalToFraction(1.25)).toBe('1-1/4');
    });

    it('converts 2.5 to 2-1/2', () => {
        expect(decimalToFraction(2.5)).toBe('2-1/2');
    });

    it('converts 3.375 to 3-3/8', () => {
        expect(decimalToFraction(3.375)).toBe('3-3/8');
    });

    it('keeps whole numbers as-is', () => {
        expect(decimalToFraction(5)).toBe('5');
    });

    it('returns decimal for non-clean fractions', () => {
        expect(decimalToFraction(0.333)).toBe('0.333');
    });

    it('handles null input', () => {
        expect(decimalToFraction(null)).toBe('');
    });

    it('handles negative fractions', () => {
        expect(decimalToFraction(-0.5)).toBe('-1/2');
    });

    it('handles negative mixed numbers', () => {
        expect(decimalToFraction(-1.25)).toBe('-1-1/4');
    });
});

describe('formatNumberDisplay', () => {
    it('formats decimal to fraction', () => {
        expect(formatNumberDisplay(1.25)).toBe('1-1/4');
    });

    it('formats fraction string input', () => {
        expect(formatNumberDisplay('3/4')).toBe('3/4');
    });

    it('handles empty string', () => {
        expect(formatNumberDisplay('')).toBe('');
    });

    it('handles null', () => {
        expect(formatNumberDisplay(null)).toBe('');
    });

    it('handles whole numbers', () => {
        expect(formatNumberDisplay(5)).toBe('5');
    });
});

describe('isValidFractionInput', () => {
    it('returns true for valid fractions', () => {
        expect(isValidFractionInput('3/4')).toBe(true);
        expect(isValidFractionInput('1-1/4')).toBe(true);
        expect(isValidFractionInput('1.25')).toBe(true);
        expect(isValidFractionInput('5')).toBe(true);
    });

    it('returns true for empty string (nullable)', () => {
        expect(isValidFractionInput('')).toBe(true);
    });

    it('returns false for invalid input', () => {
        expect(isValidFractionInput('abc')).toBe(false);
        expect(isValidFractionInput('1/0')).toBe(false);
        expect(isValidFractionInput('1//2')).toBe(false);
    });
});

describe('getValueRepresentations', () => {
    it('returns both decimal and fraction for 1.25', () => {
        const result = getValueRepresentations(1.25);
        expect(result.decimal).toBe('1.25');
        expect(result.fraction).toBe('1-1/4');
    });

    it('returns empty fraction for non-clean decimals', () => {
        const result = getValueRepresentations(0.333);
        expect(result.decimal).toBe('0.333');
        expect(result.fraction).toBe('');
    });

    it('returns empty fraction for whole numbers', () => {
        const result = getValueRepresentations(5);
        expect(result.decimal).toBe('5');
        expect(result.fraction).toBe('');
    });
});

