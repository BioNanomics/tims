import { describe, expect, it } from 'vitest';
import { formatCurrency, formatUnitPrice, roundToCents, unitPriceInput } from './currencyUtils';

describe('formatUnitPrice', () => {
    it('shows fractions of a cent and trims other trailing zeros', () => {
        expect(formatUnitPrice('0.0550')).toBe('$0.055');
        expect(formatUnitPrice('0.0833')).toBe('$0.0833');
        expect(formatUnitPrice('12.5000')).toBe('$12.50');
        expect(formatUnitPrice(1234)).toBe('$1,234.00');
        expect(formatUnitPrice(0)).toBe('$0.00');
    });

    it('uses the fallback when there is no price', () => {
        expect(formatUnitPrice(null)).toBe('N/A');
        expect(formatUnitPrice(undefined, '—')).toBe('—');
    });
});

describe('totals', () => {
    it('round to the cent, halves away from zero, despite float noise', () => {
        expect(roundToCents(0.055 + 0.055 + 0.055)).toBe(0.17);
        expect(roundToCents(15 * 0.067)).toBe(1.01);
        expect(roundToCents(-0.165)).toBe(-0.17);
        expect(roundToCents(0.055 * 100)).toBe(5.5);
        expect(formatCurrency(15 * 0.067)).toBe('$1.01');
        expect(formatCurrency(12.5)).toBe('$12.50');
        expect(formatCurrency(null)).toBe('N/A');
    });
});

describe('unitPriceInput', () => {
    it('gives number inputs at least 2 decimals', () => {
        expect(unitPriceInput('60.0000')).toBe('60.00');
        expect(unitPriceInput('0.0550')).toBe('0.055');
        expect(unitPriceInput(0)).toBe('0.00');
        expect(unitPriceInput(null)).toBe('');
        expect(unitPriceInput('')).toBe('');
    });
});
