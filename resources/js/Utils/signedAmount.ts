export type AmountSign = '+' | '-';

// Hyphen, unicode minus and en dash all count as a minus sign (pasted text often has
// the latter two).
const LEADING_SIGN = /^\s*([+\-−–])/;
// Capped at 9 digits: longer pastes (a barcode in the wrong box) would lose precision in
// parseInt past 2^53 and still pass the server's integer rule as a different number.
const SIGNED_WHOLE_NUMBER = /^\s*([+\-−–]?)\s*(\d{1,9})\s*$/;

function normaliseSign(char: string): AmountSign {
    return char === '+' ? '+' : '-';
}

/**
 * The sign typed at the start of an amount box, if any.
 *
 * The box sits next to a +/− toggle because iOS numeric keypads have no minus key
 * (issue #176), but people on a keyboard still type "-5". A typed sign stays visible
 * in the box and wins over the toggle, so the toggle never disagrees with the text.
 */
export function typedSign(raw: string): AmountSign | null {
    const match = raw.match(LEADING_SIGN);
    return match ? normaliseSign(match[1]) : null;
}

/** The sign the amount will be submitted with: the typed sign if there is one, otherwise the toggle. */
export function effectiveSign(raw: string, toggleSign: AmountSign): AmountSign {
    return typedSign(raw) ?? toggleSign;
}

/** The box text with any leading sign removed, used when the toggle takes the sign over. */
export function stripTypedSign(raw: string): string {
    return raw.replace(/^\s*[+\-−–]\s*/, '');
}

/**
 * The signed whole number to submit, or null when the box is empty or holds anything
 * other than an optional leading sign and up to 9 digits ("2.5", "1,5", "5-"). Invalid input is
 * rejected rather than cleaned up, so it can never turn into a different number.
 */
export function parseSignedAmount(raw: string, toggleSign: AmountSign): number | null {
    const match = raw.match(SIGNED_WHOLE_NUMBER);
    if (!match) {
        return null;
    }

    const sign = match[1] ? normaliseSign(match[1]) : toggleSign;
    const value = parseInt(match[2], 10);

    return sign === '-' ? -value : value;
}
