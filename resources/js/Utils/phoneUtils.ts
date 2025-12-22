/**
 * Utility functions for formatting and handling phone numbers
 */

/**
 * Strip all non-digit characters from a phone number except leading +
 * Used for tel: links to ensure proper click-to-call functionality
 * 
 * @param phone - The phone number to format
 * @returns Phone number with only digits and optional leading +
 * 
 * @example
 * formatPhoneForTel('(555) 123-4567') // returns '5551234567'
 * formatPhoneForTel('+1-555-123-4567') // returns '+15551234567'
 */
export function formatPhoneForTel(phone: string | null): string {
    if (!phone) return '';
    // Remove all non-digit characters except leading +
    return phone.replace(/[^0-9+]/g, '');
}

/**
 * Format a phone number for display as (xxx) xxx-xxxx
 * Handles US phone numbers (10 or 11 digits) and international numbers
 * 
 * @param phone - The phone number to format
 * @returns Formatted phone number for display
 * 
 * @example
 * formatPhoneForDisplay('5551234567') // returns '(555) 123-4567'
 * formatPhoneForDisplay('15551234567') // returns '(555) 123-4567'
 * formatPhoneForDisplay('+1-555-123-4567') // returns '(555) 123-4567'
 * formatPhoneForDisplay('(555) 123-4567') // returns '(555) 123-4567'
 * formatPhoneForDisplay('+44 20 7123 4567') // returns '+44 20 7123 4567' (unchanged)
 */
export function formatPhoneForDisplay(phone: string | null): string {
    if (!phone) return '';

    // Strip all non-digit characters except leading +
    const digitsOnly = phone.replace(/[^0-9+]/g, '');

    // Extract just the digits (no +)
    const digits = digitsOnly.replace(/^\+/, '');

    // Handle 11-digit numbers starting with 1 (US country code)
    if (digits.length === 11 && digits.startsWith('1')) {
        const areaCode = digits.substring(1, 4);
        const exchange = digits.substring(4, 7);
        const subscriber = digits.substring(7, 11);
        return `(${areaCode}) ${exchange}-${subscriber}`;
    }

    // Handle 10-digit US numbers
    if (digits.length === 10) {
        const areaCode = digits.substring(0, 3);
        const exchange = digits.substring(3, 6);
        const subscriber = digits.substring(6, 10);
        return `(${areaCode}) ${exchange}-${subscriber}`;
    }

    // For international numbers or numbers we can't parse, return the original value
    // If it already has formatting, keep it
    if (phone.includes(' ') || phone.includes('-') || phone.includes('(')) {
        return phone;
    }

    // If we have digits, return them (with + if present)
    // Otherwise return the original value (e.g., "invalid" text)
    return digitsOnly || phone;
}

/**
 * Check if a phone number appears to be valid
 * This is a basic check for display purposes, not for validation
 * 
 * @param phone - The phone number to check
 * @returns true if the phone number has at least 10 digits
 */
export function isValidPhoneNumber(phone: string | null): boolean {
    if (!phone) return false;
    const digitsOnly = phone.replace(/[^0-9]/g, '');
    return digitsOnly.length >= 10 && digitsOnly.length <= 15;
}

