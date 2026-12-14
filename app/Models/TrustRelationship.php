<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

class TrustRelationship extends Model
{
    use HasFactory;

    /**
     * The attributes that are mass assignable.
     *
     * Note: 'balance' is intentionally excluded from $fillable to prevent mass assignment
     * of financial data. Balance should only be modified through the credit() and debit() methods
     * which provide proper auditing and transaction safety.
     */
    protected $fillable = [
        'requester_location_id',
        'requested_location_id',
        'invitation_token_id',
        'status',
        'requested_at',
        'responded_at',
        'revoked_at',
        'revoked_by_location_id',
        'requester_charge_setting',
        'requested_charge_setting',
        'requester_auto_approve_incoming',
        'requested_auto_approve_incoming',
        'requester_allow_inventory_browsing',
        'requested_allow_inventory_browsing',
        'notes',
        'emergency_override',
    ];

    protected function casts(): array
    {
        return [
            'requested_at' => 'datetime',
            'responded_at' => 'datetime',
            'revoked_at' => 'datetime',
            'balance' => 'decimal:2',
            'emergency_override' => 'boolean',
            'requester_auto_approve_incoming' => 'boolean',
            'requested_auto_approve_incoming' => 'boolean',
            'requester_allow_inventory_browsing' => 'boolean',
            'requested_allow_inventory_browsing' => 'boolean',
        ];
    }

    // Relationships
    public function requesterLocation(): BelongsTo
    {
        return $this->belongsTo(Location::class, 'requester_location_id');
    }

    public function requestedLocation(): BelongsTo
    {
        return $this->belongsTo(Location::class, 'requested_location_id');
    }

    public function revokedByLocation(): BelongsTo
    {
        return $this->belongsTo(Location::class, 'revoked_by_location_id');
    }

    public function invitationToken(): BelongsTo
    {
        return $this->belongsTo(TrustRelationshipInvitationToken::class, 'invitation_token_id');
    }

    public function transactions(): HasMany
    {
        return $this->hasMany(TrustRelationshipTransaction::class);
    }

    public function balanceAdjustmentRequests(): HasMany
    {
        return $this->hasMany(TrustBalanceAdjustmentRequest::class);
    }

    // Scopes
    public function scopePending(Builder $query): Builder
    {
        return $query->where('status', 'pending');
    }

    public function scopeApproved(Builder $query): Builder
    {
        return $query->where('status', 'approved');
    }

    public function scopeActive(Builder $query): Builder
    {
        return $query->where('status', 'approved')->whereNull('revoked_at');
    }

    public function scopeBetweenLocations(Builder $query, $locationA, $locationB): Builder
    {
        $locationAId = $locationA instanceof Location ? $locationA->id : $locationA;
        $locationBId = $locationB instanceof Location ? $locationB->id : $locationB;

        return $query->where(function ($q) use ($locationAId, $locationBId) {
            $q->where(function ($inner) use ($locationAId, $locationBId) {
                $inner->where('requester_location_id', $locationAId)
                      ->where('requested_location_id', $locationBId);
            })->orWhere(function ($inner) use ($locationAId, $locationBId) {
                $inner->where('requester_location_id', $locationBId)
                      ->where('requested_location_id', $locationAId);
            });
        });
    }

    /**
     * Get location IDs whose inventory can be browsed by the given user location IDs.
     *
     * @param \Illuminate\Support\Collection|array $userLocationIds
     */
    public static function locationIdsBrowsableBy($userLocationIds): \Illuminate\Support\Collection
    {
        $fromRequester = static::active()
            ->whereIn('requester_location_id', $userLocationIds)
            ->where('requested_allow_inventory_browsing', true)
            ->pluck('requested_location_id');

        $fromRequested = static::active()
            ->whereIn('requested_location_id', $userLocationIds)
            ->where('requester_allow_inventory_browsing', true)
            ->pluck('requester_location_id');

        return $fromRequester->merge($fromRequested)->unique();
    }

    // Methods
    /**
     * Whether this is a location's required relationship with The REFINERY hub.
     * Only global admins may revoke one.
     */
    public function isRefineryRelationship(): bool
    {
        $refineryId = Location::refineryId();

        return $refineryId !== null
            && ($this->requester_location_id === $refineryId || $this->requested_location_id === $refineryId);
    }

    /**
     * Approve the trust relationship with optional settings from the approver.
     *
     * @param array $approverSettings Optional settings: charge_setting, allow_inventory_browsing
     */
    public function approve(array $approverSettings = []): void
    {
        $updateData = [
            'status' => 'approved',
            'responded_at' => now(),
        ];

        // The approver is the "requested" location, so apply settings to requested_* fields
        if (isset($approverSettings['charge_setting'])) {
            $updateData['requested_charge_setting'] = $approverSettings['charge_setting'];
        }
        if (isset($approverSettings['allow_inventory_browsing'])) {
            $updateData['requested_allow_inventory_browsing'] = $approverSettings['allow_inventory_browsing'];
        }

        $this->update($updateData);
    }

    public function reject(): void
    {
        $this->update([
            'status' => 'rejected',
            'responded_at' => now(),
        ]);
    }

    public function revoke(Location $revokedBy): void
    {
        $this->update([
            'status' => 'revoked',
            'revoked_at' => now(),
            'revoked_by_location_id' => $revokedBy->id,
        ]);
    }

    /**
     * Get the balance from a specific location's perspective.
     * Positive = location has credit, Negative = location owes
     */
    public function getBalanceForLocation(int $locationId): float
    {
        return $this->balanceSignForLocation($locationId) * (float) $this->balance;
    }

    /**
     * Balances (the relationship's and each transaction's balance_after) are stored from
     * the requester's side. Multiply by this to read them from the given location's side.
     *
     * @return int 1 for the requester, -1 for the requested location
     */
    public function balanceSignForLocation(int $locationId): int
    {
        if ($locationId === $this->requester_location_id) {
            return 1;
        } elseif ($locationId === $this->requested_location_id) {
            return -1;
        }

        throw new \InvalidArgumentException('Location is not part of this trust relationship');
    }

    /**
     * Lock this relationship's row for the rest of the transaction and reload it, so
     * balance checks use the current balance rather than the one loaded earlier.
     * Must be called inside a DB transaction.
     */
    private function lockAndRefresh(): void
    {
        $locked = static::whereKey($this->getKey())->lockForUpdate()->firstOrFail();
        $this->setRawAttributes($locked->getAttributes(), true);
    }

    /**
     * Credit the balance (add funds).
     *
     * @param float $amount Amount to credit
     * @param User $performedBy User performing the action
     * @param Location $performedByLocation Location initiating the credit
     * @param string $description Required description for audit trail
     * @param Transfer|null $transfer Optional transfer if this is a transfer charge
     * @return TrustRelationshipTransaction
     */
    public function credit(
        float $amount,
        User $performedBy,
        Location $performedByLocation,
        string $description,
        ?Transfer $transfer = null
    ): TrustRelationshipTransaction {
        return DB::transaction(function () use ($amount, $performedBy, $performedByLocation, $description, $transfer) {
            $this->lockAndRefresh();

            // Determine the adjustment based on which location is performing the credit
            if ($performedByLocation->id === $this->requester_location_id) {
                // Requester is adding credit, increase balance
                $adjustment = $amount;
            } elseif ($performedByLocation->id === $this->requested_location_id) {
                // Requested is adding credit (from their perspective), decrease balance
                $adjustment = -$amount;
            } else {
                throw new \InvalidArgumentException('Location is not part of this trust relationship');
            }

            $this->increment('balance', $adjustment);
            $this->refresh();

            return $this->transactions()->create([
                'amount' => $amount,
                'type' => $transfer ? 'transfer_charge' : 'credit',
                'balance_after' => $this->balance,
                'description' => $description,
                'transfer_id' => $transfer?->id,
                'performed_by_user_id' => $performedBy->id,
                'performed_by_location_id' => $performedByLocation->id,
            ]);
        });
    }

    /**
     * Debit the balance (remove funds).
     *
     * @param float $amount Amount to debit
     * @param User $performedBy User performing the action
     * @param Location $performedByLocation Location initiating the debit
     * @param string $description Required description for audit trail
     * @return TrustRelationshipTransaction
     * @throws \Exception If location doesn't allow negative balance and debit would cause it
     */
    public function debit(
        float $amount,
        User $performedBy,
        Location $performedByLocation,
        string $description
    ): TrustRelationshipTransaction {
        return DB::transaction(function () use ($amount, $performedBy, $performedByLocation, $description) {
            $this->lockAndRefresh();

            // Determine the adjustment based on which location is performing the debit
            if ($performedByLocation->id === $this->requester_location_id) {
                // Requester is removing funds, decrease balance
                $adjustment = -$amount;
                $newBalance = $this->balance + $adjustment;

                // Check if requester allows negative balance
                if (!$performedByLocation->allow_negative_trust_balance && $newBalance < 0) {
                    throw new \Exception('This operation would result in a negative balance, which is not allowed by your location settings.');
                }
            } elseif ($performedByLocation->id === $this->requested_location_id) {
                // Requested is removing funds (from their perspective), increase balance
                $adjustment = $amount;
                $newBalance = $this->balance + $adjustment;

                // Check from requested's perspective (negative balance for them means positive for requester)
                $requestedPerspectiveBalance = -$newBalance;
                if (!$performedByLocation->allow_negative_trust_balance && $requestedPerspectiveBalance < 0) {
                    throw new \Exception('This operation would result in a negative balance, which is not allowed by your location settings.');
                }
            } else {
                throw new \InvalidArgumentException('Location is not part of this trust relationship');
            }

            $this->increment('balance', $adjustment);
            $this->refresh();

            return $this->transactions()->create([
                'amount' => $amount,
                'type' => 'debit',
                'balance_after' => $this->balance,
                'description' => $description,
                'performed_by_user_id' => $performedBy->id,
                'performed_by_location_id' => $performedByLocation->id,
            ]);
        });
    }

    /**
     * Get the charge setting for when a specific location sends items.
     */
    public function getChargeSettingForSender(int $senderLocationId): string
    {
        if ($senderLocationId === $this->requester_location_id) {
            return $this->requester_charge_setting;
        } elseif ($senderLocationId === $this->requested_location_id) {
            return $this->requested_charge_setting;
        }

        throw new \InvalidArgumentException('Location is not part of this trust relationship');
    }

    /**
     * Check if this relationship is active (approved and not revoked).
     */
    public function isActive(): bool
    {
        return $this->status === 'approved' && $this->revoked_at === null;
    }

    /**
     * Check if this relationship is pending approval.
     */
    public function isPending(): bool
    {
        return $this->status === 'pending';
    }

    /**
     * Check if this relationship has been approved.
     */
    public function isApproved(): bool
    {
        return $this->status === 'approved';
    }

    /**
     * Check if this relationship has been rejected.
     */
    public function isRejected(): bool
    {
        return $this->status === 'rejected';
    }

    /**
     * Check if this relationship has been revoked.
     */
    public function isRevoked(): bool
    {
        return $this->revoked_at !== null;
    }

    /**
     * Check if a location has granted inventory browsing to their partner.
     */
    public function allowsInventoryBrowsingBy(int $viewerLocationId): bool
    {
        if ($viewerLocationId === $this->requester_location_id) {
            // Viewer is the requester, check if requested has granted access
            return $this->requested_allow_inventory_browsing;
        } elseif ($viewerLocationId === $this->requested_location_id) {
            // Viewer is the requested, check if requester has granted access
            return $this->requester_allow_inventory_browsing;
        }
        return false;
    }

    /**
     * Get the value of allow_inventory_browsing for a specific location (grantor's setting).
     */
    public function getAllowInventoryBrowsingForLocation(int $locationId): bool
    {
        if ($locationId === $this->requester_location_id) {
            return $this->requester_allow_inventory_browsing;
        } elseif ($locationId === $this->requested_location_id) {
            return $this->requested_allow_inventory_browsing;
        }
        return false;
    }

    /**
     * Log an audit entry for this trust relationship.
     * Used for non-financial changes like lifecycle events and settings updates.
     *
     * @param User $performedBy User performing the action
     * @param Location $performedByLocation Location initiating the action
     * @param string $description Description of the audit event
     * @return TrustRelationshipTransaction
     */
    public function logAudit(
        User $performedBy,
        Location $performedByLocation,
        string $description
    ): TrustRelationshipTransaction {
        return $this->transactions()->create([
            'amount' => 0,
            'type' => 'audit',
            'balance_after' => $this->balance ?? 0, // Use 0 if balance is null (pending relationships)
            'description' => $description,
            'performed_by_user_id' => $performedBy->id,
            'performed_by_location_id' => $performedByLocation->id,
        ]);
    }

    /**
     * Generate a detailed change summary for trust relationship settings updates.
     * Compares old and new values and returns a formatted string.
     *
     * @param array $oldValues Old values before update
     * @param array $newValues New values after update
     * @param int $locationId The location making the changes (to determine which fields to check)
     * @return string Formatted change summary
     */
    public static function generateSettingsChangeNotes(array $oldValues, array $newValues, int $locationId): string
    {
        $changes = [];

        // Determine if this location is the requester or requested
        $isRequester = $locationId === ($oldValues['requester_location_id'] ?? null);

        // Track charge setting changes
        $chargeSettingField = $isRequester ? 'requester_charge_setting' : 'requested_charge_setting';
        if (isset($oldValues[$chargeSettingField]) && isset($newValues[$chargeSettingField]) &&
            $oldValues[$chargeSettingField] !== $newValues[$chargeSettingField]) {
            $oldDisplay = ucfirst($oldValues[$chargeSettingField]);
            $newDisplay = ucfirst($newValues[$chargeSettingField]);
            $changes[] = "Charge Setting: '{$oldDisplay}' → '{$newDisplay}'";
        }

        // Track auto-approve incoming changes
        $autoApproveField = $isRequester ? 'requester_auto_approve_incoming' : 'requested_auto_approve_incoming';
        if (isset($oldValues[$autoApproveField]) && isset($newValues[$autoApproveField]) &&
            $oldValues[$autoApproveField] !== $newValues[$autoApproveField]) {
            $oldDisplay = $oldValues[$autoApproveField] ? 'Yes' : 'No';
            $newDisplay = $newValues[$autoApproveField] ? 'Yes' : 'No';
            $changes[] = "Auto-Approve Incoming Transfers: {$oldDisplay} → {$newDisplay}";
        }

        // Track allow inventory browsing changes
        $allowBrowsingField = $isRequester ? 'requester_allow_inventory_browsing' : 'requested_allow_inventory_browsing';
        if (isset($oldValues[$allowBrowsingField]) && isset($newValues[$allowBrowsingField]) &&
            $oldValues[$allowBrowsingField] !== $newValues[$allowBrowsingField]) {
            $oldDisplay = $oldValues[$allowBrowsingField] ? 'Yes' : 'No';
            $newDisplay = $newValues[$allowBrowsingField] ? 'Yes' : 'No';
            $changes[] = "Allow Inventory Browsing: {$oldDisplay} → {$newDisplay}";
        }

        // Track emergency override changes (shared field)
        if (isset($oldValues['emergency_override']) && isset($newValues['emergency_override']) &&
            $oldValues['emergency_override'] !== $newValues['emergency_override']) {
            $oldDisplay = $oldValues['emergency_override'] ? 'Yes' : 'No';
            $newDisplay = $newValues['emergency_override'] ? 'Yes' : 'No';
            $changes[] = "Emergency Override: {$oldDisplay} → {$newDisplay}";
        }

        // Track notes changes (shared field)
        if (array_key_exists('notes', $oldValues) && array_key_exists('notes', $newValues) &&
            $oldValues['notes'] !== $newValues['notes']) {
            $oldDisplay = $oldValues['notes'] ?: '—';
            $newDisplay = $newValues['notes'] ?: '—';
            // Truncate long notes for display
            if (strlen($oldDisplay) > 50) {
                $oldDisplay = substr($oldDisplay, 0, 47) . '...';
            }
            if (strlen($newDisplay) > 50) {
                $newDisplay = substr($newDisplay, 0, 47) . '...';
            }
            $changes[] = "Notes: '{$oldDisplay}' → '{$newDisplay}'";
        }

        return !empty($changes) ? implode(', ', $changes) : 'Settings updated';
    }
}
