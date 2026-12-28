/**
 * Shared currency formatting utilities.
 * Use these instead of duplicating Intl.NumberFormat or toFixed(2) across components.
 */

/** Round a total to the cent, halves away from zero, like Transfer::roundTotal() in PHP. */
export function roundToCents(amount: number): number {
    // Quantity × unit price has at most 4 decimals; toFixed clears float noise (1.005 * 100).
    const cents = Math.round(Number((Math.abs(amount) * 100).toFixed(2)));
    return cents === 0 ? 0 : (Math.sign(amount) * cents) / 100;
}

/**
 * Format a total as USD currency, to the cent. For per-unit amounts use formatUnitPrice.
 * @param amount - Number or null/undefined
 * @param fallback - String when amount is null/undefined (default 'N/A')
 */
export function formatCurrency(
    amount: number | null | undefined,
    fallback: string = 'N/A'
): string {
    if (amount === null || amount === undefined) return fallback;
    return new Intl.NumberFormat('en-US', {
        style: 'currency',
        currency: 'USD',
    }).format(roundToCents(Number(amount)));
}

/**
 * Format a per-unit price or cost, which can have fractions of a cent: at least 2 decimals, up
 * to the 4 that are stored ("$12.50", "$0.055"). Mirrors App\Support\UnitPrice.
 */
export function formatUnitPrice(
    amount: number | string | null | undefined,
    fallback: string = 'N/A'
): string {
    if (amount === null || amount === undefined || amount === '') return fallback;
    return new Intl.NumberFormat('en-US', {
        style: 'currency',
        currency: 'USD',
        minimumFractionDigits: 2,
        maximumFractionDigits: 4,
    }).format(Number(amount));
}

/** A stored unit price ("12.5000") as the starting value of a number input ("12.50"). */
export function unitPriceInput(amount: number | string | null | undefined): string {
    if (amount === null || amount === undefined || amount === '') return '';
    return Number(amount).toFixed(4).replace(/0{1,2}$/, '');
}
