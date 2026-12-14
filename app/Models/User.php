<?php

namespace App\Models;

use Illuminate\Contracts\Auth\MustVerifyEmail;
use Illuminate\Database\Eloquent\Casts\Attribute;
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
     * Normalize the email to lowercase whenever it is set.
     */
    protected function email(): Attribute
    {
        return Attribute::make(
            set: fn (string $value) => strtolower($value),
        );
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
            ->withPivot('role', 'suspended_at', 'is_favorite')
            ->withTimestamps();
    }

    /**
     * Locations where this user is a member and not suspended.
     *
     * Use this, not locations(), whenever membership decides what the user may see or do:
     * a suspended member keeps their location_user row but must not get access through it.
     */
    public function activeLocations(): BelongsToMany
    {
        return $this->locations()->wherePivotNull('suspended_at');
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
     * Get purchase orders this user is subscribed to.
     */
    public function subscribedPurchaseOrders(): BelongsToMany
    {
        return $this->belongsToMany(PurchaseOrder::class, 'purchase_order_subscriptions')
            ->withTimestamps();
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

    /**
     * Get notification types that the user is eligible to receive based on their roles.
     *
     * @return array<string> Array of notification type keys
     */
    public function getEligibleNotificationTypes(): array
    {
        $eligibleTypes = [];

        // Load user's locations with roles
        $locations = $this->locations()->wherePivotNull('suspended_at')->get();

        // Check if user has inventory_manager+ role at any location
        $hasInventoryManagerRole = $locations->contains(function ($location) {
            $role = $location->pivot->role;
            return in_array($role, ['inventory_manager', 'admin']);
        });

        // Check if user has admin role at any location
        $hasAdminRole = $locations->contains(function ($location) {
            return $location->pivot->role === 'admin';
        });

        // Low stock alerts (immediate) - requires inventory_manager+ role
        if ($hasInventoryManagerRole) {
            $eligibleTypes[] = 'low_stock_immediate';
        }

        // Low stock summary (weekly) - requires inventory_manager+ role
        if ($hasInventoryManagerRole) {
            $eligibleTypes[] = 'low_stock_summary';
        }

        // Shopping list notifications - requires inventory_manager+ role
        if ($hasInventoryManagerRole) {
            $eligibleTypes[] = 'shopping_list_summary';
            $eligibleTypes[] = 'shopping_list_urgent';
        }

        // Transfer requests - requires inventory_manager+ role
        if ($hasInventoryManagerRole) {
            $eligibleTypes[] = 'transfer_request';
        }

        // Transfer approved - requires inventory_manager+ role
        if ($hasInventoryManagerRole) {
            $eligibleTypes[] = 'transfer_approved';
        }

        // Transfer rejected - requires inventory_manager+ role
        if ($hasInventoryManagerRole) {
            $eligibleTypes[] = 'transfer_rejected';
        }

        // Checkout overdue - all users can receive notifications about their own overdue checkouts
        // Inventory managers and admins also receive notifications about all overdue checkouts in their locations
        $eligibleTypes[] = 'checkout_overdue';

        // Shopping list item ordered - all members can receive notifications about their shopping list items
        if ($locations->isNotEmpty()) {
            $eligibleTypes[] = 'shopping_list_item_ordered';
        }

        // Purchase order items received - all members can receive notifications for subscribed purchase orders
        if ($locations->isNotEmpty()) {
            $eligibleTypes[] = 'purchase_order_items_received';
        }

        // Access requests - requires admin role
        if ($hasAdminRole) {
            $eligibleTypes[] = 'access_request';
        }

        // Trust relationship requests - requires admin role
        if ($hasAdminRole) {
            $eligibleTypes[] = 'trust_request';
        }

        // Trust balance adjustments - requires inventory_manager+ role
        if ($hasInventoryManagerRole) {
            $eligibleTypes[] = 'trust_balance_adjustment';
        }

        // Global vendor approval - requires global admin
        if ($this->isAdmin()) {
            $eligibleTypes[] = 'global_vendor_approval';
        }

        return $eligibleTypes;
    }

    /**
     * Get notification types that the user is eligible to receive at a specific location.
     *
     * @param int $locationId
     * @return array<string> Array of notification type keys
     */
    public function getEligibleNotificationTypesForLocation(int $locationId): array
    {
        $eligibleTypes = [];

        // Get the user's role at this specific location
        $location = $this->locations()
            ->wherePivotNull('suspended_at')
            ->where('locations.id', $locationId)
            ->first();

        // If user doesn't belong to this location, return empty array
        if (!$location) {
            return [];
        }

        $role = $location->pivot->role;

        // Check if user has inventory_manager+ role at this location
        $hasInventoryManagerRole = in_array($role, ['inventory_manager', 'admin']);

        // Check if user has admin role at this location
        $hasAdminRole = $role === 'admin';

        // Low stock alerts (immediate) - requires inventory_manager+ role
        if ($hasInventoryManagerRole) {
            $eligibleTypes[] = 'low_stock_immediate';
        }

        // Low stock summary (weekly) - requires inventory_manager+ role
        if ($hasInventoryManagerRole) {
            $eligibleTypes[] = 'low_stock_summary';
        }

        // Shopping list notifications - requires inventory_manager+ role
        if ($hasInventoryManagerRole) {
            $eligibleTypes[] = 'shopping_list_summary';
            $eligibleTypes[] = 'shopping_list_urgent';
        }

        // Transfer requests - requires inventory_manager+ role
        if ($hasInventoryManagerRole) {
            $eligibleTypes[] = 'transfer_request';
        }

        // Transfer approved - requires inventory_manager+ role
        if ($hasInventoryManagerRole) {
            $eligibleTypes[] = 'transfer_approved';
        }

        // Transfer rejected - requires inventory_manager+ role
        if ($hasInventoryManagerRole) {
            $eligibleTypes[] = 'transfer_rejected';
        }

        // Checkout overdue - all users can receive notifications about their own overdue checkouts
        $eligibleTypes[] = 'checkout_overdue';

        // Shopping list item ordered - all members can receive notifications about their shopping list items
        $eligibleTypes[] = 'shopping_list_item_ordered';

        // Purchase order items received - all members can receive notifications for subscribed purchase orders
        $eligibleTypes[] = 'purchase_order_items_received';

        // Access requests - requires admin role
        if ($hasAdminRole) {
            $eligibleTypes[] = 'access_request';
        }

        // Trust relationship requests - requires admin role
        if ($hasAdminRole) {
            $eligibleTypes[] = 'trust_request';
        }

        // Trust balance adjustments - requires inventory_manager+ role
        if ($hasInventoryManagerRole) {
            $eligibleTypes[] = 'trust_balance_adjustment';
        }

        // Global vendor approval - requires global admin (not location-specific)
        // This should NOT be included in location-specific preferences
        // as it's a global permission, not tied to any specific location

        return $eligibleTypes;
    }

    /**
     * Check if user is eligible to receive a specific notification type.
     *
     * @param string $notificationType
     * @return bool
     */
    public function canReceiveNotificationType(string $notificationType): bool
    {
        return in_array($notificationType, $this->getEligibleNotificationTypes());
    }
}
