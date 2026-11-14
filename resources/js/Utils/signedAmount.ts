export type AmountSign = '+' | '-';

/**
 * Reads what the user typed into an unsigned amount box that sits next to a +/− toggle.
 *
 * The box only holds digits (iOS numeric keypads have no minus key), but people on a
 * keyboard still type or paste "-5" or "+5". A leading sign switches the toggle rather
 * than being dropped, so "-5" never silently becomes +5.
 */
export function parseSignedInput(raw: string, currentSign: AmountSign): { sign: AmountSign; magnitude: string } {
    const trimmed = raw.trim();
    let sign = currentSign;
    if (/^[-−–]/.test(trimmed)) {
        sign = '-';
    } else if (trimmed.startsWith('+')) {
        sign = '+';
    }

    // Amounts are whole units: drop any fractional part rather than gluing its digits on.
    const wholePart = trimmed.split('.')[0];

    return { sign, magnitude: wholePart.replace(/\D/g, '') };
}

/** Combines the toggle and the digits into the signed integer string the server expects. */
export function toSignedAmount(sign: AmountSign, magnitude: string): string {
    const value = parseInt(magnitude, 10) || 0;
    return String(sign === '-' ? -value : value);
}
