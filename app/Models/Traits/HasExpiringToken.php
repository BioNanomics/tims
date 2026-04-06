<?php

namespace App\Models\Traits;

use Illuminate\Database\Eloquent\Builder;

trait HasExpiringToken
{
    use GeneratesTokens;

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
     * Increment the uses count.
     */
    public function incrementUses(): void
    {
        $this->increment('uses_count');
    }

    /**
     * Deactivate this token.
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
}
