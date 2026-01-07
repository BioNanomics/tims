<?php

namespace App\Models;

use Illuminate\Contracts\Auth\MustVerifyEmail;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;

class User extends Authenticatable implements MustVerifyEmail
{
    /** @use HasFactory<\Database\Factories\UserFactory> */
    use HasFactory, Notifiable, SoftDeletes;

    /**
     * The attributes that are mass assignable.
     *
     * @var list<string>
     */
    protected $fillable = [
        'name',
        'email',
        'password',
        'avatar',
        'settings',
    ];

    /**
     * The attributes that should be hidden for serialization.
     *
     * @var list<string>
     */
    protected $hidden = [
        'password',
        'remember_token',
    ];

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
            'settings' => 'array',
            'is_admin' => 'boolean',
        ];
    }

    /**
     * Check if the user is a global system admin.
     */
    public function isAdmin(): bool
    {
        return $this->is_admin === true;
    }

    /**
     * Get the user's avatar URL.
     */
    public function getAvatarUrlAttribute(): string
    {
        if ($this->avatar) {
            return asset('storage/' . $this->avatar);
        }

        // Default to Gravatar
        $hash = md5(strtolower(trim($this->email)));
        return "https://www.gravatar.com/avatar/{$hash}?d=mp&s=200";
    }

    /**
     * Get all locations this user belongs to.
     */
    public function locations(): BelongsToMany
    {
        return $this->belongsToMany(Location::class)
            ->withPivot('role', 'suspended_at')
            ->withTimestamps();
    }

    /**
     * Get locations where this user is an admin.
     */
    public function adminLocations(): BelongsToMany
    {
        return $this->locations()->wherePivot('role', 'admin');
    }

    /**
     * Get access requests made by this user.
     */
    public function accessRequests(): HasMany
    {
        return $this->hasMany(AccessRequest::class);
    }

    /**
     * Get notification preferences for this user.
     */
    public function notificationPreferences(): HasMany
    {
        return $this->hasMany(NotificationPreference::class);
    }

    /**
     * Get the user's role at a specific location.
     */
    public function getRoleAt(Location $location): ?string
    {
        $pivot = $this->locations()->where('location_id', $location->id)->first();
        return $pivot?->pivot?->role;
    }

    /**
     * Check if user has at least the specified role at a location.
     */
    public function hasRoleAt(Location $location, string $minimumRole): bool
    {
        return $location->userHasRole($this, $minimumRole);
    }
}
