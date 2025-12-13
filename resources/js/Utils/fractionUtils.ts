/**
 * Utility functions for parsing and formatting fractional numbers
 * Supports: simple fractions (3/4), mixed numbers (1-1/4), and decimals (1.25)
 */

/**
 * Parse a fraction string to a decimal number
 * Supports formats: "3/4", "1-1/4", "2-1/2", "1 1/4", "1.25", "3"
 * @param input - The string to parse
 * @returns The decimal value, or null if invalid
 */
export function parseFraction(input: string | number | null | undefined): number | null {
    if (input === null || input === undefined) return null;
    
    // If already a number, return it
    if (typeof input === 'number') {
        return isNaN(input) ? null : input;
    }
    
    const str = String(input).trim();
    if (str === '') return null;
    
    // If it's a plain number (including decimals), parse it directly
    if (/^-?\d+(\.\d+)?$/.test(str)) {
        const num = parseFloat(str);
        return isNaN(num) ? null : num;
    }
    
    // Match mixed number: "1-1/4", "1 1/4", "2-3/8", "-1-1/4"
    // Handle negative sign separately to avoid ambiguity with the separator
    const isNegative = str.startsWith('-');
    const absStr = isNegative ? str.slice(1) : str;

    const mixedMatch = absStr.match(/^(\d+)[-\s](\d+)\/(\d+)$/);
    if (mixedMatch) {
        const whole = parseInt(mixedMatch[1], 10);
        const numerator = parseInt(mixedMatch[2], 10);
        const denominator = parseInt(mixedMatch[3], 10);
        if (denominator === 0) return null;
        const result = whole + (numerator / denominator);
        return isNegative ? -result : result;
    }
    
    // Match simple fraction: "3/4", "1/2"
    const fractionMatch = str.match(/^(-?\d+)\/(\d+)$/);
    if (fractionMatch) {
        const numerator = parseInt(fractionMatch[1], 10);
        const denominator = parseInt(fractionMatch[2], 10);
        if (denominator === 0) return null;
        return numerator / denominator;
    }
    
    return null;
}

/**
 * Find the greatest common divisor of two numbers
 */
function gcd(a: number, b: number): number {
    a = Math.abs(Math.round(a));
    b = Math.abs(Math.round(b));
    while (b) {
        const t = b;
        b = a % b;
        a = t;
    }
    return a;
}

/**
 * Convert a decimal to a fraction string
 * @param decimal - The decimal number to convert
 * @param maxDenominator - Maximum denominator to use (default: 64 for common fractions)
 * @returns Fraction string like "1-1/4" or "3/4", or the decimal if not a clean fraction
 */
export function decimalToFraction(decimal: number | null | undefined, maxDenominator: number = 64): string {
    if (decimal === null || decimal === undefined || isNaN(decimal)) return '';
    
    // Handle whole numbers
    if (Number.isInteger(decimal)) {
        return String(decimal);
    }
    
    const sign = decimal < 0 ? -1 : 1;
    decimal = Math.abs(decimal);
    const wholePart = Math.floor(decimal);
    const fractionalPart = decimal - wholePart;
    
    // Try to find a fraction with common denominators
    const commonDenominators = [2, 4, 8, 16, 32, 64, 3, 6, 12];
    
    for (const denom of commonDenominators) {
        if (denom > maxDenominator) continue;
        
        const numerator = Math.round(fractionalPart * denom);
        if (Math.abs(numerator / denom - fractionalPart) < 0.0001) {
            // Found a good fraction
            const g = gcd(numerator, denom);
            const simplifiedNum = numerator / g;
            const simplifiedDenom = denom / g;
            
            if (simplifiedNum === 0) {
                return String(wholePart * sign);
            }
            
            if (wholePart === 0) {
                return `${sign < 0 ? '-' : ''}${simplifiedNum}/${simplifiedDenom}`;
            }
            
            return `${(wholePart * sign)}-${simplifiedNum}/${simplifiedDenom}`;
        }
    }
    
    // No clean fraction found, return decimal (rounded to reasonable precision)
    return String(Math.round((wholePart + fractionalPart) * sign * 10000) / 10000);
}

/**
 * Format a number for display, preferring fraction notation when appropriate
 * @param value - The value to format (can be decimal or fraction string)
 * @returns Formatted string
 */
export function formatNumberDisplay(value: string | number | null | undefined): string {
    if (value === null || value === undefined || value === '') return '';
    
    // First try to parse it as a fraction/number
    const decimal = parseFraction(value);
    if (decimal === null) return String(value);
    
    // Convert to fraction notation
    return decimalToFraction(decimal);
}

/**
 * Check if a string is a valid fraction/number input
 * @param input - The string to validate
 * @returns true if valid, false otherwise
 */
export function isValidFractionInput(input: string): boolean {
    if (!input || input.trim() === '') return true; // Empty is valid (nullable)
    return parseFraction(input) !== null;
}

/**
 * Get both decimal and fraction representations of a value
 * Useful for displaying "1.25 (1-1/4)"
 */
export function getValueRepresentations(value: number): { decimal: string; fraction: string } {
    const fraction = decimalToFraction(value);
    const decimalStr = String(Math.round(value * 10000) / 10000);
    
    return {
        decimal: decimalStr,
        fraction: fraction !== decimalStr ? fraction : ''
    };
}

