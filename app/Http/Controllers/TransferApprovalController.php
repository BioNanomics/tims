<?php

namespace App\Http\Controllers;

use App\Models\Item;
use App\Exceptions\ReturnNotAcceptableException;
use App\Models\ItemHistory;
use App\Models\Location;
use App\Models\Transfer;
use App\Models\User;
use App\Services\TransferService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

class TransferApprovalController extends Controller
{
    public function __construct(
        protected TransferService $transferService
    ) {}

    /**
     * Approve a transfer (legacy single-approval workflow).
     */
    public function approve(Request $request, Location $location, Transfer $transfer)
    {
        Gate::authorize('manageInventory', $location);

        if ($transfer->isReturn()) {
            return back()->withErrors(['error' => 'Accept or reject a return transfer instead of approving it.']);
        }

        // Source location can approve, or global admin can approve from either side
        $isSource = $transfer->source_location_id === $location->id;
        $isGlobalAdmin = $request->user()->isAdmin();

        if (!$isSource && !$isGlobalAdmin) {
            return back()->withErrors(['error' => 'Only the source location can approve transfers.']);
        }

        // Verify transfer is pending
        if ($transfer->status !== 'pending') {
            return back()->withErrors(['error' => 'Transfer is not pending.']);
        }

        $validated = $request->validate([
            'quantity_approved' => 'required|integer|min:1|max:' . $transfer->quantity_requested,
        ]);

        DB::beginTransaction();
        try {
            // Validate availability INSIDE transaction to prevent race conditions
            // Lock the source item row to ensure consistent reads
            $transferItem = $transfer->transferItems->first();
            $sourceItem = Item::lockForUpdate()->find($transferItem->source_item_id);
            $availableQty = $sourceItem->getAvailableQuantityExcludingTransfer($transfer->id);
            if ($availableQty < $validated['quantity_approved']) {
                DB::rollBack();
                return back()->withErrors(['quantity_approved' => "Cannot approve {$validated['quantity_approved']} units. Only {$availableQty} units available in stock."]);
            }

            // Update transfer
            $transfer->update([
                'status' => 'approved',
                'quantity_approved' => $validated['quantity_approved'],
                'approved_by_user_id' => $request->user()->id,
            ]);

            // Update transfer items with approved quantity
            foreach ($transfer->transferItems as $transferItem) {
                $transferItem->update([
                    'quantity' => $validated['quantity_approved'],
                    'quantity_approved' => $validated['quantity_approved'],
                ]);
            }

            // Refresh to get updated status
            $transfer->refresh();

            // Apply trust charge now that transfer is approved
            $this->transferService->applyTrustChargeOnApproval($transfer, $request->user());

            // Log history
            $sourceItem = $transfer->transferItems->first()->sourceItem;
            ItemHistory::log(
                $sourceItem,
                'transfer_approved',
                $request->user(),
                null,
                "Transfer approved by {$location->name} (Transfer #{$transfer->id})",
                ['transfer_id' => $transfer->id, 'quantity_approved' => $validated['quantity_approved']]
            );

            DB::commit();

            return redirect()->route('locations.transfers.show', [$location, $transfer])
                ->with('success', 'Transfer approved successfully.');
        } catch (\Exception $e) {
            DB::rollBack();
            \Log::error('Failed to approve transfer', ['exception' => $e, 'transfer_id' => $transfer->id]);
            return back()->withErrors(['error' => 'Failed to approve transfer. Please try again.']);
        }
    }

    /**
     * Sender approves their side of a transfer (dual approval workflow).
     * Used for both ad-hoc and trusted transfers that require dual approval.
     * Now includes price confirmation workflow.
     */
    public function senderApprove(Request $request, Location $location, Transfer $transfer)
    {
        Gate::authorize('manageInventory', $location);

        if ($transfer->source_location_id !== $location->id) {
            return back()->withErrors(['error' => 'Only the source location can provide sender approval.']);
        }

        // For ad-hoc transfers, ensure the other party has joined before allowing approval
        if (!$transfer->is_trusted_transfer && !$transfer->destination_location_id) {
            return back()->withErrors(['error' => 'Cannot approve transfer until the receiver has joined via the pairing link.']);
        }

        // Validate charge_applied and price confirmation fields
        $validated = $request->validate([
            'charge_applied' => 'nullable|boolean',
            'confirm_calculated_price' => 'nullable|boolean',
            'override_price' => 'nullable|numeric|min:0',
        ]);

        DB::beginTransaction();
        try {
            $transfer = $this->lockTransfer($transfer);

            if ($transfer->sender_approved_at) {
                DB::rollBack();

                return back()->withErrors(['error' => 'Sender has already approved this transfer.']);
            }

            if ($transfer->status !== 'pending') {
                DB::rollBack();

                return back()->withErrors(['error' => 'Transfer is not pending.']);
            }

            // Check the stock on the locked items, excluding this transfer's own pending lines
            if ($stockError = $this->transferService->lockAndCheckSourceStock($transfer)) {
                DB::rollBack();

                return back()->withErrors(['error' => $stockError]);
            }

            $updateData = [
                'sender_approved_at' => now(),
                'sender_approved_by_user_id' => $request->user()->id,
            ];

            // Update charge_applied if provided
            if (isset($validated['charge_applied'])) {
                $updateData['charge_applied'] = $validated['charge_applied'];
            }

            // Handle price confirmation workflow. The amount comes from the prices saved on the
            // lines at creation: the same figure the Show page offered the sender to confirm.
            // Trusted transfers created before prices were saved get today's prices here.
            // Ad-hoc transfers keep using current prices.
            if ($transfer->is_trusted_transfer && ! $transfer->trust_relationship_transaction_id) {
                $transfer->recordChargeUnitPrices(onlyMissing: true);
            }
            $transfer->loadMissing('transferItems.sourceItem');
            $calculatedPrice = $transfer->calculateTotalValue();
            $updateData['calculated_charge_amount'] = $calculatedPrice;

            // Check if price was overridden
            $overridePrice = isset($validated['override_price']) ? (float) $validated['override_price'] : null;
            $priceWasOverridden = $overridePrice !== null && abs($overridePrice - $calculatedPrice) > 0.01;

            // Debug logging for price override workflow
            \Log::info('Sender approve - price workflow', [
                'transfer_id' => $transfer->id,
                'override_price' => $overridePrice,
                'calculated_price' => $calculatedPrice,
                'price_was_overridden' => $priceWasOverridden,
                'is_receiver_initiated' => $transfer->isReceiverInitiated(),
                'requested_by_user_id' => $transfer->requested_by_user_id,
                'source_location_id' => $transfer->source_location_id,
                'destination_location_id' => $transfer->destination_location_id,
            ]);

            if ($priceWasOverridden) {
                $updateData['override_charge_amount'] = $overridePrice;
                $updateData['price_overridden'] = true;
                $updateData['price_overridden_by_user_id'] = $request->user()->id;
                $updateData['price_overridden_at'] = now();

                // Check if receiver-initiated transfer - requires receiver approval for price override
                $isReceiverInitiated = $transfer->isReceiverInitiated();
                \Log::info('Sender approve - receiver initiated check', [
                    'transfer_id' => $transfer->id,
                    'is_receiver_initiated' => $isReceiverInitiated,
                    'will_await_price_override_approval' => $isReceiverInitiated,
                ]);

                if ($isReceiverInitiated) {
                    $updateData['awaiting_price_override_approval'] = true;
                }

                // Log price override event
                $sourceItem = $transfer->transferItems->first()->sourceItem;
                if ($sourceItem) {
                    ItemHistory::log(
                        $sourceItem,
                        'transfer_price_overridden',
                        $request->user(),
                        null,
                        "Transfer price overridden from \${$calculatedPrice} to \${$overridePrice} (Transfer #{$transfer->id})",
                        [
                            'transfer_id' => $transfer->id,
                            'calculated_price' => $calculatedPrice,
                            'override_price' => $overridePrice,
                        ]
                    );
                }
            } else {
                // Price confirmed as calculated
                $updateData['charge_amount'] = $calculatedPrice;

                // Log price confirmation event
                $sourceItem = $transfer->transferItems->first()->sourceItem;
                if ($sourceItem) {
                    ItemHistory::log(
                        $sourceItem,
                        'transfer_price_confirmed',
                        $request->user(),
                        null,
                        "Transfer price confirmed at \${$calculatedPrice} (Transfer #{$transfer->id})",
                        [
                            'transfer_id' => $transfer->id,
                            'confirmed_price' => $calculatedPrice,
                        ]
                    );
                }
            }

            $transfer->update($updateData);
            $transfer->refresh(); // Refresh to get updated values

            // Check if both parties have now approved AND no price override approval is pending
            $canProceedToApproved = $transfer->receiver_approved_at && !$transfer->awaiting_price_override_approval;

            if ($canProceedToApproved) {
                $this->transferService->finalizeFullApproval($transfer, $request->user());
            } else {
                // Only one party has approved - notify the other party that still needs to approve
                // Do NOT send this if both parties have approved (handled above)
                if (!$transfer->receiver_approved_at && $transfer->destination_location_id) {
                    $this->transferService->sendApprovalNotification($transfer, 'receiver');
                }
            }

            // Log history
            $sourceItem = $transfer->transferItems->first()->sourceItem;
            ItemHistory::log(
                $sourceItem,
                'transfer_sender_approved',
                $request->user(),
                null,
                "Sender approved transfer from {$location->name} (Transfer #{$transfer->id})",
                ['transfer_id' => $transfer->id]
            );

            DB::commit();

            // Determine success message based on transfer status and type
            if ($transfer->status === 'completed') {
                $message = 'Transfer fully approved and completed! Items have been transferred.';
            } elseif ($transfer->status === 'approved') {
                $message = 'Transfer fully approved! The receiver can now complete the transfer to receive the items.';
            } elseif ($transfer->awaiting_price_override_approval) {
                $message = 'Sender approval recorded. The receiver must approve the price change before the transfer can proceed.';
            } else {
                $message = 'Sender approval recorded. Waiting for receiver approval.';
            }

            return redirect()->route('locations.transfers.show', [$location, $transfer])
                ->with('success', $message);
        } catch (\Exception $e) {
            DB::rollBack();
            \Log::error('Failed to approve transfer (sender)', ['exception' => $e, 'transfer_id' => $transfer->id]);
            return back()->withErrors(['error' => 'Failed to approve transfer. Please try again.']);
        }
    }

    /**
     * Receiver approves their side of a transfer (dual approval workflow).
     * Used for both ad-hoc and trusted transfers that require dual approval.
     */
    public function receiverApprove(Request $request, Location $location, Transfer $transfer)
    {
        Gate::authorize('manageInventory', $location);

        if ($transfer->isReturn()) {
            return back()->withErrors(['error' => 'Accept or reject a return transfer instead of approving it.']);
        }

        if ($transfer->destination_location_id !== $location->id) {
            return back()->withErrors(['error' => 'Only the destination location can provide receiver approval.']);
        }

        // For ad-hoc transfers, ensure the other party has joined before allowing approval
        if (!$transfer->is_trusted_transfer && !$transfer->source_location_id) {
            return back()->withErrors(['error' => 'Cannot approve transfer until the sender has joined via the pairing link.']);
        }

        // Validate receipt configuration if provided
        $rules = [
            'completion_option' => 'nullable|in:merge_suggested,merge_manual,create_new',
            'merge_with_item_id' => 'nullable|exists:items,id',
            'destination_storage_location_id' => 'nullable|integer',
            'new_item_name' => 'nullable|string|max:255',
            'new_item_sku' => 'nullable|string|max:255',
            'new_item_price' => 'nullable|numeric|min:0',
            'new_item_notes' => 'nullable|string',
        ];

        $validated = $request->validate($rules);

        if (isset($validated['completion_option'])) {
            $this->transferService->validateDestinationStorageLocation(
                $location,
                $validated['completion_option'],
                isset($validated['merge_with_item_id']) ? (int) $validated['merge_with_item_id'] : null,
                isset($validated['destination_storage_location_id']) ? (int) $validated['destination_storage_location_id'] : null,
                'destination_storage_location_id'
            );
        }

        DB::beginTransaction();
        try {
            $transfer = $this->lockTransfer($transfer);

            if ($transfer->receiver_approved_at) {
                DB::rollBack();

                return back()->withErrors(['error' => 'Receiver has already approved this transfer.']);
            }

            if ($transfer->status !== 'pending') {
                DB::rollBack();

                return back()->withErrors(['error' => 'Transfer is not pending.']);
            }

            // This approval takes the stock if the sender has already approved, so check it's still there
            if ($transfer->sender_approved_at && $stockError = $this->transferService->lockAndCheckSourceStock($transfer)) {
                DB::rollBack();

                return back()->withErrors(['error' => $stockError]);
            }

            // Prepare receipt configuration data if provided
            $receiptConfig = [];
            if (isset($validated['completion_option'])) {
                $receiptConfig = [
                    'completion_option' => $validated['completion_option'],
                    'merge_with_item_id' => $validated['merge_with_item_id'] ?? null,
                    'destination_storage_location_id' => $validated['destination_storage_location_id'] ?? null,
                    'new_item_name' => $validated['new_item_name'] ?? null,
                    'new_item_sku' => $validated['new_item_sku'] ?? null,
                    'new_item_price' => $validated['new_item_price'] ?? null,
                    'new_item_notes' => $validated['new_item_notes'] ?? null,
                    'receipt_configured_at' => now(),
                    'receipt_configured_by_user_id' => $request->user()->id,
                ];
            }

            $transfer->update(array_merge([
                'receiver_approved_at' => now(),
                'receiver_approved_by_user_id' => $request->user()->id,
            ], $receiptConfig));

            // Check if both parties have now approved
            if ($transfer->sender_approved_at) {
                $this->transferService->finalizeFullApproval($transfer, $request->user());
            } else {
                // Only one party has approved - notify the other party that still needs to approve
                // Do NOT send this if both parties have approved (handled above)
                if (!$transfer->sender_approved_at && $transfer->source_location_id) {
                    $this->transferService->sendApprovalNotification($transfer, 'sender');
                }
            }

            // Log history for all items
            foreach ($transfer->transferItems as $transferItem) {
                $sourceItem = $transferItem->sourceItem;
                if ($sourceItem) {
                    ItemHistory::log(
                        $sourceItem,
                        'transfer_receiver_approved',
                        $request->user(),
                        null,
                        "Receiver approved transfer at {$location->name} (Transfer #{$transfer->id})",
                        ['transfer_id' => $transfer->id, 'transfer_item_id' => $transferItem->id]
                    );
                }
            }

            DB::commit();

            // Determine success message based on transfer status and type
            if ($transfer->status === 'completed') {
                $message = 'Transfer fully approved and completed! Items have been received.';
            } elseif ($transfer->status === 'approved') {
                $message = 'Transfer fully approved! You can now complete the transfer to receive the items.';
            } else {
                $message = 'Receiver approval recorded. Waiting for sender approval.';
            }

            return redirect()->route('locations.transfers.show', [$location, $transfer])
                ->with('success', $message);
        } catch (\Exception $e) {
            DB::rollBack();
            \Log::error('Failed to approve transfer (receiver)', ['exception' => $e, 'transfer_id' => $transfer->id]);
            return back()->withErrors(['error' => 'Failed to approve transfer. Please try again.']);
        }
    }

    /**
     * Receiver approves a price override on a receiver-initiated transfer.
     * Required when sender overrides the price on a transfer the receiver initiated.
     */
    public function approvePriceOverride(Request $request, Location $location, Transfer $transfer)
    {
        Gate::authorize('manageInventory', $location);

        if ($transfer->destination_location_id !== $location->id) {
            return back()->withErrors(['error' => 'Only the destination location can approve price overrides.']);
        }

        DB::beginTransaction();
        try {
            $transfer = $this->lockTransfer($transfer);

            if (! $transfer->awaiting_price_override_approval) {
                DB::rollBack();

                return back()->withErrors(['error' => 'This transfer does not require price override approval.']);
            }

            if ($transfer->status !== 'pending') {
                DB::rollBack();

                return back()->withErrors(['error' => 'Transfer is not pending.']);
            }

            // Approving the price takes the stock if the sender has approved, so check it's still there
            if ($transfer->sender_approved_at && $stockError = $this->transferService->lockAndCheckSourceStock($transfer)) {
                DB::rollBack();

                return back()->withErrors(['error' => $stockError]);
            }

            // Set the effective charge amount to the override amount
            // Also approve the transfer on the receiver's behalf (approving price = approving transfer)
            $updateData = [
                'price_override_approved' => true,
                'price_override_approved_by_user_id' => $request->user()->id,
                'price_override_approved_at' => now(),
                'awaiting_price_override_approval' => false,
                'charge_amount' => $transfer->override_charge_amount,
            ];

            // If receiver hasn't approved the transfer yet, do so now
            if (!$transfer->receiver_approved_at) {
                $updateData['receiver_approved_at'] = now();
                $updateData['receiver_approved_by_user_id'] = $request->user()->id;
            }

            $transfer->update($updateData);

            // Log the approval
            $sourceItem = $transfer->transferItems->first()?->sourceItem;
            if ($sourceItem) {
                ItemHistory::log(
                    $sourceItem,
                    'transfer_price_override_approved',
                    $request->user(),
                    null,
                    "Receiver approved price override of \${$transfer->override_charge_amount} (Transfer #{$transfer->id})",
                    [
                        'transfer_id' => $transfer->id,
                        'calculated_price' => $transfer->calculated_charge_amount,
                        'override_price' => $transfer->override_charge_amount,
                    ]
                );
            }

            // Refresh to get updated values
            $transfer->refresh();

            // Now check if both parties have approved and proceed
            if ($transfer->sender_approved_at && $transfer->receiver_approved_at) {
                $this->transferService->finalizeFullApproval($transfer, $request->user());
            }

            DB::commit();

            // Determine success message
            if ($transfer->status === 'completed') {
                $message = 'Price override approved and transfer completed! Items have been received.';
            } elseif ($transfer->status === 'approved') {
                $message = 'Price override approved! The transfer is now fully approved and ready to complete.';
            } else {
                $message = 'Price override approved. Waiting for remaining approvals.';
            }

            return redirect()->route('locations.transfers.show', [$location, $transfer])
                ->with('success', $message);
        } catch (\Exception $e) {
            DB::rollBack();
            \Log::error('Failed to approve price override', ['exception' => $e, 'transfer_id' => $transfer->id]);
            return back()->withErrors(['error' => 'Failed to approve price override. Please try again.']);
        }
    }

    /**
     * Receiver rejects a price override on a receiver-initiated transfer.
     * This immediately cancels the transfer.
     */
    public function rejectPriceOverride(Request $request, Location $location, Transfer $transfer)
    {
        Gate::authorize('manageInventory', $location);

        if ($transfer->destination_location_id !== $location->id) {
            return back()->withErrors(['error' => 'Only the destination location can reject price overrides.']);
        }

        if (!$transfer->awaiting_price_override_approval) {
            return back()->withErrors(['error' => 'This transfer does not require price override approval.']);
        }

        if ($transfer->status !== 'pending') {
            return back()->withErrors(['error' => 'Transfer is not pending.']);
        }

        DB::beginTransaction();
        try {
            // Record the rejection
            $transfer->update([
                'price_override_approved' => false,
                'price_override_approved_by_user_id' => $request->user()->id,
                'price_override_approved_at' => now(),
                'awaiting_price_override_approval' => false,
                'status' => 'cancelled',
            ]);

            // Log the rejection
            $sourceItem = $transfer->transferItems->first()?->sourceItem;
            if ($sourceItem) {
                ItemHistory::log(
                    $sourceItem,
                    'transfer_price_override_rejected',
                    $request->user(),
                    null,
                    "Receiver rejected price override of \${$transfer->override_charge_amount}. Transfer cancelled. (Transfer #{$transfer->id})",
                    [
                        'transfer_id' => $transfer->id,
                        'calculated_price' => $transfer->calculated_charge_amount,
                        'override_price' => $transfer->override_charge_amount,
                    ]
                );
            }

            DB::commit();

            return redirect()->route('locations.transfers.show', [$location, $transfer])
                ->with('success', 'Price override rejected. Transfer has been cancelled.');
        } catch (\Exception $e) {
            DB::rollBack();
            \Log::error('Failed to reject price override', ['exception' => $e, 'transfer_id' => $transfer->id]);
            return back()->withErrors(['error' => 'Failed to reject price override. Please try again.']);
        }
    }

    /**
     * Reject a transfer.
     */
    public function reject(Request $request, Location $location, Transfer $transfer)
    {
        Gate::authorize('manageInventory', $location);

        // Either party to a pending transfer can reject it, or global admin can reject from either side
        $isSource = $transfer->source_location_id === $location->id;
        $isDestination = $transfer->destination_location_id === $location->id;
        $isGlobalAdmin = $request->user()->isAdmin();

        if (!$isSource && !$isDestination && !$isGlobalAdmin) {
            return back()->with('error', 'You are not authorized to reject this transfer.');
        }

        // The side sending a return back withdraws it; only the other side rejects it
        if ($transfer->isReturn() && ! $isDestination && ! $isGlobalAdmin) {
            return back()->with('error', 'Only the location the items are going back to can reject a return. You can withdraw it instead.');
        }

        // Verify transfer is pending
        if ($transfer->status !== 'pending') {
            return back()->with('error', 'Transfer is not pending.');
        }

        $validated = $request->validate([
            'notes' => 'nullable|string',
        ]);

        DB::beginTransaction();
        try {
            // A return can be accepted or withdrawn at the same moment
            $transfer = $this->lockTransfer($transfer);

            if ($transfer->status !== 'pending') {
                DB::rollBack();

                return back()->with('error', 'Transfer is not pending.');
            }

            $transfer->update([
                'status' => 'rejected',
                'notes' => $validated['notes'] ?? $transfer->notes,
            ]);

            // Log history. A return transfer has no source item: log on the item the stock
            // would have gone back to.
            $firstLine = $transfer->transferItems->first();
            $historyItem = $firstLine?->sourceItem ?? $firstLine?->destinationItem;
            if ($historyItem) {
                ItemHistory::log(
                    $historyItem,
                    'transfer_rejected',
                    $request->user(),
                    null,
                    "Transfer rejected by {$location->name} (Transfer #{$transfer->id})",
                    ['transfer_id' => $transfer->id]
                );
            }

            // Send rejection notification to the counterparty location's managers
            $this->transferService->sendTransferRejectedNotification($transfer, $location);

            DB::commit();

            return redirect()->route('locations.transfers.index', $location)
                ->with('success', 'Transfer rejected.');
        } catch (\Exception $e) {
            DB::rollBack();
            \Log::error('Failed to reject transfer', ['exception' => $e, 'transfer_id' => $transfer->id]);
            return back()->with('error', 'Failed to reject transfer. Please try again.');
        }
    }

    /**
     * Cancel a transfer.
     *
     * A pending transfer is simply cancelled. A transfer both sides approved has already
     * taken the sender's stock and applied the charge, so the receiver's cancel asks for a
     * return instead: a new transfer back to the sender, which the sender accepts or rejects
     * (#231, see TransferService::requestReturn()).
     */
    public function cancel(Request $request, Location $location, Transfer $transfer)
    {
        Gate::authorize('manageInventory', $location);

        $isSource = $transfer->source_location_id === $location->id;
        $isDestination = $transfer->destination_location_id === $location->id;
        $isGlobalAdmin = $request->user()->isAdmin();

        // Destination can cancel pending requests, destination can send approved transfers
        // back, admin can do either
        $canCancel = $isGlobalAdmin
            || ($isDestination && in_array($transfer->status, ['pending', 'approved']));

        if (!$canCancel) {
            return back()->with('error', 'You cannot cancel this transfer.');
        }

        // Verify transfer is pending or approved
        if (!in_array($transfer->status, ['pending', 'approved'])) {
            return back()->with('error', 'Transfer cannot be cancelled.');
        }

        // A pending return is accepted, rejected or withdrawn; an accepted one is done
        if ($transfer->isReturn()) {
            return back()->with('error', 'A return transfer cannot be cancelled.');
        }

        DB::beginTransaction();
        try {
            $transfer = $this->lockTransfer($transfer);

            if ($transfer->status === 'approved') {
                if ($transfer->pendingReturn()) {
                    DB::rollBack();

                    return back()->with('error', 'A return for this transfer is already waiting for the sender.');
                }

                $return = $this->transferService->requestReturn($transfer, $request->user());

                DB::commit();

                return redirect()->route('locations.transfers.show', [$location, $return])
                    ->with('success', "Return requested. {$transfer->sourceLocation->name} has to accept it before the stock and any charge go back.");
            }

            if ($transfer->status !== 'pending') {
                DB::rollBack();

                return back()->with('error', 'Transfer cannot be cancelled.');
            }

            $transfer->update(['status' => 'cancelled']);

            // Log history (if source item exists - may be null for receiver-initiated transfers)
            $firstTransferItem = $transfer->transferItems->first();
            if ($firstTransferItem && $firstTransferItem->sourceItem) {
                ItemHistory::log(
                    $firstTransferItem->sourceItem,
                    'transfer_cancelled',
                    $request->user(),
                    null,
                    "Transfer cancelled by {$location->name} (Transfer #{$transfer->id})",
                    ['transfer_id' => $transfer->id]
                );
            }

            DB::commit();

            return redirect()->route('locations.transfers.index', $location)
                ->with('success', 'Transfer cancelled.');
        } catch (\Exception $e) {
            DB::rollBack();
            \Log::error('Failed to cancel transfer', ['exception' => $e, 'transfer_id' => $transfer->id]);
            return back()->with('error', 'Failed to cancel transfer. Please try again.');
        }
    }

    /**
     * The original sender accepts a return transfer: the stock goes back and the charge is
     * reversed (see TransferService::acceptReturn()). Rejecting uses reject().
     */
    public function acceptReturn(Request $request, Location $location, Transfer $transfer)
    {
        Gate::authorize('manageInventory', $location);

        if (!$transfer->isReturn()) {
            return back()->with('error', 'This transfer is not a return.');
        }

        if ($transfer->destination_location_id !== $location->id && !$request->user()->isAdmin()) {
            return back()->with('error', 'Only the location the items are going back to can accept a return.');
        }

        DB::beginTransaction();
        try {
            $transfer = $this->lockTransfer($transfer);

            if ($transfer->status !== 'pending') {
                DB::rollBack();

                return back()->with('error', 'This return is no longer pending.');
            }

            $this->transferService->acceptReturn($transfer, $request->user());

            DB::commit();

            return redirect()->route('locations.transfers.show', [$location, $transfer])
                ->with('success', 'Return accepted. The stock is back in your inventory and any charge was reversed.');
        } catch (ReturnNotAcceptableException $e) {
            DB::rollBack();

            return back()->with('error', $e->getMessage());
        } catch (\Exception $e) {
            DB::rollBack();
            \Log::error('Failed to accept return transfer', ['exception' => $e, 'transfer_id' => $transfer->id]);
            return back()->with('error', 'Failed to accept the return. Please try again.');
        }
    }

    /**
     * The receiver withdraws a return the original sender hasn't answered yet (see
     * TransferService::withdrawReturn()).
     */
    public function withdrawReturn(Request $request, Location $location, Transfer $transfer)
    {
        Gate::authorize('manageInventory', $location);

        if (! $transfer->isReturn()) {
            return back()->with('error', 'This transfer is not a return.');
        }

        if ($transfer->source_location_id !== $location->id && ! $request->user()->isAdmin()) {
            return back()->with('error', 'Only the location that asked for a return can withdraw it.');
        }

        DB::beginTransaction();
        try {
            $transfer = $this->lockTransfer($transfer);

            if ($transfer->status !== 'pending') {
                DB::rollBack();

                return back()->with('error', 'This return is no longer pending.');
            }

            $this->transferService->withdrawReturn($transfer, $request->user());

            DB::commit();

            return redirect()->route('locations.transfers.show', [$location, $transfer->return_of_transfer_id])
                ->with('success', 'Return withdrawn. You can complete this transfer as usual.');
        } catch (\Exception $e) {
            DB::rollBack();
            \Log::error('Failed to withdraw return transfer', ['exception' => $e, 'transfer_id' => $transfer->id]);

            return back()->with('error', 'Failed to withdraw the return. Please try again.');
        }
    }

    /**
     * Re-read the transfer with its row locked. Call it first inside the transaction and
     * check the transfer's state on what it returns: a second approval of the same
     * transfer then waits for this one to commit and sees its changes, instead of acting
     * on the state both requests read before either had approved.
     */
    private function lockTransfer(Transfer $transfer): Transfer
    {
        return Transfer::lockForUpdate()->findOrFail($transfer->id);
    }
}
