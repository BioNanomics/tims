<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class VendorContact extends Model
{
    protected $fillable = [
        'location_id',
        'vendor_id',
        'contact_name',
        'contact_role',
        'contact_email',
        'contact_phone',
        'notes',
    ];

    /**
     * Validation rules for vendor contacts.
     * At least one of email or phone must be provided.
     */
    public static function validationRules(): array
    {
        return [
            'contact_name' => 'required|string|max:255',
            'contact_role' => 'nullable|string|max:255',
            'contact_email' => [
                'nullable',
                'email:rfc',
                'max:255',
                'required_without:contact_phone',
                // Ensure email has a valid TLD (at least 2 characters after the last dot)
                'regex:/^[a-zA-Z0-9._%+-]+@[a-zA-Z0-9.-]+\.[a-zA-Z]{2,}$/',
            ],
            'contact_phone' => [
                'nullable',
                'string',
                'max:255',
                // Require at least 10 digits (standard phone number length)
                // Optional country code with + prefix, accepts formats like:
                // (555) 123-4567, 555-123-4567, +1-555-123-4567, 5551234567, 555.123.4567
                function ($attribute, $value, $fail) {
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
                },
                'required_without:contact_email',
            ],
            'notes' => 'nullable|string',
        ];
    }

    public function location(): BelongsTo
    {
        return $this->belongsTo(Location::class);
    }

    public function vendor(): BelongsTo
    {
        return $this->belongsTo(Vendor::class);
    }
}

