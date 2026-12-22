<?php

namespace App\Models;

use App\Models\Traits\GeneratesTokens;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A global admin's invitation for someone new to sign up and create their own team (#256).
 * Accepting it registers the account (see RegisteredUserController) and sends the new
 * user to create their location. Expires like a location member invitation.
 */
class FounderInvitation extends Model
{
    use GeneratesTokens;

    /** Same as location member invitations (LocationMemberInvitationController::store). */
    public const EXPIRES_AFTER_DAYS = 7;

    protected $fillable = [
        'email',
        'token',
        'note',
        'invited_by_user_id',
        'status',
        'expires_at',
        'last_sent_at',
        'accepted_at',
        'accepted_by_user_id',
    ];

    protected function casts(): array
    {
        return [
            'expires_at' => 'datetime',
            'last_sent_at' => 'datetime',
            'accepted_at' => 'datetime',
        ];
    }

    public function invitedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'invited_by_user_id');
    }

    public function acceptedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'accepted_by_user_id');
    }

    /**
     * Not yet accepted or revoked (it may still have expired).
     */
    public function scopePending(Builder $query): Builder
    {
        return $query->where('status', 'pending');
    }

    public function isValid(): bool
    {
        return $this->status === 'pending' && ! $this->expires_at->isPast();
    }

    /**
     * The valid invitation for this token, if any.
     */
    public static function findValid(?string $token): ?self
    {
        if (! $token) {
            return null;
        }

        $invitation = static::where('token', $token)->first();

        return $invitation?->isValid() ? $invitation : null;
    }

    public function getInvitationUrl(): string
    {
        return route('founder-invitations.show', $this->token);
    }
}
