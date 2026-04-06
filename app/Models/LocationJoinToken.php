<?php

namespace App\Models;

use App\Models\Traits\HasExpiringToken;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class LocationJoinToken extends Model
{
    use HasFactory, HasExpiringToken;

    protected $fillable = [
        'location_id',
        'token',
        'created_by_user_id',
        'expires_at',
        'max_uses',
        'uses_count',
        'default_role',
        'is_active',
    ];

    protected function casts(): array
    {
        return [
            'expires_at' => 'datetime',
            'max_uses' => 'integer',
            'uses_count' => 'integer',
            'is_active' => 'boolean',
        ];
    }

    /**
     * Get the location this token is for.
     */
    public function location(): BelongsTo
    {
        return $this->belongsTo(Location::class);
    }

    /**
     * Get the user who created this token.
     */
    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by_user_id');
    }

    /**
     * Scope to find by token string.
     */
    public function scopeByToken(Builder $query, string $token): Builder
    {
        return $query->where('token', $token);
    }

    /**
     * Get the join URL for this token.
     */
    public function getJoinUrl(): string
    {
        return url('/locations/join/' . $this->token);
    }
}

