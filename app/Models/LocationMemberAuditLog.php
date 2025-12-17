<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class LocationMemberAuditLog extends Model
{
    use HasFactory;

    public $timestamps = false;

    protected $fillable = [
        'location_id',
        'target_user_id',
        'actor_user_id',
        'action',
        'old_value',
        'new_value',
        'metadata',
        'created_at',
    ];

    protected function casts(): array
    {
        return [
            'old_value' => 'array',
            'new_value' => 'array',
            'metadata' => 'array',
            'created_at' => 'datetime',
        ];
    }

    /**
     * Get the location this audit log entry belongs to.
     */
    public function location(): BelongsTo
    {
        return $this->belongsTo(Location::class);
    }

    /**
     * Get the target user (the user being affected).
     */
    public function targetUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'target_user_id');
    }

    /**
     * Get the actor user (the user performing the action).
     */
    public function actorUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'actor_user_id');
    }

    /**
     * Create an audit log entry.
     */
    public static function log(
        Location $location,
        User $actor,
        string $action,
        ?User $target = null,
        ?array $oldValue = null,
        ?array $newValue = null,
        ?array $metadata = null
    ): self {
        return self::create([
            'location_id' => $location->id,
            'target_user_id' => $target?->id,
            'actor_user_id' => $actor->id,
            'action' => $action,
            'old_value' => $oldValue,
            'new_value' => $newValue,
            'metadata' => $metadata,
            'created_at' => now(),
        ]);
    }

    /**
     * Get a human-readable action description.
     */
    public function getActionDescription(): string
    {
        $descriptions = [
            'role_changed' => 'Changed role',
            'suspended' => 'Suspended',
            'unsuspended' => 'Unsuspended',
            'invited' => 'Invited',
            'invitation_accepted' => 'Invitation accepted',
            'invitation_declined' => 'Invitation declined',
            'join_request_created' => 'Join request created',
            'join_request_approved' => 'Join request approved',
            'join_request_denied' => 'Join request denied',
            'member_added' => 'Added as member',
            'member_removed' => 'Removed',
            'join_link_created' => 'Join link created',
            'join_link_revoked' => 'Join link revoked',
            'ownership_transferred' => 'Ownership transferred to',
        ];

        return $descriptions[$this->action] ?? $this->action;
    }
}

