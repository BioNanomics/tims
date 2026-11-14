import { describe, it, expect } from 'vitest';
import { parseSignedInput, toSignedAmount } from './signedAmount';

describe('parseSignedInput', () => {
    it('keeps the current sign for plain digits', () => {
        expect(parseSignedInput('5', '+')).toEqual({ sign: '+', magnitude: '5' });
        expect(parseSignedInput('12', '-')).toEqual({ sign: '-', magnitude: '12' });
    });

    it('switches to negative when a minus sign is typed', () => {
        expect(parseSignedInput('-5', '+')).toEqual({ sign: '-', magnitude: '5' });
        expect(parseSignedInput('-', '+')).toEqual({ sign: '-', magnitude: '' });
    });

    it('treats unicode minus and en dash like a hyphen', () => {
        expect(parseSignedInput('−5', '+').sign).toBe('-');
        expect(parseSignedInput('–5', '+').sign).toBe('-');
    });

    it('switches to positive when a plus sign is typed', () => {
        expect(parseSignedInput('+5', '-')).toEqual({ sign: '+', magnitude: '5' });
    });

    it('allows the box to be empty', () => {
        expect(parseSignedInput('', '-')).toEqual({ sign: '-', magnitude: '' });
    });

    it('drops anything that is not a digit', () => {
        expect(parseSignedInput(' 1,000 ', '+')).toEqual({ sign: '+', magnitude: '1000' });
    });

    it('drops a fractional part instead of joining its digits', () => {
        expect(parseSignedInput('3.5', '+').magnitude).toBe('3');
        expect(parseSignedInput('-2.75', '+')).toEqual({ sign: '-', magnitude: '2' });
    });
});

describe('toSignedAmount', () => {
    it('applies the sign to the magnitude', () => {
        expect(toSignedAmount('+', '5')).toBe('5');
        expect(toSignedAmount('-', '5')).toBe('-5');
    });

    it('returns 0 for an empty box', () => {
        expect(toSignedAmount('+', '')).toBe('0');
        expect(toSignedAmount('-', '')).toBe('0');
    });

    it('strips leading zeros', () => {
        expect(toSignedAmount('-', '007')).toBe('-7');
    });
});
