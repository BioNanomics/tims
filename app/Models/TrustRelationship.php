<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Builder;

class TrustRelationship extends Model
{
    use HasFactory;

    protected $fillable = [
        'requester_location_id',
        'requested_location_id',
        'status',
        'requested_at',
        'responded_at',
        'revoked_at',
        'revoked_by_location_id',
    ];

    protected function casts(): array
    {
        return [
            'requested_at' => 'datetime',
            'responded_at' => 'datetime',
            'revoked_at' => 'datetime',
        ];
    }

    // Relationships
    public function requesterLocation(): BelongsTo
    {
        return $this->belongsTo(Location::class, 'requester_location_id');
    }

    public function requestedLocation(): BelongsTo
    {
        return $this->belongsTo(Location::class, 'requested_location_id');
    }

    public function revokedByLocation(): BelongsTo
    {
        return $this->belongsTo(Location::class, 'revoked_by_location_id');
    }

    // Scopes
    public function scopePending(Builder $query): Builder
    {
        return $query->where('status', 'pending');
    }

    public function scopeApproved(Builder $query): Builder
    {
        return $query->where('status', 'approved');
    }

    public function scopeActive(Builder $query): Builder
    {
        return $query->where('status', 'approved')->whereNull('revoked_at');
    }

    // Methods
    public function approve(): void
    {
        $this->update([
            'status' => 'approved',
            'responded_at' => now(),
        ]);

        // Create trust accounts for both locations
        TrustAccount::firstOrCreate([
            'location_id' => $this->requester_location_id,
            'trusted_location_id' => $this->requested_location_id,
        ]);

        TrustAccount::firstOrCreate([
            'location_id' => $this->requested_location_id,
            'trusted_location_id' => $this->requester_location_id,
        ]);
    }

    public function reject(): void
    {
        $this->update([
            'status' => 'rejected',
            'responded_at' => now(),
        ]);
    }

    public function revoke(Location $revokedBy): void
    {
        $this->update([
            'status' => 'revoked',
            'revoked_at' => now(),
            'revoked_by_location_id' => $revokedBy->id,
        ]);
    }
}
