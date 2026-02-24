<?php

namespace App\Rules;

class ValidationRules
{
    /**
     * Standard email validation rules with TLD check.
     * Ensures email has a valid TLD (at least 2 characters after the last dot).
     */
    public const EMAIL_RULES = [
        'email:rfc',
        'max:255',
        'regex:/^[a-zA-Z0-9._%+-]+@[a-zA-Z0-9.-]+\.[a-zA-Z]{2,}$/',
    ];
}
