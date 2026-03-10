<?php

namespace App\Models;

use App\Rules\PhoneNumber;
use App\Rules\ValidationRules;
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
            'contact_email' => array_merge(['nullable', 'required_without:contact_phone'], ValidationRules::EMAIL_RULES),
            'contact_phone' => [
                'nullable',
                'string',
                'max:255',
                new PhoneNumber,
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

