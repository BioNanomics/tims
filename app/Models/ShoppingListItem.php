<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ShoppingListItem extends Model
{
    use HasFactory;

    protected $fillable = [
        'location_id',
        'item_id',
        'item_name',
        'quantity',
        'notes',
        'product_url',
        'needed_by',
        'vendor_id',
        'added_by',
        'import_session_id',
        'bom_sku',
        'bom_description',
    ];

    protected $casts = [
        'quantity' => 'integer',
        'needed_by' => 'date',
    ];

    /**
     * Get the location that owns this shopping list item.
     */
    public function location(): BelongsTo
    {
        return $this->belongsTo(Location::class);
    }

    /**
     * Get the associated inventory item (if exists).
     */
    public function item(): BelongsTo
    {
        return $this->belongsTo(Item::class);
    }

    /**
     * Get the preferred vendor.
     */
    public function vendor(): BelongsTo
    {
        return $this->belongsTo(Vendor::class);
    }

    /**
     * Get the user who added this item.
     */
    public function addedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'added_by');
    }
}

