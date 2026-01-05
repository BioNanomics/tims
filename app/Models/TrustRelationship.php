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

    protected $fillable = [
        'requester_location_id',
        'requested_location_id',
        'invitation_token_id',
        'status',
        'requested_at',
        'responded_at',
        'revoked_at',
        'revoked_by_location_id',
        'balance',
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

    // Methods
    /**
     * Approve the trust relationship with optional settings from the approver.
     *
     * @param array $approverSettings Optional settings: charge_setting, auto_approve_incoming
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
        if (isset($approverSettings['auto_approve_incoming'])) {
            $updateData['requested_auto_approve_incoming'] = $approverSettings['auto_approve_incoming'];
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
        if ($locationId === $this->requester_location_id) {
            return (float) $this->balance;
        } elseif ($locationId === $this->requested_location_id) {
            return (float) -$this->balance;
        }

        throw new \InvalidArgumentException('Location is not part of this trust relationship');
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
            // Lock the relationship for update to prevent race conditions
            $this->lockForUpdate();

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
            // Lock the relationship for update to prevent race conditions
            $this->lockForUpdate();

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
}
