<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class NotificationPreference extends Model
{
    protected $fillable = [
        'user_id',
        'location_id',
        'notification_type',
        'email_enabled',
        'in_app_enabled',
    ];

    protected function casts(): array
    {
        return [
            'email_enabled' => 'boolean',
            'in_app_enabled' => 'boolean',
        ];
    }

    /**
     * Get the user that owns this preference.
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * Get the location this preference is for (nullable for global preferences).
     */
    public function location(): BelongsTo
    {
        return $this->belongsTo(Location::class);
    }

    /**
     * Check if a user should receive a notification of a given type.
     */
    public static function shouldNotify(User $user, string $type, ?Location $location = null, string $channel = 'in_app'): bool
    {
        // Try to find location-specific preference first
        if ($location) {
            $preference = static::where('user_id', $user->id)
                ->where('location_id', $location->id)
                ->where('notification_type', $type)
                ->first();

            if ($preference) {
                return $channel === 'email' ? $preference->email_enabled : $preference->in_app_enabled;
            }
        }

        // Fall back to global preference
        $preference = static::where('user_id', $user->id)
            ->whereNull('location_id')
            ->where('notification_type', $type)
            ->first();

        if ($preference) {
            return $channel === 'email' ? $preference->email_enabled : $preference->in_app_enabled;
        }

        // Default to enabled if no preference set
        return true;
    }
}
