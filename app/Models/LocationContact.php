<?php

namespace App\Models;

use App\Rules\PhoneNumber;
use App\Rules\ValidationRules;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class LocationContact extends Model
{
    protected $fillable = [
        'location_id',
        'name',
        'role',
        'email',
        'phone',
        'notes',
        'display_to_trusted',
    ];

    protected function casts(): array
    {
        return [
            'display_to_trusted' => 'boolean',
        ];
    }

    /**
     * Validation rules for location contacts.
     * At least one of email or phone must be provided.
     */
    public static function validationRules(): array
    {
        return [
            'name' => 'required|string|max:255',
            'role' => 'nullable|string|max:255',
            'email' => array_merge(['nullable', 'required_without:phone'], ValidationRules::EMAIL_RULES),
            'phone' => [
                'nullable',
                'string',
                'max:255',
                new PhoneNumber,
                'required_without:email',
            ],
            'notes' => 'nullable|string',
            'display_to_trusted' => 'boolean',
        ];
    }

    public function location(): BelongsTo
    {
        return $this->belongsTo(Location::class);
    }
}

