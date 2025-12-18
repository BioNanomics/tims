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

    protected $fillable = [
        'name',
        'description',
        'contact_email',
        'contact_phone',
        'balance',
        'charge_for_transfers',
        'is_supplier',
        'settings',
        'storage_location_mode',
        'require_transfer_approval',
        'allow_negative_trust_balance',
    ];

    protected function casts(): array
    {
        return [
            'balance' => 'decimal:2',
            'charge_for_transfers' => 'boolean',
            'is_supplier' => 'boolean',
            'settings' => 'array',
            'require_transfer_approval' => 'boolean',
            'allow_negative_trust_balance' => 'boolean',
        ];
    }

    /**
     * Get all users associated with this location.
     */
    public function users(): BelongsToMany
    {
        return $this->belongsToMany(User::class)
            ->withPivot('role', 'suspended_at', 'suspended_by')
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
     * Get the owner of this location.
     */
    public function owner(): BelongsToMany
    {
        return $this->users()->wherePivot('role', 'owner');
    }

    /**
     * Get the co-owners of this location.
     */
    public function coOwners(): BelongsToMany
    {
        return $this->users()->wherePivot('role', 'co_owner');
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
     * Add a user to this location with a specific role.
     */
    public function addUser(User $user, string $role = 'member'): void
    {
        $this->users()->attach($user->id, ['role' => $role]);
    }

    /**
     * Remove a user from this location.
     */
    public function removeUser(User $user): void
    {
        $this->users()->detach($user->id);
    }

    /**
     * Update a user's role in this location.
     */
    public function updateUserRole(User $user, string $role): void
    {
        $this->users()->updateExistingPivot($user->id, ['role' => $role]);
    }

    /**
     * Check if a user belongs to this location.
     */
    public function hasUser(User $user): bool
    {
        return $this->users()->where('user_id', $user->id)->exists();
    }

    /**
     * Get a user's role in this location.
     */
    public function getUserRole(User $user): ?string
    {
        $pivot = $this->users()->where('user_id', $user->id)->first();
        return $pivot?->pivot?->role;
    }

    /**
     * Check if a user has at least the specified role level.
     */
    public function userHasRole(User $user, string $minimumRole): bool
    {
        $roleHierarchy = [
            'owner' => 5,
            'co_owner' => 4,
            'admin' => 3,
            'inventory_manager' => 2,
            'member' => 1,
        ];

        $userRole = $this->getUserRole($user);
        if (!$userRole) {
            return false;
        }

        return ($roleHierarchy[$userRole] ?? 0) >= ($roleHierarchy[$minimumRole] ?? 0);
    }

    /**
     * Check if a user is suspended at this location.
     */
    public function isUserSuspended(User $user): bool
    {
        $pivot = $this->users()->where('user_id', $user->id)->first();
        return $pivot?->pivot?->suspended_at !== null;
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
    }

    /**
     * Get the available roles (for dropdowns).
     */
    public static function getAvailableRoles(): array
    {
        return [
            'owner' => 'Owner',
            'co_owner' => 'Co-Owner',
            'admin' => 'Admin',
            'inventory_manager' => 'Inventory Manager',
            'member' => 'Member',
        ];
    }

    /**
     * Get the role hierarchy for permission checking.
     */
    public static function getRoleHierarchy(): array
    {
        return [
            'owner' => 5,
            'co_owner' => 4,
            'admin' => 3,
            'inventory_manager' => 2,
            'member' => 1,
        ];
    }
}
