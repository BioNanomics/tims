<?php

namespace App\Rules;

use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

class PhoneNumber implements ValidationRule
{
    /**
     * Run the validation rule.
     *
     * Require at least 10 digits (standard phone number length).
     * Optional country code with + prefix, accepts formats like:
     * (555) 123-4567, 555-123-4567, +1-555-123-4567, 5551234567, 555.123.4567
     */
    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if ($value === null || $value === '') {
            return; // nullable is handled separately
        }

        // Remove all non-digit characters except the leading +
        $digitsOnly = preg_replace('/[^0-9]/', '', $value);

        if (strlen($digitsOnly) < 10) {
            $fail('The ' . str_replace('_', ' ', $attribute) . ' must contain at least 10 digits.');
        }

        if (strlen($digitsOnly) > 15) {
            $fail('The ' . str_replace('_', ' ', $attribute) . ' must not exceed 15 digits.');
        }

        // Validate format: only allow digits, spaces, dashes, dots, parentheses, and optional leading +
        if (!preg_match('/^[\+]?[0-9()\-\s\.]+$/', $value)) {
            $fail('The ' . str_replace('_', ' ', $attribute) . ' format is invalid.');
        }
    }
}
