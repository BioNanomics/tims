<?php

namespace App\Services;

use App\Models\Item;
use App\Models\ItemHistory;
use App\Models\Location;
use App\Models\Transfer;
use App\Models\TransferItem;
use App\Models\TrustRelationship;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Service class for transfer business logic.
 *
 * This service extracts complex business logic from TransferController
 * to improve testability and maintainability.
 */
class TransferService
{
    /**
     * Find an active trust relationship between two locations.
     *
     * @return TrustRelationship|null
     */
    public function findActiveTrustRelationship(Location $location1, Location $location2): ?TrustRelationship
    {
        return TrustRelationship::where(function ($query) use ($location1, $location2) {
            $query->where(function ($q) use ($location1, $location2) {
                $q->where('requester_location_id', $location1->id)
                    ->where('requested_location_id', $location2->id);
            })->orWhere(function ($q) use ($location1, $location2) {
                $q->where('requester_location_id', $location2->id)
                    ->where('requested_location_id', $location1->id);
            });
        })
            ->where('status', 'approved')
            ->whereNull('revoked_at')
            ->first();
    }

    /**
     * Apply trust charge for a completed transfer.
     *
     * @param Transfer $transfer The completed transfer
     * @param User $user The user completing the transfer
     * @param float $chargeAmount The amount to charge
     * @return bool True if charge was applied successfully
     */
    public function applyTrustCharge(Transfer $transfer, User $user, float $chargeAmount): bool
    {
        $trustRelationship = $this->findActiveTrustRelationship(
            $transfer->sourceLocation,
            $transfer->destinationLocation
        );

        if (!$trustRelationship) {
            return false;
        }

        $chargeSetting = $trustRelationship->getChargeSettingForSender($transfer->source_location_id);

        // Determine if we should apply charge
        $shouldCharge = match ($chargeSetting) {
            'always' => true,
            'ask' => $transfer->charge_applied ?? false,
            default => false, // 'never'
        };

        if (!$shouldCharge || $chargeAmount <= 0) {
            return false;
        }

        try {
            $itemCount = $transfer->transferItems->count();
            $itemText = $itemCount > 1 ? "{$itemCount} items" : "1 item";

            $transaction = $trustRelationship->credit(
                $chargeAmount,
                $user,
                $transfer->sourceLocation,
                "Transfer #{$transfer->id}: {$itemText} to {$transfer->destinationLocation->name}",
                $transfer
            );

            $updateData = [
                'trust_relationship_transaction_id' => $transaction->id,
                'charge_applied' => true,
            ];

            if (!$transfer->charge_amount) {
                $updateData['charge_amount'] = $chargeAmount;
            }

            $transfer->update($updateData);

            return true;
        } catch (\Exception $e) {
            Log::error("Failed to apply trust charge for transfer #{$transfer->id}: " . $e->getMessage());
            return false;
        }
    }

    /**
     * Validate that a transfer can be completed (has sufficient inventory).
     *
     * @param Transfer $transfer The transfer to validate
     * @return array{valid: bool, errors: array<string>}
     */
    public function validateTransferCompletion(Transfer $transfer): array
    {
        $errors = [];

        foreach ($transfer->transferItems as $transferItem) {
            $sourceItem = Item::lockForUpdate()->find($transferItem->source_item_id);

            if (!$sourceItem) {
                $errors[] = "Source item #{$transferItem->source_item_id} no longer exists.";
                continue;
            }

            $availableQty = $sourceItem->getAvailableQuantityExcludingTransfer($transfer->id);
            $requestedQty = $transferItem->quantity_approved ?? $transferItem->quantity;

            if ($availableQty < $requestedQty) {
                $errors[] = "Insufficient quantity for {$sourceItem->name}. Available: {$availableQty}, Requested: {$requestedQty}";
            }
        }

        return [
            'valid' => empty($errors),
            'errors' => $errors,
        ];
    }

    /**
     * Calculate total transfer value from transfer items.
     *
     * @param Transfer $transfer The transfer
     * @return float Total value
     */
    public function calculateTransferValue(Transfer $transfer): float
    {
        $totalValue = 0;

        foreach ($transfer->transferItems as $transferItem) {
            $quantity = $transferItem->quantity_approved ?? $transferItem->quantity;
            $price = $transferItem->sourceItem?->price ?? 0;
            $totalValue += $quantity * (float) $price;
        }

        return $totalValue;
    }

    /**
     * Log transfer history for a source item.
     *
     * @param TransferItem $transferItem The transfer item
     * @param string $action The history action type
     * @param User $user The user performing the action
     * @param string $notes Notes for the history entry
     * @param array $metadata Additional metadata
     */
    public function logTransferHistory(
        TransferItem $transferItem,
        string $action,
        User $user,
        string $notes,
        array $metadata = []
    ): void {
        $sourceItem = $transferItem->sourceItem;

        if (!$sourceItem) {
            Log::warning("Cannot log transfer history: source item not found for transfer item #{$transferItem->id}");
            return;
        }

        $metadata['transfer_id'] = $transferItem->transfer_id;
        $metadata['transfer_item_id'] = $transferItem->id;

        ItemHistory::log(
            $sourceItem,
            $action,
            $user,
            null,
            $notes,
            $metadata
        );
    }

    /**
     * Check if a location can send items to another location.
     * Validates transfer type requirements and trust relationships.
     *
     * @param Location $source Source location
     * @param Location $destination Destination location
     * @param string $transferType Type of transfer (ad_hoc, trusted, loan, return)
     * @return array{allowed: bool, reason: string|null}
     */
    public function canTransferTo(Location $source, Location $destination, string $transferType): array
    {
        // Can't transfer to self
        if ($source->id === $destination->id) {
            return [
                'allowed' => false,
                'reason' => 'Cannot transfer items to the same location.',
            ];
        }

        // Trusted transfers require an active trust relationship
        if ($transferType === 'trusted') {
            $trustRelationship = $this->findActiveTrustRelationship($source, $destination);

            if (!$trustRelationship) {
                return [
                    'allowed' => false,
                    'reason' => 'No active trust relationship exists with the destination location.',
                ];
            }
        }

        return [
            'allowed' => true,
            'reason' => null,
        ];
    }

    /**
     * Process inventory adjustment for a completed transfer.
     * Decrements source and optionally increments destination.
     *
     * @param Transfer $transfer The completed transfer
     * @param User $user The user completing the transfer
     * @return array{source_adjusted: int, destination_adjusted: int}
     */
    public function processInventoryAdjustment(Transfer $transfer, User $user): array
    {
        $sourceAdjusted = 0;
        $destinationAdjusted = 0;

        foreach ($transfer->transferItems as $transferItem) {
            $quantity = $transferItem->quantity_approved ?? $transferItem->quantity;

            // Decrement source
            $sourceItem = $transferItem->sourceItem;
            if ($sourceItem) {
                $sourceItem->adjustQuantity(-$quantity, 'transfer_out');
                $sourceAdjusted++;
            }

            // Increment destination if item exists
            $destinationItem = $transferItem->destinationItem;
            if ($destinationItem) {
                $destinationItem->adjustQuantity($quantity, 'transfer_in');
                $destinationAdjusted++;
            }
        }

        return [
            'source_adjusted' => $sourceAdjusted,
            'destination_adjusted' => $destinationAdjusted,
        ];
    }
}

