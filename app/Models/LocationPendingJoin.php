<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class LocationPendingJoin extends Model
{
    use HasFactory;

    protected $table = 'location_pending_joins';

    protected $fillable = [
        'location_id',
        'join_token_id',
        'type',
        'email',
        'token',
        'invited_by_user_id',
        'user_id',
        'status',
        'role',
        'custom_message',
        'expires_at',
        'responded_at',
        'responded_by_user_id',
    ];

    protected function casts(): array
    {
        return [
            'expires_at' => 'datetime',
            'responded_at' => 'datetime',
        ];
    }

    /**
     * Get the location this invitation is for.
     */
    public function location(): BelongsTo
    {
        return $this->belongsTo(Location::class);
    }

    /**
     * Get the user who sent the invitation.
     */
    public function invitedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'invited_by_user_id');
    }

    /**
     * Get the invited user (if they have an account).
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * Get the join token (for join link requests).
     */
    public function joinToken(): BelongsTo
    {
        return $this->belongsTo(LocationJoinToken::class, 'join_token_id');
    }

    /**
     * Get the user who responded to the request.
     */
    public function respondedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'responded_by_user_id');
    }

    /**
     * Generate a unique invitation token.
     */
    public static function generateToken(): string
    {
        return bin2hex(random_bytes(32)); // 64-character hex string
    }

    /**
     * Check if the invitation is valid.
     */
    public function isValid(): bool
    {
        return $this->status === 'pending' && !$this->expires_at->isPast();
    }

    /**
     * Accept the invitation.
     */
    public function accept(User $user): void
    {
        $this->update([
            'status' => 'accepted',
            'user_id' => $user->id,
            'responded_at' => now(),
        ]);

        // Add user to the location
        $this->location->addUser($user, $this->role);
    }

    /**
     * Decline the invitation.
     */
    public function decline(): void
    {
        $this->update([
            'status' => 'declined',
            'responded_at' => now(),
        ]);
    }

    /**
     * Approve a join link request (admin action).
     */
    public function approve(User $responder): void
    {
        $this->update([
            'status' => 'approved',
            'responded_by_user_id' => $responder->id,
            'responded_at' => now(),
        ]);

        // Add user to the location
        $this->location->addUser($this->user, $this->role);

        // Log the action
        LocationMemberAuditLog::log(
            $this->location,
            $responder,
            'join_request_approved',
            $this->user,
            null,
            ['role' => $this->role],
            [
                'via' => 'join_link',
                'join_token_id' => $this->join_token_id,
                'pending_join_id' => $this->id,
            ]
        );
    }

    /**
     * Reject a join link request (admin action).
     */
    public function reject(User $responder): void
    {
        $this->update([
            'status' => 'rejected',
            'responded_by_user_id' => $responder->id,
            'responded_at' => now(),
        ]);

        // Log the action
        LocationMemberAuditLog::log(
            $this->location,
            $responder,
            'join_request_denied',
            $this->user,
            null,
            null,
            [
                'via' => 'join_link',
                'join_token_id' => $this->join_token_id,
                'pending_join_id' => $this->id,
            ]
        );
    }

    /**
     * Scope to get pending invitations.
     */
    public function scopePending(Builder $query): Builder
    {
        return $query->where('status', 'pending')
            ->where('expires_at', '>', now());
    }

    /**
     * Scope to find by token.
     */
    public function scopeByToken(Builder $query, string $token): Builder
    {
        return $query->where('token', $token);
    }

    /**
     * Scope to find by email.
     */
    public function scopeByEmail(Builder $query, string $email): Builder
    {
        return $query->where('email', strtolower($email));
    }

    /**
     * Scope to get email invitations only.
     */
    public function scopeEmailInvitations(Builder $query): Builder
    {
        return $query->where('type', 'email_invitation');
    }

    /**
     * Scope to get join link requests only.
     */
    public function scopeJoinLinkRequests(Builder $query): Builder
    {
        return $query->where('type', 'join_link_request');
    }

    /**
     * Get the invitation URL.
     */
    public function getInvitationUrl(): string
    {
        return url('/locations/invitations/' . $this->token);
    }
}

