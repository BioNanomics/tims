<?php

namespace App\Services;

use App\Exceptions\ReturnNotAcceptableException;
use App\Models\Category;
use App\Models\Item;
use App\Models\ItemHistory;
use App\Models\Location;
use App\Models\StorageLocation;
use App\Models\Transfer;
use App\Models\TransferItem;
use App\Models\TrustRelationship;
use App\Models\User;
use App\Notifications\TransferRequestNotification;
use Illuminate\Database\DetectsConcurrencyErrors;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;

/**
 * Service class for transfer business logic.
 *
 * This service extracts complex business logic from TransferController
 * to improve testability and maintainability.
 */
class TransferService
{
    use DetectsConcurrencyErrors;

    /**
     * Find an active trust relationship between two locations.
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
     * @param  Transfer  $transfer  The completed transfer
     * @param  User  $user  The user completing the transfer
     * @param  float  $chargeAmount  The amount to charge
     * @param  bool  $recordUnitPrices  Fill lines still missing a charged_unit_price with today's
     *                                  prices. The FixMissingTrustCharges repair passes false, since
     *                                  today's prices aren't the ones the old charge was based on.
     * @return bool True if charge was applied successfully
     */
    public function applyTrustCharge(Transfer $transfer, User $user, float $chargeAmount, bool $recordUnitPrices = true): bool
    {
        $trustRelationship = $this->findActiveTrustRelationship(
            $transfer->sourceLocation,
            $transfer->destinationLocation
        );

        if (! $trustRelationship) {
            return false;
        }

        $chargeSetting = $trustRelationship->getChargeSettingForSender($transfer->source_location_id);

        // Determine if we should apply charge
        $shouldCharge = match ($chargeSetting) {
            'always' => true,
            'ask' => $transfer->charge_applied ?? false,
            default => false, // 'never'
        };

        if (! $shouldCharge || $chargeAmount <= 0) {
            return false;
        }

        try {
            $itemCount = $transfer->transferItems->count();
            $itemText = $itemCount > 1 ? "{$itemCount} items" : '1 item';

            // Credit, transfer update and line prices succeed or fail together, so a charge is
            // never left applied with a failure reported (or the other way round).
            DB::transaction(function () use ($transfer, $trustRelationship, $chargeAmount, $user, $itemText, $recordUnitPrices) {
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

                if (! $transfer->charge_amount) {
                    $updateData['charge_amount'] = $chargeAmount;
                }

                $transfer->update($updateData);
                if ($recordUnitPrices) {
                    $transfer->recordChargeUnitPrices(onlyMissing: true);
                }
            });

            return true;
        } catch (\Exception $e) {
            $this->rethrowIfConcurrencyError($e);
            Log::error("Failed to apply trust charge for transfer #{$transfer->id}: ".$e->getMessage());
            // The transaction rolled back; drop the in-memory charge state it set.
            $transfer->refresh();

            return false;
        }
    }

    /**
     * Charges run inside the caller's transaction (store, approval, completion), so a failure
     * here is a savepoint failure. After a deadlock or lock timeout Laravel doesn't roll back to
     * the savepoint, and MariaDB has already rolled back the whole outer transaction, so the
     * caller must not carry on as if only the charge failed. Let those errors propagate.
     */
    private function rethrowIfConcurrencyError(\Throwable $e): void
    {
        if ($this->causedByConcurrencyError($e)) {
            throw $e;
        }
    }

    /**
     * Validate that a transfer can be completed (has sufficient inventory).
     *
     * @param  Transfer  $transfer  The transfer to validate
     * @return array{valid: bool, errors: array<string>}
     */
    public function validateTransferCompletion(Transfer $transfer): array
    {
        $errors = [];

        foreach ($transfer->transferItems as $transferItem) {
            $sourceItem = Item::lockForUpdate()->find($transferItem->source_item_id);

            if (! $sourceItem) {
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
     * Log transfer history for a source item.
     *
     * @param  TransferItem  $transferItem  The transfer item
     * @param  string  $action  The history action type
     * @param  User  $user  The user performing the action
     * @param  string  $notes  Notes for the history entry
     * @param  array  $metadata  Additional metadata
     */
    public function logTransferHistory(
        TransferItem $transferItem,
        string $action,
        User $user,
        string $notes,
        array $metadata = []
    ): void {
        $sourceItem = $transferItem->sourceItem;

        if (! $sourceItem) {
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
     * @param  Location  $source  Source location
     * @param  Location  $destination  Destination location
     * @param  string  $transferType  Type of transfer (ad_hoc, trusted, loan, return)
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

            if (! $trustRelationship) {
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
     * Take outgoing transfer stock from the sending item: from the line's chosen source
     * storage location when the item is tracked per location and that location is still
     * one of its non-robot locations, or from each location of its source_split, otherwise
     * from its fullest non-robot locations (see Item::adjustQuantity()).
     *
     * @param  array<int, int>  $reserved  quantity other lines still need, by storage location ID; stock taken automatically leaves it there
     */
    public function takeOutgoingStock(Item $sourceItem, TransferItem $transferItem, int $quantity, string $reason, array $reserved = []): void
    {
        // Deleting the item already took its stock out of the inventory.
        if ($sourceItem->trashed()) {
            return;
        }

        $storageLocation = $this->outgoingStorageLocation($sourceItem, $transferItem);

        if ($storageLocation !== null) {
            $sourceItem->adjustLocationQuantity($storageLocation, -$quantity, $reason);

            return;
        }

        if ($sourceItem->quantity_split_by_location && $transferItem->source_split !== null) {
            foreach ($transferItem->source_split as $part) {
                $partLocation = $sourceItem->storageLocations->firstWhere('id', $part['storage_location_id']);
                $take = min($quantity, (int) $part['quantity']);
                if ($take > 0 && $partLocation !== null && ! $partLocation->isRobot()) {
                    $sourceItem->adjustLocationQuantity($partLocation, -$take, $reason);
                    $quantity -= $take;
                }
            }
        }

        // Whatever has no (valid) location; nothing when it's 0.
        $sourceItem->adjustQuantity(-$quantity, $reason, $reserved);
    }

    /**
     * The storage location a loan leaves from, recorded on the sender's checkout so the
     * loaned stock counts against that location's availability. Null if the item isn't
     * split or no (valid) location was chosen.
     */
    public function outgoingStorageLocationId(Item $sourceItem, TransferItem $transferItem): ?int
    {
        return $this->outgoingStorageLocation($sourceItem, $transferItem)?->id;
    }

    /**
     * An item's quantity per storage location, or null if it isn't split by location.
     *
     * @return array<int, int>|null
     */
    private function storageLocationQuantities(Item $item): ?array
    {
        if (! $item->quantity_split_by_location) {
            return null;
        }

        return DB::table('item_storage_location')
            ->where('item_id', $item->id)
            ->pluck('quantity', 'storage_location_id')
            ->map(fn ($quantity) => (int) $quantity)
            ->all();
    }

    /**
     * What a stock take removed, worked out from the item's per-location quantities before
     * and after it. Items not split by location just lose $quantity from their total.
     *
     * @param  array<int, int>|null  $before
     * @return list<array{storage_location_id: int|null, quantity: int}>
     */
    private function stockTaken(Item $item, ?array $before, int $quantity): array
    {
        if ($before === null) {
            return [['storage_location_id' => null, 'quantity' => $quantity]];
        }

        $after = $this->storageLocationQuantities($item) ?? [];
        $taken = [];
        foreach ($before as $storageLocationId => $was) {
            $removed = $was - ($after[$storageLocationId] ?? 0);
            if ($removed > 0) {
                $taken[] = ['storage_location_id' => (int) $storageLocationId, 'quantity' => $removed];
            }
        }

        return $taken;
    }

    private function outgoingStorageLocation(Item $sourceItem, TransferItem $transferItem): ?StorageLocation
    {
        if (! $sourceItem->quantity_split_by_location || $transferItem->source_storage_location_id === null) {
            return null;
        }

        $storageLocation = $sourceItem->storageLocations->firstWhere('id', $transferItem->source_storage_location_id);

        return $storageLocation !== null && ! $storageLocation->isRobot() ? $storageLocation : null;
    }

    /**
     * Put stock received from a transfer into an existing (merge target) item, where the
     * receiving team chose:
     *
     * - Item tracked per storage location: add the stock at $storageLocationId if it's one
     *   of that item's locations, otherwise at its default receiving location (see
     *   Item::adjustQuantity()).
     * - Any other item: add to its total.
     *
     * A chosen location that no longer fits (deleted, untagged) falls back to the default
     * rather than failing the whole transfer. (A new item needs nothing: it's created with
     * its quantity already set and no storage location.)
     */
    public function placeReceivedStock(Item $destinationItem, int $quantity, ?int $storageLocationId, string $reason): void
    {
        $storageLocation = $storageLocationId !== null && $destinationItem->quantity_split_by_location
            ? $destinationItem->storageLocations->firstWhere('id', $storageLocationId)
            : null;

        $destinationItem->receiveQuantity($quantity, $storageLocation, $reason);
    }

    /**
     * Validate a receiving team's chosen destination storage location for a transfer line
     * at configuration time: it must belong to the destination team and, when merging into
     * an item tracked per storage location, be one of that item's locations.
     *
     * @throws ValidationException
     */
    public function validateDestinationStorageLocation(Location $destination, string $completionOption, ?int $mergeWithItemId, ?int $storageLocationId, string $errorKey): void
    {
        // New items arrive without a location; any location sent is dropped when saved.
        if ($storageLocationId === null || $completionOption === 'create_new') {
            return;
        }

        $belongsToDestination = StorageLocation::where('id', $storageLocationId)
            ->where('location_id', $destination->id)
            ->exists();

        if (! $belongsToDestination) {
            throw ValidationException::withMessages([$errorKey => 'Choose one of your storage locations.']);
        }

        if ($completionOption !== 'create_new' && $mergeWithItemId !== null) {
            $target = Item::where('id', $mergeWithItemId)->where('location_id', $destination->id)->first();
            $target?->resolveReceivingStorageLocation($storageLocationId, $errorKey);
        }
    }

    /**
     * Process inventory adjustment for a completed transfer.
     * Decrements source and optionally increments destination.
     *
     * @param  Transfer  $transfer  The completed transfer
     * @param  User  $user  The user completing the transfer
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
                $this->takeOutgoingStock($sourceItem, $transferItem, $quantity, 'transfer_out');
                $sourceAdjusted++;
            }

            // Increment destination if item exists
            $destinationItem = $transferItem->destinationItem;
            if ($destinationItem) {
                $this->placeReceivedStock($destinationItem, $quantity, $transferItem->destination_storage_location_id, 'transfer_in');
                $destinationAdjusted++;
            }
        }

        return [
            'source_adjusted' => $sourceAdjusted,
            'destination_adjusted' => $destinationAdjusted,
        ];
    }

    /**
     * Finalize a transfer when both parties have approved.
     * This is the unified finalization block that was previously duplicated
     * across senderApprove, receiverApprove, approvePriceOverride, and joinWithPairingCode.
     *
     * @param  Transfer  $transfer  The transfer to finalize
     * @param  User  $user  The user performing the finalization
     * @param  bool  $applyCharge  Whether to apply trust charge (false for ad-hoc/join transfers)
     */
    public function finalizeFullApproval(Transfer $transfer, User $user, bool $applyCharge = true): void
    {
        // Calculate total quantity from all items
        $totalQuantity = $transfer->transferItems->sum('quantity');
        $transfer->update([
            'quantity_approved' => $totalQuantity,
            'approved_by_user_id' => $user->id,
            'status' => 'approved',
        ]);

        // Update transfer items with approved quantity
        foreach ($transfer->transferItems as $transferItem) {
            $transferItem->update(['quantity_approved' => $transferItem->quantity]);
        }

        $transfer->refresh();

        // Apply trust charge now that transfer is approved (trusted transfers only)
        if ($applyCharge) {
            $this->applyTrustChargeOnApproval($transfer, $user);
        }

        // Adjust inventory now that transfer is approved (for permanent transfers)
        $this->adjustInventoryOnApproval($transfer, $user);

        // IMPORTANT: Refresh transfer to ensure trust_relationship_transaction_id is loaded
        // This prevents double-charging in autoCompleteWithConfiguration
        $transfer->refresh();

        // Send approval notification to source location managers
        // Only send when both parties have approved (transfer is fully approved)
        $this->sendTransferApprovedNotification($transfer);

        // If receipt is pre-configured, auto-complete the transfer
        if ($transfer->hasReceiptConfiguration()) {
            $this->autoCompleteWithConfiguration($transfer, $user);
            $transfer->refresh();
        }
    }

    /**
     * The receiver cancels a transfer both sides approved (#231). Approval already took the
     * stock from the sender and applied the charge, so cancelling doesn't undo anything by
     * itself: it creates a return transfer from the receiver back to the sender, which the
     * sender has to accept. Accepting puts the stock back and reverses the charge
     * (acceptReturn()); rejecting leaves the original transfer approved, so the receiver keeps
     * the items and completes it as usual.
     *
     * Call inside a transaction with the original transfer locked and checked: approved, not
     * a return itself, and no return already pending.
     */
    public function requestReturn(Transfer $original, User $user): Transfer
    {
        $original->loadMissing('transferItems', 'sourceLocation', 'destinationLocation', 'trustRelationshipTransaction');

        $quantity = (int) $original->transferItems->sum(fn (TransferItem $line) => $line->quantity_approved ?? $line->quantity);

        $return = Transfer::create([
            'source_location_id' => $original->destination_location_id,
            'destination_location_id' => $original->source_location_id,
            'status' => 'pending',
            'is_trusted_transfer' => $original->is_trusted_transfer,
            'quantity_requested' => $quantity,
            'requested_by_user_id' => $user->id,
            // The receiver asked for the return, so their side is approved; the sender decides.
            'sender_approved_at' => now(),
            'sender_approved_by_user_id' => $user->id,
            // What accepting gives back: exactly what was charged, nothing recalculated.
            'charge_amount' => $original->trustRelationshipTransaction?->amount,
            'charge_applied' => false,
            'notes' => "Return of transfer #{$original->id}",
            'return_of_transfer_id' => $original->id,
        ]);

        foreach ($original->transferItems as $line) {
            // No source item: the receiver never got the items into its inventory. The
            // sender's item is the destination, at the storage location the stock left from.
            // The name and the charged price are copied so the return shows what's coming back.
            $itemName = $line->source_item_name ?? $line->sourceItem?->name;
            $return->transferItems()->create([
                'source_item_id' => null,
                'destination_item_id' => $line->source_item_id,
                'quantity' => $line->quantity_approved ?? $line->quantity,
                'charged_unit_price' => $line->charged_unit_price,
                'source_item_name' => $itemName,
                'destination_item_name' => $itemName,
                'transfer_type' => $line->transfer_type,
                'destination_storage_location_id' => $line->source_storage_location_id,
                'stock_taken' => $line->stock_taken,
            ]);

            if ($line->sourceItem) {
                ItemHistory::log(
                    $line->sourceItem,
                    'transfer_return_requested',
                    $user,
                    null,
                    "{$original->destinationLocation->name} cancelled transfer #{$original->id} and asked to send it back (Transfer #{$return->id})",
                    ['transfer_id' => $original->id, 'return_transfer_id' => $return->id]
                );
            }
        }

        $this->sendApprovalNotification($return, 'receiver');

        return $return;
    }

    /**
     * The original sender accepts a return transfer (see requestReturn()): its stock goes
     * back to the items and storage locations it left from, the original charge is reversed,
     * the original transfer becomes cancelled and the return completed.
     *
     * Call inside a transaction with the return transfer locked and checked as pending.
     */
    public function acceptReturn(Transfer $return, User $user): void
    {
        $original = Transfer::lockForUpdate()->findOrFail($return->return_of_transfer_id);

        if ($original->status !== 'approved') {
            throw new ReturnNotAcceptableException("Transfer #{$original->id} is no longer approved, so it can't be returned.");
        }

        $return->loadMissing('transferItems.destinationItem', 'sourceLocation');

        // Approval only takes stock for permanent lines; loans never left the sender's stock.
        $stockLines = $return->transferItems->reject(fn (TransferItem $line) => $line->isLoan());

        // An item deleted while the return was pending has nowhere to put its stock back.
        // Refuse before changing anything, rather than reversing the charge without it.
        $missing = $stockLines->filter(fn (TransferItem $line) => ! $line->destinationItem);
        if ($missing->isNotEmpty()) {
            $names = $missing->map(fn (TransferItem $line) => $line->destination_item_name ?? $line->source_item_name ?? 'An item')->unique()->implode(', ');

            throw new ReturnNotAcceptableException("{$names} ".($missing->count() > 1 ? 'were' : 'was')." deleted from your inventory, so the stock can't be put back. You can only reject this return.");
        }

        $reason = "Returned by {$return->sourceLocation->name} (Transfer #{$return->id})";

        foreach ($stockLines as $line) {
            if (is_array($line->stock_taken)) {
                // Put back exactly what approval took, where it took it from.
                $quantity = 0;
                foreach ($line->stock_taken as $taken) {
                    $amount = (int) $taken['quantity'];
                    $this->placeReceivedStock($line->destinationItem, $amount, $taken['storage_location_id'], $reason);
                    $quantity += $amount;
                }
                if ($quantity === 0) {
                    continue;
                }
            } else {
                // Approved before stock_taken was recorded.
                $quantity = (int) $line->quantity;
                $this->placeReceivedStock($line->destinationItem, $quantity, $line->destination_storage_location_id, $reason);
            }

            ItemHistory::log(
                $line->destinationItem,
                'quantity_adjusted',
                $user,
                $quantity,
                "Inventory restored: {$return->sourceLocation->name} returned transfer #{$original->id} (Transfer #{$return->id})",
                ['transfer_id' => $return->id, 'transfer_item_id' => $line->id, 'return_of_transfer_id' => $original->id]
            );
        }

        $updates = [];
        $chargeTransaction = $original->trustRelationshipTransaction;
        if ($chargeTransaction && $chargeTransaction->trustRelationship) {
            // The charge was a credit by the sender; the same credit by the receiver cancels it
            // out exactly, even if the relationship's settings changed since.
            $reversal = $chargeTransaction->trustRelationship->credit(
                (float) $chargeTransaction->amount,
                $user,
                $return->sourceLocation,
                "Transfer #{$return->id}: return of transfer #{$original->id}",
                $return
            );
            $updates['trust_relationship_transaction_id'] = $reversal->id;
        }

        $return->update($updates + [
            'status' => 'completed',
            'receiver_approved_at' => now(),
            'receiver_approved_by_user_id' => $user->id,
            'approved_by_user_id' => $user->id,
            'quantity_approved' => $return->quantity_requested,
            'completed_at' => now(),
        ]);
        foreach ($return->transferItems as $line) {
            $line->update([
                'quantity_approved' => $line->quantity,
                // A returned loan is over. Left open, it would look like a loan from the receiver
                // to the sender, and marking it returned would take the sender's stock.
                'actual_return_at' => $line->isLoan() ? now() : null,
            ]);
        }

        $original->update(['status' => 'cancelled']);

        $this->sendTransferApprovedNotification($return);
    }

    /**
     * The receiver takes back a return the sender hasn't answered yet (see requestReturn()).
     * Asking for it moved nothing, so this only closes it: the original transfer stays approved
     * and the receiver completes it as usual.
     *
     * Call inside a transaction with the return transfer locked and checked as pending.
     */
    public function withdrawReturn(Transfer $return, User $user): void
    {
        $return->update(['status' => 'cancelled']);

        $return->loadMissing('transferItems.destinationItem', 'sourceLocation', 'destinationLocation');
        foreach ($return->transferItems as $line) {
            if ($line->destinationItem) {
                ItemHistory::log(
                    $line->destinationItem,
                    'transfer_return_withdrawn',
                    $user,
                    null,
                    "{$return->sourceLocation->name} withdrew the return of transfer #{$return->return_of_transfer_id} and is keeping the items (Transfer #{$return->id})",
                    ['transfer_id' => $return->return_of_transfer_id, 'return_transfer_id' => $return->id]
                );
            }
        }

        NotificationService::notifyLocationManagers($return->destinationLocation, new \App\Notifications\TransferReturnWithdrawnNotification($return));
    }

    /**
     * Give an item newly created at the destination the source item's categories and vendors,
     * limited to what the destination can use. Categories belong to one location, so each is
     * mapped to the destination's category of the same name when there is exactly one, and
     * left off otherwise. Global vendors are kept; another location's local vendors are not.
     * Custom field values are kept only for fields those categories define.
     */
    public function copyCatalogLinks(Item $sourceItem, Item $destinationItem): void
    {
        $destinationLocationId = (int) $destinationItem->location_id;
        $normalize = fn (string $name): string => mb_strtolower(trim($name));

        $destinationCategoriesByName = Category::where('location_id', $destinationLocationId)
            ->get(['id', 'name'])
            ->groupBy(fn (Category $category) => $normalize($category->name));

        $categoryIds = $sourceItem->categories
            ->map(function (Category $category) use ($destinationLocationId, $destinationCategoriesByName, $normalize) {
                if ((int) $category->location_id === $destinationLocationId) {
                    return $category->id;
                }
                $matches = $destinationCategoriesByName->get($normalize($category->name));

                return $matches?->count() === 1 ? $matches->first()->id : null;
            })
            ->filter()
            ->unique()
            ->values();
        $destinationItem->categories()->attach($categoryIds);

        // Custom field values are keyed by field name: keep only the fields defined by the
        // categories the new item ended up with, so a field from one of the sender's private
        // categories (and its value) doesn't come across.
        $allowedFields = Category::whereIn('id', $categoryIds)->get(['id', 'custom_fields'])
            ->flatMap(fn (Category $category) => collect($category->custom_fields ?? [])->pluck('name'))
            ->unique()
            ->all();
        $customFieldValues = array_intersect_key($sourceItem->custom_field_values ?? [], array_flip($allowedFields));
        $destinationItem->update(['custom_field_values' => $customFieldValues ?: null]);

        foreach ($sourceItem->vendors as $vendor) {
            if (! $vendor->is_global && (int) $vendor->location_id !== $destinationLocationId) {
                continue;
            }
            $destinationItem->vendors()->attach($vendor->id, [
                'item_number' => $vendor->pivot->item_number,
                'vendor_sku' => $vendor->pivot->vendor_sku,
                'pack_size' => $vendor->pivot->pack_size,
                'product_link' => $vendor->pivot->product_link,
                'preference' => $vendor->pivot->preference,
            ]);
        }
    }

    /**
     * Auto-complete a transfer using pre-configured receipt settings.
     * This is called when both parties have approved and receipt configuration exists.
     */
    public function autoCompleteWithConfiguration(Transfer $transfer, User $user): void
    {
        if (! $transfer->hasReceiptConfiguration()) {
            throw new \Exception('Transfer does not have receipt configuration.');
        }

        $destinationLocation = $transfer->destinationLocation;
        $totalTransferValue = 0;
        $itemsProcessed = 0;

        // Process each transfer item with its own receipt configuration
        foreach ($transfer->transferItems as $transferItem) {
            $sourceItem = $transferItem->sourceItem;
            if (! $sourceItem) {
                continue;
            }

            // Get per-item config (fallback to transfer-level for backward compatibility)
            $completionOption = $transferItem->completion_option ?? $transfer->completion_option;
            $mergeWithItemId = $transferItem->merge_with_item_id ?? $transfer->merge_with_item_id;
            $destinationStorageLocationId = $transferItem->destination_storage_location_id ?? $transfer->destination_storage_location_id;
            $newItemName = $transferItem->new_item_name ?? $transfer->new_item_name;
            $newItemSku = $transferItem->new_item_sku ?? $transfer->new_item_sku;
            $newItemPrice = $transferItem->new_item_price ?? $transfer->new_item_price;
            $newItemNotes = $transferItem->new_item_notes ?? $transfer->new_item_notes;

            $quantityApproved = $transferItem->quantity_approved ?? $transferItem->quantity;
            $isLoan = $transferItem->isLoan();

            // For permanent transfers, quantity was already reduced from source item at approval stage
            // (when transfer went through normal approval workflow).
            // However, if transfer was created directly as approved (e.g., in tests), the approval
            // timestamps won't be set, so we need to adjust inventory here as a fallback.
            // For loans, we do NOT reduce quantity_on_hand - the item stays at source
            // but will be tracked as "checked out" via ItemCheckout.
            $needsInventoryAdjustment = ! $isLoan &&
                (! $transfer->sender_approved_at && ! $transfer->receiver_approved_at);

            if ($needsInventoryAdjustment) {
                $this->takeOutgoingStock($sourceItem, $transferItem, $quantityApproved, 'Transferred to '.$destinationLocation->name);
            }

            // A deleted item can't have a checkout; the transfer itself still tracks the loan.
            if ($isLoan && ! $sourceItem->trashed()) {
                // For loans, create checkout at SOURCE to track items loaned to destination
                $sourceCheckout = $sourceItem->checkouts()->create([
                    'user_id' => $user->id,
                    'borrowing_location_id' => $destinationLocation->id,
                    'transfer_item_id' => $transferItem->id,
                    'storage_location_id' => $this->outgoingStorageLocationId($sourceItem, $transferItem),
                    'quantity' => $quantityApproved,
                    'checked_out_at' => now(),
                    'expected_return_at' => $transferItem->expected_return_at,
                    'notes' => "Loan transfer #{$transfer->id} to {$destinationLocation->name}",
                ]);

                // Log history for the source checkout/loan
                ItemHistory::log(
                    $sourceItem,
                    'checkout',
                    $user,
                    -$quantityApproved,
                    "Loan to {$destinationLocation->name} (Transfer #{$transfer->id})",
                    ['checkout_id' => $sourceCheckout->id, 'transfer_id' => $transfer->id]
                );
            }

            // Variable to store the destination item (created or merged)
            $destinationItem = null;

            if ($completionOption === 'create_new') {
                // Create new item at destination
                $destinationItem = $destinationLocation->items()->create([
                    'name' => $newItemName ?? $sourceItem->name,
                    'sku' => $newItemSku ?? $sourceItem->sku,
                    'price' => $newItemPrice ?? $sourceItem->price,
                    'quantity_on_hand' => $quantityApproved,
                    'restock_threshold' => null, // Location-specific - destination should set their own threshold
                    'consumable' => $sourceItem->consumable,
                    'notes' => $newItemNotes ?? $sourceItem->notes,
                    // The sender's freeform location describes their shop, not ours: the new item
                    // arrives with no storage location until the receiver puts it away.
                    'storage_location' => null,
                ]);

                $this->copyCatalogLinks($sourceItem, $destinationItem);

                // Update transfer item with item names for traceability
                $transferItem->update([
                    'destination_item_id' => $destinationItem->id,
                    'merged' => false,
                    'source_item_name' => $sourceItem->name,
                    'destination_item_name' => null,
                ]);

                // Log history
                ItemHistory::log(
                    $destinationItem,
                    'created',
                    $user,
                    $quantityApproved,
                    "Created from transfer from {$transfer->sourceLocation->name} (Transfer #{$transfer->id})",
                    ['transfer_id' => $transfer->id, 'source_item_id' => $sourceItem->id]
                );
            } elseif ($mergeWithItemId) {
                // Merge with existing item
                $destinationItem = Item::findOrFail($mergeWithItemId);

                // Verify item belongs to destination location
                if ($destinationItem->location_id !== $destinationLocation->id) {
                    throw new \Exception("Target item '{$destinationItem->name}' does not belong to the destination location.");
                }

                // Increase quantity of existing item (at the chosen storage location, if any)
                $this->placeReceivedStock($destinationItem, $quantityApproved, $destinationStorageLocationId, "Merged from transfer from {$transfer->sourceLocation->name}");

                // Update transfer item with item names for traceability
                $transferItem->update([
                    'destination_item_id' => $destinationItem->id,
                    'merged' => true,
                    'source_item_name' => $sourceItem->name,
                    'destination_item_name' => $destinationItem->name,
                ]);

                // Log history
                ItemHistory::log(
                    $destinationItem,
                    'quantity_adjusted',
                    $user,
                    $quantityApproved,
                    "Merged from transfer from {$transfer->sourceLocation->name} (Transfer #{$transfer->id})",
                    ['transfer_id' => $transfer->id, 'source_item_id' => $sourceItem->id]
                );
            }

            // For loans, create checkout at DESTINATION to indicate items need to be returned to source
            // This is a tracking-only checkout - it doesn't reduce available quantity
            if ($isLoan && $destinationItem) {
                $destCheckout = $destinationItem->checkouts()->create([
                    'user_id' => $user->id,
                    'borrowing_location_id' => $transfer->source_location_id, // Source is the "lender"
                    'transfer_item_id' => $transferItem->id,
                    'quantity' => $quantityApproved,
                    'checked_out_at' => now(),
                    'expected_return_at' => $transferItem->expected_return_at,
                    'notes' => "Borrowed from {$transfer->sourceLocation->name} (Transfer #{$transfer->id}) - needs to be returned",
                    'is_tracking_only' => true, // Tracking only - borrowed items remain fully available
                ]);

                // Log history for the destination checkout (no quantity change since it's tracking-only)
                ItemHistory::log(
                    $destinationItem,
                    'checkout',
                    $user,
                    0, // No quantity change - tracking only
                    "Borrowed from {$transfer->sourceLocation->name} (Transfer #{$transfer->id}) - tracking only",
                    ['checkout_id' => $destCheckout->id, 'transfer_id' => $transfer->id, 'is_tracking_only' => true]
                );
            }

            // Log history for source item
            // Only log quantity change if inventory was actually adjusted at completion
            // (i.e., if it wasn't already adjusted at approval stage)
            $quantityChange = $needsInventoryAdjustment ? -$quantityApproved : 0;
            ItemHistory::log(
                $sourceItem,
                'transferred',
                $user,
                $quantityChange,
                "Transferred to {$destinationLocation->name} (Transfer #{$transfer->id})",
                ['transfer_id' => $transfer->id]
            );

            // Same per-line rule as Transfer::calculateTotalValue(): loans are never charged.
            $totalTransferValue += $transferItem->chargeableValue();
            $itemsProcessed++;
        }

        // Update transfer status to completed
        $transfer->update([
            'status' => 'completed',
            'completed_at' => now(),
        ]);

        // Handle trust relationship balance and charging
        // Skip if charge has already been applied (e.g., at approval time)
        if (! $transfer->trust_relationship_transaction_id) {
            $this->applyCompletionTrustCharge($transfer, $user, $totalTransferValue, $itemsProcessed);
        }
    }

    /**
     * Apply trust charge at transfer completion time (fallback for when not applied at approval).
     */
    public function applyCompletionTrustCharge(Transfer $transfer, User $user, float $totalTransferValue, int $itemsProcessed): void
    {
        $totalTransferValue = Transfer::roundTotal($totalTransferValue);

        // Use the confirmed/overridden charge_amount if set, otherwise fall back to calculated value
        $effectiveChargeAmount = $transfer->charge_amount ?? $transfer->getEffectiveChargeAmount();

        if ($effectiveChargeAmount <= 0 && $totalTransferValue <= 0) {
            return;
        }

        $trustRelationship = $this->findActiveTrustRelationship(
            $transfer->sourceLocation,
            $transfer->destinationLocation
        );

        if (! $trustRelationship) {
            return;
        }

        // Check charge setting for the sender (source location)
        $chargeSetting = $trustRelationship->getChargeSettingForSender($transfer->source_location_id);

        // Determine if we should apply charge
        $shouldCharge = false;
        if ($chargeSetting === 'always') {
            $shouldCharge = true;
        } elseif ($chargeSetting === 'ask') {
            $shouldCharge = $transfer->charge_applied ?? false;
        }

        // Use the effective charge amount (overridden or calculated from pricing workflow)
        // Only fall back to item-calculated totalTransferValue if no pricing workflow was used
        $chargeAmount = $effectiveChargeAmount > 0 ? $effectiveChargeAmount : $totalTransferValue;

        if ($shouldCharge && $chargeAmount > 0) {
            $itemText = $itemsProcessed > 1 ? "{$itemsProcessed} items" : '1 item';

            try {
                DB::transaction(function () use ($transfer, $trustRelationship, $chargeAmount, $user, $itemText) {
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
                    if (! $transfer->charge_amount) {
                        $updateData['charge_amount'] = $chargeAmount;
                    }
                    $transfer->update($updateData);
                    $transfer->recordChargeUnitPrices(onlyMissing: true);
                });
            } catch (\Exception $e) {
                $this->rethrowIfConcurrencyError($e);
                Log::error("Failed to apply trust charge for transfer #{$transfer->id}: ".$e->getMessage());
                // The transaction rolled back; drop the in-memory charge state it set.
                $transfer->refresh();
            }
        }
    }

    /**
     * Send approval request notification to the appropriate location managers.
     *
     * @param  Transfer  $transfer  The transfer that needs approval
     * @param  string  $approvalType  Either 'sender' or 'receiver' to indicate who needs to approve
     */
    public function sendApprovalNotification(Transfer $transfer, string $approvalType): void
    {
        // Eager load transfer items and their source items for the notification
        $transfer->load('transferItems.sourceItem');

        // Determine which location needs to approve
        if ($approvalType === 'sender') {
            if (! $transfer->source_location_id) {
                return;
            }
            $location = Location::find($transfer->source_location_id);
        } else {
            if (! $transfer->destination_location_id) {
                return;
            }
            $location = Location::find($transfer->destination_location_id);
        }

        if (! $location) {
            return;
        }

        NotificationService::notifyLocationManagers($location, new TransferRequestNotification($transfer, $approvalType));
    }

    /**
     * Send transfer approved notification to source location managers.
     */
    public function sendTransferApprovedNotification(Transfer $transfer): void
    {
        if (! $transfer->source_location_id) {
            return;
        }

        $location = Location::find($transfer->source_location_id);
        if (! $location) {
            return;
        }

        NotificationService::notifyLocationManagers($location, new \App\Notifications\TransferApprovedNotification($transfer));
    }

    /**
     * Send transfer rejected notification to the counterparty location's managers
     * (i.e. whichever side did not perform the rejection).
     */
    public function sendTransferRejectedNotification(Transfer $transfer, Location $rejectingLocation): void
    {
        $counterpartyId = $rejectingLocation->id === $transfer->source_location_id
            ? $transfer->destination_location_id
            : $transfer->source_location_id;

        if (! $counterpartyId) {
            return;
        }

        $location = Location::find($counterpartyId);
        if (! $location) {
            return;
        }

        NotificationService::notifyLocationManagers($location, new \App\Notifications\TransferRejectedNotification($transfer));
    }

    /**
     * Lock the items a new transfer asks for and check its lines together: an item can be on
     * several, which must not add up to more than it has available, in total or at a storage
     * location they chose. Call it inside the transaction that creates the lines, before
     * they're saved.
     *
     * @param  list<array{item: Item, quantity: int|string, source_storage_location_id: int|null}>  $lines
     * @return string|null The error to show, or null when everything is covered.
     */
    public function lockAndCheckNewLines(array $lines): ?string
    {
        $linesByItem = collect($lines)->groupBy(fn (array $line) => $line['item']->id);
        $items = Item::query()->whereIn('id', $linesByItem->keys())->orderBy('id')->lockForUpdate()->get();

        foreach ($items as $item) {
            $itemLines = $linesByItem[$item->id];
            $requested = $itemLines->sum('quantity');
            if ($requested > $item->available_quantity) {
                return "Cannot transfer '{$item->name}'. Only {$item->available_quantity} available, but the lines add up to {$requested}.";
            }

            foreach ($itemLines->whereNotNull('source_storage_location_id')->groupBy('source_storage_location_id') as $storageLocationId => $locationLines) {
                $storageLocation = $item->storageLocations->firstWhere('id', $storageLocationId);
                $requested = $locationLines->sum('quantity');
                $available = $storageLocation ? max(0, $item->availableQuantityAt($storageLocation)) : 0;
                if ($requested > $available) {
                    $where = $storageLocation?->path ?? 'the chosen location';

                    return "Cannot transfer '{$item->name}'. Only {$available} available at {$where}, but the lines add up to {$requested}.";
                }
            }
        }

        return null;
    }

    /**
     * Lock each line's source item and check it still has the stock the line needs, so two
     * approvals can't both promise the same units. Call it inside the approval transaction,
     * before any stock moves. The locked items replace the lines' loaded source items, so
     * the stock taken afterwards is taken from what was checked.
     *
     * @return string|null The error to show, or null when every line is covered.
     */
    public function lockAndCheckSourceStock(Transfer $transfer): ?string
    {
        $transfer->load('transferItems');

        $items = Item::query()
            ->whereIn('id', $transfer->transferItems->pluck('source_item_id')->filter()->unique())
            ->orderBy('id') // same lock order everywhere, so two approvals can't deadlock
            ->lockForUpdate()
            ->get()
            ->keyBy('id');

        foreach ($transfer->transferItems as $transferItem) {
            $sourceItem = $items->get($transferItem->source_item_id);
            if (! $sourceItem) {
                continue; // Deleted since: the line stays valid, with no stock left to check
            }

            $transferItem->setRelation('sourceItem', $sourceItem);

            $availableQty = $sourceItem->getAvailableQuantityExcludingTransfer($transfer->id);
            // An item can be on several lines (one per storage location or transfer type).
            $requestedQty = $transfer->transferItems->where('source_item_id', $sourceItem->id)->sum('quantity');
            if ($availableQty < $requestedQty) {
                return "Cannot approve transfer. Item '{$sourceItem->name}' has only {$availableQty} units available, but {$requestedQty} requested.";
            }
        }

        return null;
    }

    /**
     * The lines a sender can choose a storage location for when approving: those whose item is in
     * several. Starts at the location already on the line, otherwise the one with the most available.
     * Null when no single location has enough, which lets the stock come from several.
     *
     * @return list<array{id: int, item_name: string, quantity: int, can_split: bool, source_storage_location_id: int|null, choices: list<array{id: int, path: string, type: string, quantity: int}>}>
     */
    public function sourceStorageLines(Transfer $transfer): array
    {
        $lines = [];
        foreach ($transfer->transferItems as $line) {
            if ($line->sourceItem?->trashed()) {
                continue; // Nothing is taken from a deleted item
            }

            // This transfer's own lines reserve stock at their location, but they are what's being placed.
            $choices = collect($line->sourceItem?->sourceStorageLocationChoices() ?? [])
                ->map(fn (array $choice) => ['quantity' => $choice['quantity'] + (int) $transfer->transferItems
                    ->where('source_item_id', $line->source_item_id)
                    ->sum(fn (TransferItem $own) => $own->quantityFrom($choice['id']))] + $choice)
                ->sortByDesc('quantity')
                ->values();
            if ($choices->count() < 2) {
                continue;
            }

            $chosen = $choices->firstWhere('id', $line->source_storage_location_id)
                ?? $choices->first(fn (array $choice) => $choice['quantity'] >= $line->quantity);
            $lines[] = [
                'id' => $line->id,
                'item_name' => $line->source_item_name ?? $line->sourceItem->name,
                'quantity' => $line->quantity,
                // A loan is one checkout, which has one storage location.
                'can_split' => ! $line->isLoan(),
                'source_storage_location_id' => $chosen['id'] ?? null,
                'choices' => $choices->all(),
            ];
        }

        return $lines;
    }

    /**
     * Save where the sender takes each line from. Call it inside the approval transaction, after
     * lockAndCheckSourceStock(). Lines that aren't in $choices keep what they have.
     *
     * @param  array<int, int|string|null>  $choices  storage location ID (null: choose automatically) by transfer item ID
     * @param  array<int, array<int, int|string|null>>  $splits  quantity by storage location ID, by transfer item ID; wins over $choices
     *
     * @throws ValidationException if a location isn't one of the item's, is a robot or hasn't got enough, or a split doesn't add up
     */
    public function chooseSourceStorageLocations(Transfer $transfer, array $choices, array $splits = []): void
    {
        $lines = $transfer->transferItems
            ->reject(fn (TransferItem $line) => (bool) $line->sourceItem?->trashed())
            ->filter(fn (TransferItem $line) => array_key_exists($line->id, $choices) || isset($splits[$line->id]));

        // Release what these lines reserve first, so they don't count against themselves.
        $lines->each(fn (TransferItem $line) => $line->update(['source_storage_location_id' => null, 'source_split' => null]));

        foreach ($lines as $line) {
            if (isset($splits[$line->id])) {
                $this->splitSource($line, $splits[$line->id]);

                continue;
            }

            $storageLocationId = $choices[$line->id];
            $storageLocation = $line->sourceItem?->resolveSourceStorageLocation(
                $storageLocationId === null ? null : (int) $storageLocationId,
                $line->quantity,
                "source_storage_location_ids.{$line->id}"
            );
            $line->update(['source_storage_location_id' => $storageLocation?->id]);
        }
    }

    /**
     * Take one line from several storage locations.
     *
     * @param  array<int, int|string|null>  $quantities  by storage location ID
     *
     * @throws ValidationException
     */
    private function splitSource(TransferItem $line, array $quantities): void
    {
        $sourceItem = $line->sourceItem;
        if (! $sourceItem?->quantity_split_by_location) {
            return;
        }

        $errorKey = "source_storage_location_ids.{$line->id}";
        $parts = collect($quantities)->map(fn ($quantity) => (int) $quantity)->filter();

        if ($parts->sum() !== $line->quantity) {
            throw ValidationException::withMessages([
                $errorKey => "The amounts for {$sourceItem->name} add up to {$parts->sum()}, but {$line->quantity} were requested.",
            ]);
        }
        if ($line->isLoan() && $parts->count() > 1) {
            throw ValidationException::withMessages([$errorKey => 'A loan can only be taken from one storage location.']);
        }

        foreach ($parts as $storageLocationId => $quantity) {
            $sourceItem->resolveSourceStorageLocation((int) $storageLocationId, $quantity, $errorKey);
        }

        $line->update($parts->count() === 1
            ? ['source_storage_location_id' => $parts->keys()->first()]
            : ['source_split' => $parts->map(fn (int $quantity, int $id) => ['storage_location_id' => $id, 'quantity' => $quantity])->values()->all()]);
    }

    /**
     * Apply trust charge when a transfer is approved (both parties have approved).
     * This updates the trust balance immediately upon approval, before completion.
     */
    public function applyTrustChargeOnApproval(Transfer $transfer, User $user): void
    {
        if ($transfer->status !== 'approved') {
            return;
        }

        if ($transfer->trust_relationship_transaction_id) {
            return;
        }

        $effectiveChargeAmount = $transfer->getEffectiveChargeAmount();

        if ($effectiveChargeAmount <= 0) {
            return;
        }

        $this->applyTrustCharge($transfer, $user, $effectiveChargeAmount);
    }

    /**
     * Adjust inventory quantities when transfer is approved.
     * For permanent transfers, the sender's quantity_on_hand is reduced immediately.
     * For loans, inventory is NOT adjusted (tracked via checkouts instead).
     */
    public function adjustInventoryOnApproval(Transfer $transfer, User $user): void
    {
        if ($transfer->status !== 'approved') {
            return;
        }

        // Guard: items whose inventory was already adjusted for this transfer. Read before taking
        // anything, because an item can be on several lines (one per storage location).
        $alreadyAdjusted = ItemHistory::whereIn('item_id', $transfer->transferItems->pluck('source_item_id')->filter())
            ->where('event_type', 'quantity_adjusted')
            ->whereJsonContains('metadata->transfer_id', $transfer->id)
            ->pluck('item_id');

        $taken = [];
        foreach ($transfer->transferItems as $transferItem) {
            $sourceItem = $transferItem->sourceItem;
            if (! $sourceItem) {
                continue;
            }

            $quantityApproved = $transferItem->quantity_approved ?? $transferItem->quantity;
            $isLoan = $transferItem->isLoan();

            if (! $isLoan) {
                // Deleting the item already took its stock out of the inventory.
                if ($sourceItem->trashed()) {
                    $transferItem->update(['stock_taken' => []]);

                    continue;
                }

                if ($alreadyAdjusted->contains($sourceItem->id)) {
                    Log::info('Inventory already adjusted for transfer item, skipping', [
                        'transfer_id' => $transfer->id,
                        'source_item_id' => $sourceItem->id,
                        'transfer_item_id' => $transferItem->id,
                    ]);

                    // Nothing was taken for this line, so a return must not put anything back.
                    if ($transferItem->stock_taken === null) {
                        $transferItem->update(['stock_taken' => []]);
                    }

                    continue;
                }

                // What the item's other lines chose and haven't taken yet (loans stay on hand until checkout).
                $otherLines = $transfer->transferItems
                    ->where('source_item_id', $sourceItem->id)
                    ->whereNotIn('id', [...$taken, $transferItem->id]);
                $before = $this->storageLocationQuantities($sourceItem);
                $reserved = collect($before)
                    ->map(fn (int $quantity, int $id) => $otherLines->sum(fn (TransferItem $line) => $line->quantityFrom($id)))
                    ->all();
                $this->takeOutgoingStock($sourceItem, $transferItem, $quantityApproved, 'Approved transfer to '.$transfer->destinationLocation->name, $reserved);
                $taken[] = $transferItem->id;
                $transferItem->update(['stock_taken' => $this->stockTaken($sourceItem, $before, $quantityApproved)]);

                ItemHistory::log(
                    $sourceItem,
                    'quantity_adjusted',
                    $user,
                    -$quantityApproved,
                    "Inventory reduced upon transfer approval to {$transfer->destinationLocation->name} (Transfer #{$transfer->id})",
                    ['transfer_id' => $transfer->id, 'transfer_item_id' => $transferItem->id]
                );
            }
        }
    }
}
