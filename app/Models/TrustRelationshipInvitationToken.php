<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class TrustRelationshipInvitationToken extends Model
{
    use HasFactory;

    protected $fillable = [
        'location_id',
        'token',
        'created_by_user_id',
        'expires_at',
        'max_uses',
        'uses_count',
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
     * Set the max_uses attribute.
     * Convert 0 to null for unlimited uses.
     */
    protected function setMaxUsesAttribute($value): void
    {
        $this->attributes['max_uses'] = ($value === 0 || $value === '0') ? null : $value;
    }

    /**
     * Get the location that created this invitation token.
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
     * Get the trust relationships created via this token.
     */
    public function trustRelationships(): HasMany
    {
        return $this->hasMany(TrustRelationship::class, 'invitation_token_id');
    }

    /**
     * Generate a new token string.
     */
    public static function generateToken(): string
    {
        return bin2hex(random_bytes(32)); // 64-character hex string
    }

    /**
     * Check if the token is valid (not expired, active, and within use limit).
     */
    public function isValid(): bool
    {
        if (!$this->is_active) {
            return false;
        }

        if ($this->expires_at->isPast()) {
            return false;
        }

        if ($this->max_uses !== null && $this->uses_count >= $this->max_uses) {
            return false;
        }

        return true;
    }

    /**
     * Get the reason why the token is invalid, or null if valid.
     */
    public function getInvalidReason(): ?string
    {
        if (!$this->is_active) {
            return 'This invitation has been revoked.';
        }

        if ($this->expires_at->isPast()) {
            return 'This invitation has expired.';
        }

        if ($this->max_uses !== null && $this->uses_count >= $this->max_uses) {
            return 'This invitation has already been used.';
        }

        return null;
    }

    /**
     * Increment the uses count.
     */
    public function incrementUses(): void
    {
        $this->increment('uses_count');
    }

    /**
     * Deactivate (revoke) this token.
     */
    public function deactivate(): void
    {
        $this->update(['is_active' => false]);
    }

    /**
     * Scope to get valid tokens.
     */
    public function scopeValid(Builder $query): Builder
    {
        return $query->where('is_active', true)
            ->where('expires_at', '>', now())
            ->where(function ($q) {
                $q->whereNull('max_uses')
                    ->orWhereRaw('uses_count < max_uses');
            });
    }

    /**
     * Scope to find by token string.
     */
    public function scopeByToken(Builder $query, string $token): Builder
    {
        return $query->where('token', $token);
    }

    /**
     * Get the invitation URL for this token.
     */
    public function getInvitationUrl(): string
    {
        return url('/trust-invitations/' . $this->token);
    }
}

