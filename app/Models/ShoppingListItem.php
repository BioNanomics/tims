<?php

namespace App\Models;

use App\Support\PackOrder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\DB;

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
        'trusted_location_id',
        'trusted_item_id',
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
     * The trusted location to request this line from, instead of a vendor.
     * Includes deleted locations so the line can still say where it came from.
     */
    public function trustedLocation(): BelongsTo
    {
        return $this->belongsTo(Location::class, 'trusted_location_id')->withTrashed();
    }

    /**
     * The item at the trusted location. Null when that item has been deleted.
     */
    public function trustedItem(): BelongsTo
    {
        return $this->belongsTo(Item::class, 'trusted_item_id');
    }

    /**
     * Units per pack from this line's vendor for its item (item_vendor.pack_size).
     * 1 when the line has no linked item or vendor, or the item isn't linked to that vendor.
     */
    public function packSize(): int
    {
        if (! $this->item_id || ! $this->vendor_id) {
            return 1;
        }

        if ($this->relationLoaded('item') && $this->item?->relationLoaded('vendors')) {
            $packSize = $this->item->vendors->firstWhere('id', $this->vendor_id)?->pivot?->pack_size;
        } else {
            $packSize = DB::table('item_vendor')
                ->where('item_id', $this->item_id)
                ->where('vendor_id', $this->vendor_id)
                ->value('pack_size');
        }

        return max(1, (int) ($packSize ?? 1));
    }

    /**
     * The whole packs to order for this line's quantity (units needed).
     */
    public function packOrder(): PackOrder
    {
        return PackOrder::for((int) $this->quantity, $this->packSize());
    }

    /**
     * Get the user who added this item.
     */
    public function addedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'added_by');
    }
}

