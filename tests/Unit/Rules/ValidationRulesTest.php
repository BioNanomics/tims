<?php

namespace Tests\Unit\Rules;

use App\Rules\ValidationRules;
use Illuminate\Support\Facades\Validator;
use Tests\TestCase;

class ValidationRulesTest extends TestCase
{
    // ========== Valid emails ==========

    public function test_accepts_standard_email(): void
    {
        $this->assertPasses('user@example.com');
    }

    public function test_accepts_email_with_subdomain(): void
    {
        $this->assertPasses('user@mail.example.com');
    }

    public function test_accepts_email_with_plus_tag(): void
    {
        $this->assertPasses('user+tag@example.com');
    }

    public function test_accepts_email_with_dots_in_local(): void
    {
        $this->assertPasses('first.last@example.com');
    }

    public function test_accepts_email_with_long_tld(): void
    {
        $this->assertPasses('user@example.museum');
    }

    public function test_accepts_email_with_two_char_tld(): void
    {
        $this->assertPasses('user@example.uk');
    }

    // ========== Invalid emails ==========

    public function test_rejects_email_without_tld(): void
    {
        $this->assertFails('user@localhost');
    }

    public function test_rejects_email_with_single_char_tld(): void
    {
        $this->assertFails('user@example.c');
    }

    public function test_rejects_email_without_at_sign(): void
    {
        $this->assertFails('userexample.com');
    }

    public function test_rejects_email_with_spaces(): void
    {
        $this->assertFails('user @example.com');
    }

    public function test_rejects_email_with_numeric_tld(): void
    {
        $this->assertFails('user@example.123');
    }

    public function test_rejects_email_exceeding_max_length(): void
    {
        $localPart = str_repeat('a', 250);
        $this->assertFails($localPart . '@example.com');
    }

    // ========== Constant structure ==========

    public function test_email_rules_contains_rfc_validation(): void
    {
        $this->assertContains('email:rfc', ValidationRules::EMAIL_RULES);
    }

    public function test_email_rules_contains_max_length(): void
    {
        $this->assertContains('max:255', ValidationRules::EMAIL_RULES);
    }

    public function test_email_rules_contains_tld_regex(): void
    {
        $hasRegex = false;
        foreach (ValidationRules::EMAIL_RULES as $rule) {
            if (str_starts_with($rule, 'regex:')) {
                $hasRegex = true;
                break;
            }
        }
        $this->assertTrue($hasRegex, 'EMAIL_RULES should contain a regex rule for TLD validation');
    }

    private function assertPasses(string $value): void
    {
        $validator = Validator::make(
            ['email' => $value],
            ['email' => array_merge(['required'], ValidationRules::EMAIL_RULES)]
        );

        $this->assertFalse($validator->fails(), "Expected '{$value}' to pass validation");
    }

    private function assertFails(string $value): void
    {
        $validator = Validator::make(
            ['email' => $value],
            ['email' => array_merge(['required'], ValidationRules::EMAIL_RULES)]
        );

        $this->assertTrue($validator->fails(), "Expected '{$value}' to fail validation");
    }
}
