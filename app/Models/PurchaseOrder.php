<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

class PurchaseOrder extends Model
{
    use HasFactory, SoftDeletes;

    // Status constants
    const STATUS_DRAFT = 'draft';
    const STATUS_ORDERED = 'ordered';
    const STATUS_PARTIALLY_RECEIVED = 'partially_received';
    const STATUS_RECEIVED = 'received';
    const STATUS_CANCELLED = 'cancelled';

    protected $fillable = [
        'location_id',
        'vendor_id',
        'order_number',
        'vendor_order_number',
        'status',
        'tracking_number',
        'order_date',
        'expected_delivery_date',
        'notes',
        'confirmation_file_path',
        'ordered_by',
    ];

    protected $casts = [
        'order_date' => 'date',
        'expected_delivery_date' => 'date',
    ];

    /**
     * Boot the model.
     */
    protected static function boot()
    {
        parent::boot();

        // Auto-generate order number if not provided
        static::creating(function ($order) {
            if (empty($order->order_number)) {
                $order->order_number = static::generateOrderNumber($order->location_id);
            }
        });
    }

    /**
     * Generate a unique order number.
     */
    public static function generateOrderNumber(int $locationId): string
    {
        $prefix = 'PO-' . $locationId . '-';
        $date = now()->format('Ymd');

        // Find the highest order number for today
        $lastOrder = static::where('location_id', $locationId)
            ->where('order_number', 'like', $prefix . $date . '%')
            ->orderBy('order_number', 'desc')
            ->first();

        if ($lastOrder) {
            // Extract sequence number and increment
            $lastSequence = (int) substr($lastOrder->order_number, -4);
            $sequence = str_pad($lastSequence + 1, 4, '0', STR_PAD_LEFT);
        } else {
            $sequence = '0001';
        }

        return $prefix . $date . '-' . $sequence;
    }

    /**
     * Get the location that owns this purchase order.
     */
    public function location(): BelongsTo
    {
        return $this->belongsTo(Location::class);
    }

    /**
     * Get the vendor for this purchase order.
     */
    public function vendor(): BelongsTo
    {
        return $this->belongsTo(Vendor::class);
    }

    /**
     * Get the user who created this order.
     */
    public function orderedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'ordered_by');
    }

    /**
     * Get the items in this purchase order.
     */
    public function items(): HasMany
    {
        return $this->hasMany(PurchaseOrderItem::class);
    }

    /**
     * Get the users subscribed to this purchase order.
     */
    public function subscribers(): BelongsToMany
    {
        return $this->belongsToMany(User::class, 'purchase_order_subscriptions')
            ->withTimestamps();
    }

    /**
     * Check if order is fully received.
     */
    public function isFullyReceived(): bool
    {
        return $this->items()
            ->whereColumn('quantity_received', '<', 'quantity_ordered')
            ->doesntExist();
    }

    /**
     * Check if order is partially received.
     */
    public function isPartiallyReceived(): bool
    {
        return $this->items()
            ->where('quantity_received', '>', 0)
            ->exists();
    }

    /**
     * Update order status based on received quantities.
     */
    public function updateStatus(): void
    {
        if ($this->status === self::STATUS_CANCELLED) {
            return; // Don't update cancelled orders
        }

        // Check if all items have been un-received (quantity_received = 0 for all items)
        $allUnreceived = $this->items()
            ->where('quantity_received', '>', 0)
            ->doesntExist();

        if ($allUnreceived) {
            // All items have been un-received, revert to ordered status
            $this->status = self::STATUS_ORDERED;
        } elseif ($this->isFullyReceived()) {
            $this->status = self::STATUS_RECEIVED;
        } elseif ($this->isPartiallyReceived()) {
            $this->status = self::STATUS_PARTIALLY_RECEIVED;
        }

        $this->save();
    }

    /**
     * Get total items count.
     */
    public function getTotalItemsAttribute(): int
    {
        return $this->items()->sum('quantity_ordered');
    }

    /**
     * Get total cost, rounded once to the cent (unit costs can be fractions of a cent).
     */
    public function getTotalCostAttribute(): float
    {
        $total = $this->items()
            ->selectRaw('SUM(quantity_ordered * COALESCE(unit_cost, 0)) as total')
            ->value('total');

        return round(round((float) $total, 4), 2);
    }
}

