<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class VendorRelationship extends Model
{
    protected $fillable = [
        'location_id',
        'vendor_id',
        'account_number',
        'discount_rate',
        'payment_terms',
        'contact_name',
        'contact_email',
        'contact_phone',
        'notes',
    ];

    protected $casts = [
        'discount_rate' => 'decimal:2',
    ];

    /**
     * Get the location that owns this relationship.
     */
    public function location(): BelongsTo
    {
        return $this->belongsTo(Location::class);
    }

    /**
     * Get the vendor in this relationship.
     */
    public function vendor(): BelongsTo
    {
        return $this->belongsTo(Vendor::class);
    }
}
