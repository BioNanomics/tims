<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\DB;

class PurchaseOrderItem extends Model
{
    use HasFactory;

    protected $fillable = [
        'purchase_order_id',
        'item_id',
        'item_name',
        'quantity_ordered',
        'quantity_received',
        'pack_size',
        'packs_ordered',
        'unit_cost',
        'notes',
        'shopping_list_item_id',
    ];

    protected $casts = [
        'quantity_ordered' => 'integer',
        'quantity_received' => 'integer',
        'pack_size' => 'integer',
        'packs_ordered' => 'integer',
        'unit_cost' => 'decimal:2',
    ];

    /**
     * Get the purchase order that owns this item.
     */
    public function purchaseOrder(): BelongsTo
    {
        return $this->belongsTo(PurchaseOrder::class);
    }

    /**
     * Get the associated inventory item (if exists).
     */
    public function item(): BelongsTo
    {
        return $this->belongsTo(Item::class);
    }

    /**
     * Get the associated shopping list item (if exists).
     */
    public function shoppingListItem(): BelongsTo
    {
        return $this->belongsTo(ShoppingListItem::class);
    }

    /**
     * Get remaining quantity to receive.
     */
    public function getRemainingQuantityAttribute(): int
    {
        return max(0, $this->quantity_ordered - $this->quantity_received);
    }

    /**
     * The pack size the vendor currently sells this item in (1 when sold individually or
     * not linked). Read once, when a line is added to an order; the line keeps it after that.
     */
    public static function currentPackSize(?int $itemId, ?int $vendorId): int
    {
        if (! $itemId || ! $vendorId) {
            return 1;
        }

        $packSize = DB::table('item_vendor')
            ->where('item_id', $itemId)
            ->where('vendor_id', $vendorId)
            ->value('pack_size');

        return max(1, (int) ($packSize ?? 1));
    }

    /**
     * Single units for an amount entered as whole packs plus loose units (e.g. a short
     * shipment or an opened pack), using this line's saved pack size.
     */
    public function unitsFor(int $packs, int $looseUnits): int
    {
        return max(0, $packs) * max(1, (int) $this->pack_size) + max(0, $looseUnits);
    }

    /**
     * Check if item is fully received.
     */
    public function isFullyReceived(): bool
    {
        return $this->quantity_received >= $this->quantity_ordered;
    }
}

