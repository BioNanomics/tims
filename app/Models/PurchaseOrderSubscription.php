<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class PurchaseOrderSubscription extends Model
{
    use HasFactory;

    protected $fillable = [
        'purchase_order_id',
        'user_id',
    ];

    /**
     * Get the purchase order that this subscription belongs to.
     */
    public function purchaseOrder(): BelongsTo
    {
        return $this->belongsTo(PurchaseOrder::class);
    }

    /**
     * Get the user who is subscribed.
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}

