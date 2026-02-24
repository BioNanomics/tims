<?php

namespace Tests\Unit;

use App\Services\UnicodeNormalizer;
use PHPUnit\Framework\TestCase;

class UnicodeNormalizerTest extends TestCase
{
    /**
     * Test that all single quote variants are normalized to ASCII apostrophe.
     */
    public function test_normalizes_all_single_quote_variants_to_ascii(): void
    {
        // U+2018 LEFT SINGLE QUOTATION MARK
        $this->assertEquals("it's", UnicodeNormalizer::normalize("it\xE2\x80\x98s"));

        // U+2019 RIGHT SINGLE QUOTATION MARK
        $this->assertEquals("it's", UnicodeNormalizer::normalize("it\xE2\x80\x99s"));

        // U+201A SINGLE LOW-9 QUOTATION MARK
        $this->assertEquals("it's", UnicodeNormalizer::normalize("it\xE2\x80\x9As"));

        // U+201B SINGLE HIGH-REVERSED-9 QUOTATION MARK
        $this->assertEquals("it's", UnicodeNormalizer::normalize("it\xE2\x80\x9Bs"));

        // U+0060 GRAVE ACCENT
        $this->assertEquals("it's", UnicodeNormalizer::normalize("it`s"));

        // U+00B4 ACUTE ACCENT
        $this->assertEquals("it's", UnicodeNormalizer::normalize("it\xC2\xB4s"));
    }

    /**
     * Test that all double quote variants are normalized to ASCII straight double quote.
     */
    public function test_normalizes_all_double_quote_variants_to_ascii(): void
    {
        // U+201C LEFT DOUBLE QUOTATION MARK
        $this->assertEquals('said "hello"', UnicodeNormalizer::normalize("said \xE2\x80\x9Chello\xE2\x80\x9D"));

        // U+201D RIGHT DOUBLE QUOTATION MARK
        $this->assertEquals('"test"', UnicodeNormalizer::normalize("\xE2\x80\x9Dtest\xE2\x80\x9D"));

        // U+201E DOUBLE LOW-9 QUOTATION MARK
        $this->assertEquals('"test"', UnicodeNormalizer::normalize("\xE2\x80\x9Etest\xE2\x80\x9D"));

        // U+201F DOUBLE HIGH-REVERSED-9 QUOTATION MARK
        $this->assertEquals('"test"', UnicodeNormalizer::normalize("\xE2\x80\x9Ftest\xE2\x80\x9D"));

        // U+00AB LEFT-POINTING DOUBLE ANGLE QUOTATION MARK
        $this->assertEquals('"test"', UnicodeNormalizer::normalize("\xC2\xABtest\xC2\xBB"));

        // U+00BB RIGHT-POINTING DOUBLE ANGLE QUOTATION MARK
        $this->assertEquals('"end"', UnicodeNormalizer::normalize("\xC2\xBBend\xC2\xBB"));
    }

    /**
     * Test that all dash variants are normalized to ASCII hyphen-minus.
     */
    public function test_normalizes_all_dash_variants_to_hyphen(): void
    {
        // U+2013 EN DASH
        $this->assertEquals('a-b', UnicodeNormalizer::normalize("a\xE2\x80\x93b"));

        // U+2014 EM DASH
        $this->assertEquals('a-b', UnicodeNormalizer::normalize("a\xE2\x80\x94b"));

        // U+2212 MINUS SIGN
        $this->assertEquals('a-b', UnicodeNormalizer::normalize("a\xE2\x88\x92b"));

        // U+2010 HYPHEN
        $this->assertEquals('a-b', UnicodeNormalizer::normalize("a\xE2\x80\x90b"));

        // U+2011 NON-BREAKING HYPHEN
        $this->assertEquals('a-b', UnicodeNormalizer::normalize("a\xE2\x80\x91b"));

        // Regular hyphen-minus should remain unchanged
        $this->assertEquals('a-b', UnicodeNormalizer::normalize('a-b'));
    }

    /**
     * Test that zero-width characters are removed.
     */
    public function test_removes_zero_width_characters(): void
    {
        // U+200B ZERO WIDTH SPACE
        $this->assertEquals('hello', UnicodeNormalizer::normalize("hel\xE2\x80\x8Blo"));

        // U+200C ZERO WIDTH NON-JOINER
        $this->assertEquals('hello', UnicodeNormalizer::normalize("hel\xE2\x80\x8Clo"));

        // U+200D ZERO WIDTH JOINER
        $this->assertEquals('hello', UnicodeNormalizer::normalize("hel\xE2\x80\x8Dlo"));

        // U+FEFF BOM (ZERO WIDTH NO-BREAK SPACE)
        $this->assertEquals('hello', UnicodeNormalizer::normalize("\xEF\xBB\xBFhello"));

        // U+200E LEFT-TO-RIGHT MARK
        $this->assertEquals('hello', UnicodeNormalizer::normalize("hello\xE2\x80\x8E"));

        // U+200F RIGHT-TO-LEFT MARK
        $this->assertEquals('hello', UnicodeNormalizer::normalize("hello\xE2\x80\x8F"));

        // Multiple zero-width characters combined
        $this->assertEquals('test', UnicodeNormalizer::normalize("\xEF\xBB\xBF\xE2\x80\x8Btest\xE2\x80\x8C\xE2\x80\x8D"));
    }

    /**
     * Test that all Unicode whitespace variants are normalized to regular spaces.
     */
    public function test_normalizes_unicode_whitespace_variants(): void
    {
        // U+00A0 NO-BREAK SPACE
        $this->assertEquals('a b', UnicodeNormalizer::normalize("a\xC2\xA0b"));

        // U+2000 EN QUAD
        $this->assertEquals('a b', UnicodeNormalizer::normalize("a\xE2\x80\x80b"));

        // U+2001 EM QUAD
        $this->assertEquals('a b', UnicodeNormalizer::normalize("a\xE2\x80\x81b"));

        // U+2002 EN SPACE
        $this->assertEquals('a b', UnicodeNormalizer::normalize("a\xE2\x80\x82b"));

        // U+2003 EM SPACE
        $this->assertEquals('a b', UnicodeNormalizer::normalize("a\xE2\x80\x83b"));

        // U+2004 THREE-PER-EM SPACE
        $this->assertEquals('a b', UnicodeNormalizer::normalize("a\xE2\x80\x84b"));

        // U+2005 FOUR-PER-EM SPACE
        $this->assertEquals('a b', UnicodeNormalizer::normalize("a\xE2\x80\x85b"));

        // U+2006 SIX-PER-EM SPACE
        $this->assertEquals('a b', UnicodeNormalizer::normalize("a\xE2\x80\x86b"));

        // U+2007 FIGURE SPACE
        $this->assertEquals('a b', UnicodeNormalizer::normalize("a\xE2\x80\x87b"));

        // U+2008 PUNCTUATION SPACE
        $this->assertEquals('a b', UnicodeNormalizer::normalize("a\xE2\x80\x88b"));

        // U+2009 THIN SPACE
        $this->assertEquals('a b', UnicodeNormalizer::normalize("a\xE2\x80\x89b"));

        // U+200A HAIR SPACE
        $this->assertEquals('a b', UnicodeNormalizer::normalize("a\xE2\x80\x8Ab"));

        // U+202F NARROW NO-BREAK SPACE
        $this->assertEquals('a b', UnicodeNormalizer::normalize("a\xE2\x80\xAFb"));

        // U+205F MEDIUM MATHEMATICAL SPACE
        $this->assertEquals('a b', UnicodeNormalizer::normalize("a\xE2\x81\x9Fb"));

        // U+3000 IDEOGRAPHIC SPACE
        $this->assertEquals('a b', UnicodeNormalizer::normalize("a\xE3\x80\x80b"));
    }

    /**
     * Test that multiple consecutive spaces are collapsed into a single space.
     */
    public function test_collapses_multiple_spaces(): void
    {
        $this->assertEquals('a b', UnicodeNormalizer::normalize('a  b'));
        $this->assertEquals('a b', UnicodeNormalizer::normalize('a   b'));
        $this->assertEquals('a b c', UnicodeNormalizer::normalize('a    b    c'));

        // Multiple Unicode whitespace characters should collapse
        $this->assertEquals('a b', UnicodeNormalizer::normalize("a\xC2\xA0\xC2\xA0b"));

        // Mixed regular and Unicode whitespace should collapse
        $this->assertEquals('a b', UnicodeNormalizer::normalize("a \xC2\xA0 b"));
    }

    /**
     * Test NFC normalization (composed vs decomposed characters).
     */
    public function test_nfc_normalization_on_composed_vs_decomposed(): void
    {
        if (!class_exists('Normalizer')) {
            $this->markTestSkipped('Normalizer class not available');
        }

        // é as composed (U+00E9) vs decomposed (e + U+0301 combining acute accent)
        $composed = "\xC3\xA9";           // é (NFC)
        $decomposed = "e\xCC\x81";        // e + combining acute accent (NFD)

        $this->assertEquals(
            UnicodeNormalizer::normalize($composed),
            UnicodeNormalizer::normalize($decomposed),
            'Composed and decomposed forms of é should normalize to the same string'
        );

        // ñ as composed (U+00F1) vs decomposed (n + U+0303 combining tilde)
        $composedN = "\xC3\xB1";          // ñ (NFC)
        $decomposedN = "n\xCC\x83";       // n + combining tilde (NFD)

        $this->assertEquals(
            UnicodeNormalizer::normalize($composedN),
            UnicodeNormalizer::normalize($decomposedN),
            'Composed and decomposed forms of ñ should normalize to the same string'
        );
    }

    /**
     * Test that already normalized strings are unchanged.
     */
    public function test_already_normalized_string_is_unchanged(): void
    {
        $this->assertEquals('hello world', UnicodeNormalizer::normalize('hello world'));
        $this->assertEquals('test-value', UnicodeNormalizer::normalize('test-value'));
        $this->assertEquals("it's a \"test\"", UnicodeNormalizer::normalize("it's a \"test\""));
    }

    /**
     * Test that empty and whitespace-only strings are handled.
     */
    public function test_handles_empty_and_whitespace_strings(): void
    {
        $this->assertEquals('', UnicodeNormalizer::normalize(''));
        $this->assertEquals('', UnicodeNormalizer::normalize('   '));
        $this->assertEquals('', UnicodeNormalizer::normalize("\xC2\xA0"));
    }

    /**
     * Test combined normalizations in a single string.
     */
    public function test_combined_normalizations(): void
    {
        // String with curly quotes, em dash, non-breaking space, and BOM
        $input = "\xEF\xBB\xBF" .          // BOM
                 "\xE2\x80\x9C" .           // left curly double quote
                 "test" .
                 "\xE2\x80\x94" .           // em dash
                 "value" .
                 "\xE2\x80\x9D" .           // right curly double quote
                 "\xC2\xA0" .               // non-breaking space
                 "end";

        $this->assertEquals('"test-value" end', UnicodeNormalizer::normalize($input));
    }

    /**
     * Test leading/trailing whitespace is trimmed.
     */
    public function test_trims_leading_and_trailing_whitespace(): void
    {
        $this->assertEquals('hello', UnicodeNormalizer::normalize('  hello  '));
        $this->assertEquals('hello', UnicodeNormalizer::normalize("\xC2\xA0hello\xC2\xA0"));
    }
}
