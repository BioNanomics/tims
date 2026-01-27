<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

class Location extends Model
{
    use HasFactory, SoftDeletes;

    /**
     * Role constants for location membership.
     */
    public const ROLE_ADMIN = 'admin';
    public const ROLE_INVENTORY_MANAGER = 'inventory_manager';
    public const ROLE_MEMBER = 'member';

    /**
     * Role hierarchy levels for permission checking.
     * Higher numbers indicate more permissions.
     */
    public const ROLE_LEVEL_ADMIN = 3;
    public const ROLE_LEVEL_INVENTORY_MANAGER = 2;
    public const ROLE_LEVEL_MEMBER = 1;

    protected $fillable = [
        'name',
        'description',
        'contact_email',
        'contact_phone',
        'settings',
        'storage_location_mode',
        'require_transfer_approval',
        'allow_negative_trust_balance',
    ];

    protected function casts(): array
    {
        return [
            'settings' => 'array',
            'require_transfer_approval' => 'boolean',
            'allow_negative_trust_balance' => 'boolean',
        ];
    }

    /**
     * Validation rules for locations.
     */
    public static function validationRules(): array
    {
        return [
            'name' => 'required|string|max:255',
            'description' => 'nullable|string|max:1000',
            'contact_email' => [
                'nullable',
                'email:rfc',
                'max:255',
                // Ensure email has a valid TLD (at least 2 characters after the last dot)
                'regex:/^[a-zA-Z0-9._%+-]+@[a-zA-Z0-9.-]+\.[a-zA-Z]{2,}$/',
            ],
            'contact_phone' => [
                'nullable',
                'string',
                'max:255',
                // Require at least 10 digits (standard phone number length)
                // Optional country code with + prefix, accepts formats like:
                // (555) 123-4567, 555-123-4567, +1-555-123-4567, 5551234567, 555.123.4567
                function ($attribute, $value, $fail) {
                    if ($value === null || $value === '') {
                        return; // nullable is handled separately
                    }
                    // Remove all non-digit characters except the leading +
                    $digitsOnly = preg_replace('/[^0-9]/', '', $value);
                    if (strlen($digitsOnly) < 10) {
                        $fail('The ' . str_replace('_', ' ', $attribute) . ' must contain at least 10 digits.');
                    }
                    if (strlen($digitsOnly) > 15) {
                        $fail('The ' . str_replace('_', ' ', $attribute) . ' must not exceed 15 digits.');
                    }
                    // Validate format: only allow digits, spaces, dashes, dots, parentheses, and optional leading +
                    if (!preg_match('/^[\+]?[0-9()\-\s\.]+$/', $value)) {
                        $fail('The ' . str_replace('_', ' ', $attribute) . ' format is invalid.');
                    }
                },
            ],
            'require_transfer_approval' => 'boolean',
        ];
    }

    /**
     * Get all users associated with this location.
     */
    public function users(): BelongsToMany
    {
        return $this->belongsToMany(User::class)
            ->withPivot('role', 'suspended_at', 'suspended_by', 'is_favorite')
            ->withTimestamps();
    }

    /**
     * Get active (non-suspended) users.
     */
    public function activeUsers(): BelongsToMany
    {
        return $this->users()->wherePivotNull('suspended_at');
    }

    /**
     * Get suspended users.
     */
    public function suspendedUsers(): BelongsToMany
    {
        return $this->users()->wherePivotNotNull('suspended_at');
    }

    /**
     * Get join tokens for this location.
     */
    public function joinTokens(): HasMany
    {
        return $this->hasMany(LocationJoinToken::class);
    }

    /**
     * Get trust relationship invitation tokens for this location.
     */
    public function trustInvitationTokens(): HasMany
    {
        return $this->hasMany(TrustRelationshipInvitationToken::class);
    }

    /**
     * Get pending joins (invitations and join link requests) for this location.
     */
    public function pendingJoins(): HasMany
    {
        return $this->hasMany(LocationPendingJoin::class);
    }

    /**
     * Alias for backward compatibility.
     */
    public function memberInvitations(): HasMany
    {
        return $this->pendingJoins();
    }

    /**
     * Get member audit logs for this location.
     */
    public function memberAuditLogs(): HasMany
    {
        return $this->hasMany(LocationMemberAuditLog::class);
    }



    /**
     * Get the admins of this location.
     */
    public function admins(): BelongsToMany
    {
        return $this->users()->wherePivot('role', 'admin');
    }

    /**
     * Get the inventory managers of this location.
     */
    public function inventoryManagers(): BelongsToMany
    {
        return $this->users()->wherePivot('role', 'inventory_manager');
    }

    /**
     * Get the members of this location.
     */
    public function members(): BelongsToMany
    {
        return $this->users()->wherePivot('role', 'member');
    }

    /**
     * Get access requests for this location.
     */
    public function accessRequests(): HasMany
    {
        return $this->hasMany(AccessRequest::class);
    }

    /**
     * Get trust relationships where this location is the requester.
     */
    public function outgoingTrustRequests(): HasMany
    {
        return $this->hasMany(TrustRelationship::class, 'requester_location_id');
    }

    /**
     * Get trust relationships where this location is the requested.
     */
    public function incomingTrustRequests(): HasMany
    {
        return $this->hasMany(TrustRelationship::class, 'requested_location_id');
    }

    /**
     * Get trust accounts where this location is the owner.
     */
    public function trustAccounts(): HasMany
    {
        return $this->hasMany(TrustAccount::class, 'location_id');
    }

    /**
     * Get trust accounts where this location is trusted by others.
     */
    public function trustedByAccounts(): HasMany
    {
        return $this->hasMany(TrustAccount::class, 'trusted_location_id');
    }

    /**
     * Get all categories for this location.
     */
    public function categories(): HasMany
    {
        return $this->hasMany(Category::class)->orderBy('sort_order');
    }

    /**
     * Get root categories (categories with no parent).
     */
    public function rootCategories(): HasMany
    {
        return $this->categories()->whereNull('parent_id');
    }

    /**
     * Get all local vendors for this location.
     */
    public function vendors(): HasMany
    {
        return $this->hasMany(Vendor::class);
    }

    /**
     * Get vendor notes for this location.
     */
    public function vendorNotes(): HasMany
    {
        return $this->hasMany(LocationVendorNote::class);
    }

    /**
     * Get vendor contacts for this location.
     */
    public function vendorContacts(): HasMany
    {
        return $this->hasMany(VendorContact::class);
    }

    /**
     * Get contacts for this location.
     */
    public function contacts(): HasMany
    {
        return $this->hasMany(LocationContact::class);
    }

    /**
     * Get all items for this location.
     */
    public function items(): HasMany
    {
        return $this->hasMany(Item::class);
    }

    /**
     * Get all storage locations for this location.
     */
    public function storageLocations(): HasMany
    {
        return $this->hasMany(StorageLocation::class);
    }

    /**
     * Get root storage locations (no parent).
     */
    public function rootStorageLocations(): HasMany
    {
        return $this->storageLocations()->whereNull('parent_id')->orderBy('sort_order')->orderBy('name');
    }

    /**
     * Get transfers where this location is the source.
     */
    public function outgoingTransfers(): HasMany
    {
        return $this->hasMany(Transfer::class, 'source_location_id');
    }

    /**
     * Get transfers where this location is the destination.
     */
    public function incomingTransfers(): HasMany
    {
        return $this->hasMany(Transfer::class, 'destination_location_id');
    }

    /**
     * Get the shopping list items for this location.
     */
    public function shoppingListItems(): HasMany
    {
        return $this->hasMany(ShoppingListItem::class);
    }

    /**
     * Get the purchase orders for this location.
     */
    public function purchaseOrders(): HasMany
    {
        return $this->hasMany(PurchaseOrder::class);
    }

    /**
     * Add a user to this location with a specific role.
     */
    public function addUser(User $user, string $role = 'member'): void
    {
        $this->users()->attach($user->id, ['role' => $role]);
        $this->clearUserMembershipCache($user);
    }

    /**
     * Remove a user from this location.
     */
    public function removeUser(User $user): void
    {
        $this->users()->detach($user->id);
        $this->clearUserMembershipCache($user);
    }

    /**
     * Update a user's role in this location.
     */
    public function updateUserRole(User $user, string $role): void
    {
        $this->users()->updateExistingPivot($user->id, ['role' => $role]);
        $this->clearUserMembershipCache($user);
    }

    /**
     * Cache for user membership data to avoid repeated queries.
     * @var array<string, object|null>
     */
    private static array $membershipCache = [];

    /**
     * Get a user's membership data (pivot) with caching.
     * This avoids multiple database queries when checking hasUser, getUserRole, isUserSuspended.
     *
     * @return object|null The pivot data with role, suspended_at, etc.
     */
    public function getUserMembership(User $user): ?object
    {
        $cacheKey = "{$this->id}:{$user->id}";

        if (!array_key_exists($cacheKey, self::$membershipCache)) {
            $pivot = $this->users()->where('user_id', $user->id)->first();
            self::$membershipCache[$cacheKey] = $pivot?->pivot;
        }

        return self::$membershipCache[$cacheKey];
    }

    /**
     * Clear the membership cache (useful for testing or after role changes).
     */
    public static function clearMembershipCache(): void
    {
        self::$membershipCache = [];
    }

    /**
     * Clear a specific user's membership cache entry.
     */
    public function clearUserMembershipCache(User $user): void
    {
        $cacheKey = "{$this->id}:{$user->id}";
        unset(self::$membershipCache[$cacheKey]);
    }

    /**
     * Check if a user belongs to this location.
     */
    public function hasUser(User $user): bool
    {
        return $this->getUserMembership($user) !== null;
    }

    /**
     * Get a user's role in this location.
     */
    public function getUserRole(User $user): ?string
    {
        return $this->getUserMembership($user)?->role;
    }

    /**
     * Check if a user has at least the specified role level.
     */
    public function userHasRole(User $user, string $minimumRole): bool
    {
        $userRole = $this->getUserRole($user);
        if (!$userRole) {
            return false;
        }

        $hierarchy = self::getRoleHierarchy();
        return ($hierarchy[$userRole] ?? 0) >= ($hierarchy[$minimumRole] ?? 0);
    }

    /**
     * Check if a user is suspended at this location.
     */
    public function isUserSuspended(User $user): bool
    {
        return $this->getUserMembership($user)?->suspended_at !== null;
    }

    /**
     * Suspend a user's access to this location.
     */
    public function suspendUser(User $user, User $suspendedBy): void
    {
        $this->users()->updateExistingPivot($user->id, [
            'suspended_at' => now(),
            'suspended_by' => $suspendedBy->id,
        ]);
        $this->clearUserMembershipCache($user);
    }

    /**
     * Unsuspend a user's access to this location.
     */
    public function unsuspendUser(User $user): void
    {
        $this->users()->updateExistingPivot($user->id, [
            'suspended_at' => null,
            'suspended_by' => null,
        ]);
        $this->clearUserMembershipCache($user);
    }

    /**
     * Get the available roles (for dropdowns).
     */
    public static function getAvailableRoles(): array
    {
        return [
            self::ROLE_ADMIN => 'Admin',
            self::ROLE_INVENTORY_MANAGER => 'Inventory Manager',
            self::ROLE_MEMBER => 'Member',
        ];
    }

    /**
     * Get the role hierarchy for permission checking.
     */
    public static function getRoleHierarchy(): array
    {
        return [
            self::ROLE_ADMIN => self::ROLE_LEVEL_ADMIN,
            self::ROLE_INVENTORY_MANAGER => self::ROLE_LEVEL_INVENTORY_MANAGER,
            self::ROLE_MEMBER => self::ROLE_LEVEL_MEMBER,
        ];
    }
}
