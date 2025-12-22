import { describe, it, expect } from 'vitest';
import { formatPhoneForDisplay, formatPhoneForTel, isValidPhoneNumber } from './phoneUtils';

describe('phoneUtils', () => {
    describe('formatPhoneForTel', () => {
        it('should strip all non-digit characters except leading +', () => {
            expect(formatPhoneForTel('(555) 123-4567')).toBe('5551234567');
            expect(formatPhoneForTel('555-123-4567')).toBe('5551234567');
            expect(formatPhoneForTel('+1-555-123-4567')).toBe('+15551234567');
            expect(formatPhoneForTel('555.123.4567')).toBe('5551234567');
        });

        it('should handle null and empty strings', () => {
            expect(formatPhoneForTel(null)).toBe('');
            expect(formatPhoneForTel('')).toBe('');
        });
    });

    describe('formatPhoneForDisplay', () => {
        it('should format 10-digit US numbers as (xxx) xxx-xxxx', () => {
            expect(formatPhoneForDisplay('5551234567')).toBe('(555) 123-4567');
            expect(formatPhoneForDisplay('555-123-4567')).toBe('(555) 123-4567');
            expect(formatPhoneForDisplay('(555) 123-4567')).toBe('(555) 123-4567');
            expect(formatPhoneForDisplay('555.123.4567')).toBe('(555) 123-4567');
        });

        it('should format 11-digit numbers starting with 1 as (xxx) xxx-xxxx', () => {
            expect(formatPhoneForDisplay('15551234567')).toBe('(555) 123-4567');
            expect(formatPhoneForDisplay('1-555-123-4567')).toBe('(555) 123-4567');
            expect(formatPhoneForDisplay('+1-555-123-4567')).toBe('(555) 123-4567');
        });

        it('should preserve international numbers', () => {
            expect(formatPhoneForDisplay('+44 20 7123 4567')).toBe('+44 20 7123 4567');
            expect(formatPhoneForDisplay('+33 1 42 86 82 00')).toBe('+33 1 42 86 82 00');
        });

        it('should handle null and empty strings', () => {
            expect(formatPhoneForDisplay(null)).toBe('');
            expect(formatPhoneForDisplay('')).toBe('');
        });

        it('should return original value if it cannot be parsed', () => {
            expect(formatPhoneForDisplay('123')).toBe('123');
            expect(formatPhoneForDisplay('invalid')).toBe('invalid');
        });
    });

    describe('isValidPhoneNumber', () => {
        it('should return true for valid phone numbers', () => {
            expect(isValidPhoneNumber('5551234567')).toBe(true);
            expect(isValidPhoneNumber('(555) 123-4567')).toBe(true);
            expect(isValidPhoneNumber('+1-555-123-4567')).toBe(true);
        });

        it('should return false for invalid phone numbers', () => {
            expect(isValidPhoneNumber('123')).toBe(false);
            expect(isValidPhoneNumber('12345')).toBe(false);
            expect(isValidPhoneNumber(null)).toBe(false);
            expect(isValidPhoneNumber('')).toBe(false);
        });

        it('should return false for numbers with too many digits', () => {
            expect(isValidPhoneNumber('12345678901234567890')).toBe(false);
        });
    });
});

