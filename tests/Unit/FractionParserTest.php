<?php

namespace Tests\Unit;

use App\Support\FractionParser;
use PHPUnit\Framework\TestCase;

class FractionParserTest extends TestCase
{
    /**
     * Test parsing simple fractions.
     */
    public function test_parses_simple_fractions(): void
    {
        $this->assertEquals(0.5, FractionParser::parse('1/2'));
        $this->assertEquals(0.25, FractionParser::parse('1/4'));
        $this->assertEquals(0.75, FractionParser::parse('3/4'));
        $this->assertEquals(0.625, FractionParser::parse('5/8'));
        $this->assertEquals(0.375, FractionParser::parse('3/8'));
        $this->assertEquals(0.4375, FractionParser::parse('7/16'));
    }

    /**
     * Test parsing mixed numbers with dash separator.
     */
    public function test_parses_mixed_numbers_with_dash(): void
    {
        $this->assertEquals(1.25, FractionParser::parse('1-1/4'));
        $this->assertEquals(2.5, FractionParser::parse('2-1/2'));
        $this->assertEquals(3.375, FractionParser::parse('3-3/8'));
        $this->assertEquals(10.75, FractionParser::parse('10-3/4'));
    }

    /**
     * Test parsing mixed numbers with space separator.
     */
    public function test_parses_mixed_numbers_with_space(): void
    {
        $this->assertEquals(1.25, FractionParser::parse('1 1/4'));
        $this->assertEquals(2.5, FractionParser::parse('2 1/2'));
        $this->assertEquals(3.375, FractionParser::parse('3 3/8'));
    }

    /**
     * Test parsing decimal values.
     */
    public function test_parses_decimal_values(): void
    {
        $this->assertEquals(1.25, FractionParser::parse('1.25'));
        $this->assertEquals(0.5, FractionParser::parse('0.5'));
        $this->assertEquals(3.14159, FractionParser::parse('3.14159'));
    }

    /**
     * Test parsing whole numbers.
     */
    public function test_parses_whole_numbers(): void
    {
        $this->assertEquals(3.0, FractionParser::parse('3'));
        $this->assertEquals(42.0, FractionParser::parse('42'));
        $this->assertEquals(0.0, FractionParser::parse('0'));
    }

    /**
     * Test parsing numeric input (int and float).
     */
    public function test_parses_numeric_input(): void
    {
        $this->assertEquals(1.25, FractionParser::parse(1.25));
        $this->assertEquals(3.0, FractionParser::parse(3));
        $this->assertEquals(0.0, FractionParser::parse(0));
    }

    /**
     * Test parsing negative decimals.
     */
    public function test_parses_negative_decimals(): void
    {
        $this->assertEquals(-1.5, FractionParser::parse('-1.5'));
        $this->assertEquals(-3.0, FractionParser::parse('-3'));
        $this->assertEquals(-0.75, FractionParser::parse('-0.75'));
    }

    /**
     * Test parsing negative simple fractions.
     */
    public function test_parses_negative_simple_fractions(): void
    {
        $this->assertEquals(-0.75, FractionParser::parse('-3/4'));
        $this->assertEquals(-0.5, FractionParser::parse('-1/2'));
        $this->assertEquals(-0.25, FractionParser::parse('-1/4'));
    }

    /**
     * Test parsing negative mixed numbers.
     */
    public function test_parses_negative_mixed_numbers(): void
    {
        $this->assertEquals(-2.25, FractionParser::parse('-2-1/4'));
        $this->assertEquals(-1.5, FractionParser::parse('-1-1/2'));
        $this->assertEquals(-3.375, FractionParser::parse('-3-3/8'));
    }

    /**
     * Test null and empty input returns null.
     */
    public function test_returns_null_for_empty_input(): void
    {
        $this->assertNull(FractionParser::parse(null));
        $this->assertNull(FractionParser::parse(''));
        $this->assertNull(FractionParser::parse('   '));
    }

    /**
     * Test invalid input returns null.
     */
    public function test_returns_null_for_invalid_input(): void
    {
        $this->assertNull(FractionParser::parse('abc'));
        $this->assertNull(FractionParser::parse('not a number'));
        $this->assertNull(FractionParser::parse('1/2/3'));
        $this->assertNull(FractionParser::parse('1-2-3'));
    }

    /**
     * Test division by zero returns null.
     */
    public function test_returns_null_for_division_by_zero(): void
    {
        $this->assertNull(FractionParser::parse('1/0'));
        $this->assertNull(FractionParser::parse('3/0'));
        $this->assertNull(FractionParser::parse('1-1/0'));
    }

    /**
     * Test whitespace handling.
     */
    public function test_handles_whitespace(): void
    {
        $this->assertEquals(0.75, FractionParser::parse('  3/4  '));
        $this->assertEquals(1.25, FractionParser::parse('  1-1/4  '));
        $this->assertEquals(2.5, FractionParser::parse('  2.5  '));
    }

    /**
     * Test isValid method.
     */
    public function test_is_valid_method(): void
    {
        $this->assertTrue(FractionParser::isValid('1/2'));
        $this->assertTrue(FractionParser::isValid('1-1/4'));
        $this->assertTrue(FractionParser::isValid('1.25'));
        $this->assertTrue(FractionParser::isValid('')); // Empty is valid (nullable)
        $this->assertTrue(FractionParser::isValid(null)); // Null is valid (nullable)
        $this->assertFalse(FractionParser::isValid('abc'));
        $this->assertFalse(FractionParser::isValid('1/0'));
    }
}

