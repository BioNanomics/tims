<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class TrustAccount extends Model
{
    protected $fillable = [
        'location_id',
        'trusted_location_id',
        'balance',
        'emergency_override',
        'notes',
    ];

    protected function casts(): array
    {
        return [
            'balance' => 'decimal:2',
            'emergency_override' => 'boolean',
        ];
    }

    // Relationships
    public function location(): BelongsTo
    {
        return $this->belongsTo(Location::class, 'location_id');
    }

    public function trustedLocation(): BelongsTo
    {
        return $this->belongsTo(Location::class, 'trusted_location_id');
    }

    public function transactions(): HasMany
    {
        return $this->hasMany(TrustAccountTransaction::class);
    }

    // Methods
    public function credit(float $amount, User $performedBy, ?string $description = null): void
    {
        $this->increment('balance', $amount);

        $this->transactions()->create([
            'amount' => $amount,
            'type' => 'credit',
            'description' => $description ?? 'Manual credit',
            'performed_by_user_id' => $performedBy->id,
        ]);
    }

    public function debit(float $amount, User $performedBy, ?string $description = null): void
    {
        $this->decrement('balance', $amount);

        $this->transactions()->create([
            'amount' => $amount,
            'type' => 'debit',
            'description' => $description ?? 'Manual debit',
            'performed_by_user_id' => $performedBy->id,
        ]);
    }

    public function hasBalance(float $amount): bool
    {
        return $this->balance >= $amount;
    }

    public function canTransfer(float $amount): bool
    {
        return $this->emergency_override || $this->hasBalance($amount);
    }
}
