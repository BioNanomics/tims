/**
 * Shared currency formatting utilities.
 * Use these instead of duplicating Intl.NumberFormat or toFixed(2) across components.
 */

/**
 * Format a number as USD currency.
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
    }).format(amount);
}
