<?php

namespace App\Services;

/**
 * Unicode normalization service for handling various Unicode edge cases in imports.
 * 
 * This service normalizes strings to handle common issues when importing data from
 * various sources (Excel, Word, CSV files with different encodings, etc.):
 * - Different quote characters (straight vs curly quotes)
 * - Different whitespace characters (regular space vs non-breaking space)
 * - Different dash/hyphen characters
 * - Zero-width characters
 * - Unicode normalization (composed vs decomposed characters)
 */
class UnicodeNormalizer
{
    /**
     * Normalize a string for comparison purposes.
     * This is used when comparing user input against predefined options.
     *
     * @param string $value The string to normalize
     * @return string The normalized string
     */
    public static function normalize(string $value): string
    {
        // Step 1: Trim leading/trailing whitespace
        $normalized = trim($value);

        // Step 2: Normalize Unicode to NFC (Canonical Composition)
        // This handles composed vs decomposed characters (e.g., é vs e + ́)
        if (class_exists('Normalizer')) {
            $normalized = \Normalizer::normalize($normalized, \Normalizer::FORM_C);
        }

        // Step 3: Replace various quote characters with straight quotes
        $normalized = self::normalizeQuotes($normalized);

        // Step 4: Replace various whitespace characters with regular spaces
        $normalized = self::normalizeWhitespace($normalized);

        // Step 5: Replace various dash/hyphen characters with regular hyphen
        $normalized = self::normalizeDashes($normalized);

        // Step 6: Remove zero-width characters
        $normalized = self::removeZeroWidthCharacters($normalized);

        // Step 7: Collapse multiple spaces into single space
        $normalized = preg_replace('/\s+/', ' ', $normalized);

        // Step 8: Final trim
        $normalized = trim($normalized);

        return $normalized;
    }

    /**
     * Normalize quote characters to straight quotes.
     *
     * @param string $value
     * @return string
     */
    protected static function normalizeQuotes(string $value): string
    {
        // Map of various quote characters to their normalized equivalents
        // Using hex notation to avoid PHP syntax issues with literal Unicode characters
        $quoteMap = [
            // Single quotes
            "\xE2\x80\x98" => "'",  // U+2018 LEFT SINGLE QUOTATION MARK
            "\xE2\x80\x99" => "'",  // U+2019 RIGHT SINGLE QUOTATION MARK
            "\xE2\x80\x9A" => "'",  // U+201A SINGLE LOW-9 QUOTATION MARK
            "\xE2\x80\x9B" => "'",  // U+201B SINGLE HIGH-REVERSED-9 QUOTATION MARK
            "`" => "'",             // U+0060 GRAVE ACCENT (sometimes used as quote)
            "\xC2\xB4" => "'",      // U+00B4 ACUTE ACCENT (sometimes used as quote)

            // Double quotes
            "\xE2\x80\x9C" => '"',  // U+201C LEFT DOUBLE QUOTATION MARK
            "\xE2\x80\x9D" => '"',  // U+201D RIGHT DOUBLE QUOTATION MARK
            "\xE2\x80\x9E" => '"',  // U+201E DOUBLE LOW-9 QUOTATION MARK
            "\xE2\x80\x9F" => '"',  // U+201F DOUBLE HIGH-REVERSED-9 QUOTATION MARK
            "\xC2\xAB" => '"',      // U+00AB LEFT-POINTING DOUBLE ANGLE QUOTATION MARK
            "\xC2\xBB" => '"',      // U+00BB RIGHT-POINTING DOUBLE ANGLE QUOTATION MARK
        ];

        return str_replace(array_keys($quoteMap), array_values($quoteMap), $value);
    }

    /**
     * Normalize whitespace characters to regular spaces.
     *
     * @param string $value
     * @return string
     */
    protected static function normalizeWhitespace(string $value): string
    {
        // Map of various whitespace characters to regular space
        $whitespaceMap = [
            "\xC2\xA0" => ' ',     // U+00A0 NO-BREAK SPACE
            "\xE2\x80\x80" => ' ', // U+2000 EN QUAD
            "\xE2\x80\x81" => ' ', // U+2001 EM QUAD
            "\xE2\x80\x82" => ' ', // U+2002 EN SPACE
            "\xE2\x80\x83" => ' ', // U+2003 EM SPACE
            "\xE2\x80\x84" => ' ', // U+2004 THREE-PER-EM SPACE
            "\xE2\x80\x85" => ' ', // U+2005 FOUR-PER-EM SPACE
            "\xE2\x80\x86" => ' ', // U+2006 SIX-PER-EM SPACE
            "\xE2\x80\x87" => ' ', // U+2007 FIGURE SPACE
            "\xE2\x80\x88" => ' ', // U+2008 PUNCTUATION SPACE
            "\xE2\x80\x89" => ' ', // U+2009 THIN SPACE
            "\xE2\x80\x8A" => ' ', // U+200A HAIR SPACE
            "\xE2\x80\xAF" => ' ', // U+202F NARROW NO-BREAK SPACE
            "\xE2\x81\x9F" => ' ', // U+205F MEDIUM MATHEMATICAL SPACE
            "\xE3\x80\x80" => ' ', // U+3000 IDEOGRAPHIC SPACE
        ];

        return str_replace(array_keys($whitespaceMap), array_values($whitespaceMap), $value);
    }

    /**
     * Normalize dash and hyphen characters to regular hyphen-minus.
     *
     * @param string $value
     * @return string
     */
    protected static function normalizeDashes(string $value): string
    {
        // Map of various dash/hyphen characters to regular hyphen-minus
        // Using hex notation to avoid PHP syntax issues
        $dashMap = [
            "\xE2\x80\x93" => '-',  // U+2013 EN DASH
            "\xE2\x80\x94" => '-',  // U+2014 EM DASH
            "\xE2\x88\x92" => '-',  // U+2212 MINUS SIGN
            "\xE2\x80\x90" => '-',  // U+2010 HYPHEN
            "\xE2\x80\x91" => '-',  // U+2011 NON-BREAKING HYPHEN
        ];

        return str_replace(array_keys($dashMap), array_values($dashMap), $value);
    }

    /**
     * Remove zero-width characters that are invisible but affect string comparison.
     *
     * @param string $value
     * @return string
     */
    protected static function removeZeroWidthCharacters(string $value): string
    {
        // Remove various zero-width characters
        $zeroWidthChars = [
            "\xE2\x80\x8B", // U+200B ZERO WIDTH SPACE
            "\xE2\x80\x8C", // U+200C ZERO WIDTH NON-JOINER
            "\xE2\x80\x8D", // U+200D ZERO WIDTH JOINER
            "\xEF\xBB\xBF", // U+FEFF ZERO WIDTH NO-BREAK SPACE (BOM)
            "\xE2\x80\x8E", // U+200E LEFT-TO-RIGHT MARK
            "\xE2\x80\x8F", // U+200F RIGHT-TO-LEFT MARK
        ];

        return str_replace($zeroWidthChars, '', $value);
    }
}

