<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ItemCheckout extends Model
{
    use HasFactory;

    protected $fillable = [
        'item_id',
        'user_id',
        'quantity',
        'checked_out_at',
        'expected_return_at',
        'returned_at',
        'notes',
        'overdue_notification_sent_at',
    ];

    protected $casts = [
        'quantity' => 'integer',
        'checked_out_at' => 'datetime',
        'expected_return_at' => 'datetime',
        'returned_at' => 'datetime',
        'overdue_notification_sent_at' => 'datetime',
    ];

    /**
     * Get the item that was checked out.
     */
    public function item(): BelongsTo
    {
        return $this->belongsTo(Item::class);
    }

    /**
     * Get the user who checked out the item.
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * Scope to get active checkouts (not returned).
     */
    public function scopeActive(Builder $query): Builder
    {
        return $query->whereNull('returned_at');
    }

    /**
     * Scope to get overdue checkouts.
     */
    public function scopeOverdue(Builder $query): Builder
    {
        return $query->whereNull('returned_at')
            ->whereNotNull('expected_return_at')
            ->where('expected_return_at', '<', now());
    }

    /**
     * Check if this checkout is overdue.
     */
    public function isOverdue(): bool
    {
        if ($this->returned_at !== null) {
            return false;
        }

        if ($this->expected_return_at === null) {
            return false;
        }

        return $this->expected_return_at->isPast();
    }

    /**
     * Check if this checkout is active.
     */
    public function isActive(): bool
    {
        return $this->returned_at === null;
    }

    /**
     * Mark this checkout as returned.
     */
    public function markAsReturned(): void
    {
        $this->returned_at = now();
        $this->save();
    }
}
