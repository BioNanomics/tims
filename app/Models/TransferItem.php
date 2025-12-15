<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class TransferItem extends Model
{
    use HasFactory;

    protected $fillable = [
        'transfer_id',
        'source_item_id',
        'destination_item_id',
        'quantity',
        'merged',
        'source_item_name',
        'destination_item_name',
    ];

    protected $casts = [
        'quantity' => 'integer',
        'merged' => 'boolean',
    ];

    /**
     * Get the transfer.
     */
    public function transfer(): BelongsTo
    {
        return $this->belongsTo(Transfer::class);
    }

    /**
     * Get the source item.
     */
    public function sourceItem(): BelongsTo
    {
        return $this->belongsTo(Item::class, 'source_item_id');
    }

    /**
     * Get the destination item (if merged).
     */
    public function destinationItem(): BelongsTo
    {
        return $this->belongsTo(Item::class, 'destination_item_id');
    }

    /**
     * Check if item was merged.
     */
    public function isMerged(): bool
    {
        return $this->merged;
    }
}
