<?php

namespace App\Support;

/**
 * Per-unit prices and costs are stored to 4 decimals, because single units of cheap hardware
 * have fractions of a cent in their price ($5.50 per 100 is $0.055 each). Totals stay at 2.
 * Mirrors formatUnitPrice() in resources/js/Utils/currencyUtils.ts.
 */
class UnitPrice
{
    public const DECIMALS = 4;

    /** At least 2 decimals, more only when needed: "12.50", "0.055". */
    public static function format(float|int|string $amount, string $thousandsSeparator = ''): string
    {
        $formatted = number_format((float) $amount, self::DECIMALS, '.', $thousandsSeparator);

        return preg_replace('/0{1,2}$/', '', $formatted);
    }
}
