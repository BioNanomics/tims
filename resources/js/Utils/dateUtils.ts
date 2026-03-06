/**
 * Shared date formatting utilities.
 * Use these instead of duplicating Intl.DateTimeFormat / toLocaleDateString across components.
 */

export type DateFormatStyle = 'short' | 'long' | 'withTime' | 'shortNoYear' | 'longWithTime';

const defaultFallback = '—';

/**
 * Format a date string or Date for display.
 * @param date - ISO date string, Date, or null/undefined
 * @param style - 'short' (e.g. Jan 15, 2025), 'long' (January 15, 2025), 'withTime' (short + time), 'shortNoYear' (Jan 15), 'longWithTime' (long + time)
 * @param fallback - String to return when date is null/undefined/invalid (default '—')
 */
export function formatDate(
    date: string | Date | null | undefined,
    style: DateFormatStyle = 'short',
    fallback: string = defaultFallback
): string {
    if (date === null || date === undefined) return fallback;
    const d = typeof date === 'string' ? new Date(date) : date;
    if (Number.isNaN(d.getTime())) return fallback;

    const opts: Intl.DateTimeFormatOptions =
        style === 'short'
            ? { year: 'numeric', month: 'short', day: 'numeric' }
            : style === 'long'
              ? { year: 'numeric', month: 'long', day: 'numeric' }
              : style === 'withTime'
                ? {
                      year: 'numeric',
                      month: 'short',
                      day: 'numeric',
                      hour: 'numeric',
                      minute: '2-digit',
                      hour12: true,
                  }
                : style === 'longWithTime'
                  ? {
                        year: 'numeric',
                        month: 'long',
                        day: 'numeric',
                        hour: 'numeric',
                        minute: '2-digit',
                        hour12: true,
                    }
                  : { month: 'short', day: 'numeric' };

    return new Intl.DateTimeFormat('en-US', opts).format(d);
}

/**
 * Format a date with time (short date + time).
 * Convenience for formatDate(date, 'withTime', fallback).
 */
export function formatDateTime(
    date: string | Date | null | undefined,
    fallback: string = defaultFallback
): string {
    return formatDate(date, 'withTime', fallback);
}
