<?php

namespace App\Models\Traits;

trait GeneratesTokens
{
    /**
     * Generate a new token string (64-character hex string).
     */
    public static function generateToken(): string
    {
        return bin2hex(random_bytes(32)); // 64-character hex string
    }
}
