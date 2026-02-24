<?php

namespace Tests\Unit\Rules;

use App\Rules\PhoneNumber;
use Illuminate\Support\Facades\Validator;
use Tests\TestCase;

class PhoneNumberTest extends TestCase
{
    public function test_accepts_valid_10_digit_phone(): void
    {
        $this->assertPasses('5551234567');
    }

    public function test_accepts_formatted_phone_with_dashes(): void
    {
        $this->assertPasses('555-123-4567');
    }

    public function test_accepts_formatted_phone_with_parentheses(): void
    {
        $this->assertPasses('(555) 123-4567');
    }

    public function test_accepts_phone_with_country_code(): void
    {
        $this->assertPasses('+1-555-123-4567');
    }

    public function test_accepts_phone_with_dots(): void
    {
        $this->assertPasses('555.123.4567');
    }

    public function test_rejects_phone_with_too_few_digits(): void
    {
        $this->assertFails('123-456');
    }

    public function test_rejects_phone_with_too_many_digits(): void
    {
        $this->assertFails('1234567890123456');
    }

    public function test_rejects_phone_with_letters(): void
    {
        $this->assertFails('555-ABC-4567');
    }

    public function test_allows_null(): void
    {
        $this->assertPasses(null);
    }

    public function test_allows_empty_string(): void
    {
        $this->assertPasses('');
    }

    private function assertPasses(mixed $value): void
    {
        $validator = Validator::make(
            ['phone' => $value],
            ['phone' => ['nullable', new PhoneNumber]]
        );

        $this->assertFalse($validator->fails(), "Expected '{$value}' to pass validation");
    }

    private function assertFails(mixed $value): void
    {
        $validator = Validator::make(
            ['phone' => $value],
            ['phone' => ['nullable', new PhoneNumber]]
        );

        $this->assertTrue($validator->fails(), "Expected '{$value}' to fail validation");
    }
}
