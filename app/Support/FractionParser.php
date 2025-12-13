<?php

namespace App\Support;

/**
 * Utility class for parsing fractional number notation.
 * 
 * Supports formats:
 * - Simple fractions: "3/4", "1/2", "5/8"
 * - Mixed numbers: "1-1/4", "2-1/2", "1 1/4"
 * - Decimals: "1.25", "0.75"
 * - Integers: "3", "42"
 * - Negative values: "-3/4", "-1-1/4", "-1.25"
 */
class FractionParser
{
    /**
     * Parse a fraction or decimal string to a float value.
     *
     * @param string|int|float|null $input
     * @return float|null Returns null for invalid input
     */
    public static function parse($input): ?float
    {
        if ($input === null || $input === '') {
            return null;
        }

        // If already a number, return it
        if (is_numeric($input)) {
            return (float) $input;
        }

        $str = trim((string) $input);
        if ($str === '') {
            return null;
        }

        // Plain number (including decimals)
        if (preg_match('/^-?\d+(\.\d+)?$/', $str)) {
            return (float) $str;
        }

        // Handle negative sign separately
        $isNegative = str_starts_with($str, '-');
        $absStr = $isNegative ? substr($str, 1) : $str;

        // Mixed number: "1-1/4", "1 1/4", "2-3/8"
        if (preg_match('/^(\d+)[-\s](\d+)\/(\d+)$/', $absStr, $matches)) {
            $whole = (int) $matches[1];
            $numerator = (int) $matches[2];
            $denominator = (int) $matches[3];
            if ($denominator === 0) {
                return null;
            }
            $result = $whole + ($numerator / $denominator);
            return $isNegative ? -$result : $result;
        }

        // Simple fraction: "3/4", "1/2"
        if (preg_match('/^(-?\d+)\/(\d+)$/', $str, $matches)) {
            $numerator = (int) $matches[1];
            $denominator = (int) $matches[2];
            if ($denominator === 0) {
                return null;
            }
            return $numerator / $denominator;
        }

        return null;
    }

    /**
     * Check if a string is a valid fractional input.
     *
     * @param string|null $input
     * @return bool
     */
    public static function isValid(?string $input): bool
    {
        if ($input === null || trim($input) === '') {
            return true; // Empty is valid (nullable)
        }

        return self::parse($input) !== null;
    }
}

