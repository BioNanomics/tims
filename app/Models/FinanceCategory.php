<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class FinanceCategory extends Model
{
    /** Seeded for every team (#264). The last one is the fallback for unmapped item categories. */
    public const DEFAULTS = [
        'Donations',
        'Fundraiser',
        'Grants',
        'Sponsorships',
        'Registration',
        'Community Outreach',
        'Computers',
        'Field Elements',
        'Marketing',
        'Robot Parts',
        'Storage/Pit',
        'Tools',
        'Travel',
        'Other',
    ];

    public const FALLBACK_NAME = 'Other';

    protected $fillable = [
        'location_id',
        'name',
        'is_fallback',
        'sort_order',
    ];

    protected $casts = [
        'is_fallback' => 'boolean',
        'sort_order' => 'integer',
    ];

    public function location(): BelongsTo
    {
        return $this->belongsTo(Location::class);
    }

    public function mappings(): HasMany
    {
        return $this->hasMany(FinanceCategoryMapping::class);
    }
}
