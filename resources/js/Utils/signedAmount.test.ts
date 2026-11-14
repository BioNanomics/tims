import { describe, it, expect } from 'vitest';
import { effectiveSign, parseSignedAmount, stripTypedSign, typedSign } from './signedAmount';

describe('typedSign', () => {
    it('returns null when no sign is typed', () => {
        expect(typedSign('5')).toBeNull();
        expect(typedSign('')).toBeNull();
    });

    it('reads a leading minus or plus', () => {
        expect(typedSign('-5')).toBe('-');
        expect(typedSign(' +5')).toBe('+');
        expect(typedSign('-')).toBe('-');
    });

    it('treats unicode minus and en dash like a hyphen', () => {
        expect(typedSign('−5')).toBe('-');
        expect(typedSign('–5')).toBe('-');
    });

    it('ignores a sign that is not at the start', () => {
        expect(typedSign('5-')).toBeNull();
    });
});

describe('effectiveSign', () => {
    it('uses the toggle when no sign is typed', () => {
        expect(effectiveSign('5', '-')).toBe('-');
        expect(effectiveSign('', '+')).toBe('+');
    });

    it('lets a typed sign win over the toggle', () => {
        expect(effectiveSign('-5', '+')).toBe('-');
        expect(effectiveSign('+5', '-')).toBe('+');
    });

    it('goes back to the toggle once the typed sign is replaced', () => {
        // Typing "-5", then selecting the box and typing "5", submits +5 again.
        expect(effectiveSign('5', '+')).toBe('+');
    });
});

describe('stripTypedSign', () => {
    it('removes a leading sign', () => {
        expect(stripTypedSign('-5')).toBe('5');
        expect(stripTypedSign(' − 12')).toBe('12');
    });

    it('leaves unsigned text alone', () => {
        expect(stripTypedSign('5')).toBe('5');
    });
});

describe('parseSignedAmount', () => {
    it('applies the toggle to unsigned digits', () => {
        expect(parseSignedAmount('5', '+')).toBe(5);
        expect(parseSignedAmount('5', '-')).toBe(-5);
    });

    it('uses a typed sign over the toggle', () => {
        expect(parseSignedAmount('-5', '+')).toBe(-5);
        expect(parseSignedAmount('+5', '-')).toBe(5);
        expect(parseSignedAmount('−7', '+')).toBe(-7);
    });

    it('strips leading zeros and surrounding spaces', () => {
        expect(parseSignedAmount(' 007 ', '-')).toBe(-7);
    });

    it('returns null for an empty box', () => {
        expect(parseSignedAmount('', '+')).toBeNull();
        expect(parseSignedAmount('-', '+')).toBeNull();
    });

    it('rejects decimals and locale separators instead of rewriting them', () => {
        expect(parseSignedAmount('2.5', '+')).toBeNull();
        expect(parseSignedAmount('1,5', '+')).toBeNull();
        expect(parseSignedAmount('1.000', '+')).toBeNull();
        expect(parseSignedAmount('1 000', '+')).toBeNull();
    });

    it('rejects a sign anywhere but the start', () => {
        expect(parseSignedAmount('5-', '+')).toBeNull();
        expect(parseSignedAmount('5+', '-')).toBeNull();
    });

    it('accepts up to 9 digits and rejects longer numbers', () => {
        expect(parseSignedAmount('999999999', '-')).toBe(-999999999);
        expect(parseSignedAmount('1234567890', '+')).toBeNull();
        expect(parseSignedAmount('99999999999999999', '+')).toBeNull();
    });

    it('rejects stray characters', () => {
        expect(parseSignedAmount('1x5', '+')).toBeNull();
        expect(parseSignedAmount('--5', '+')).toBeNull();
    });
});
