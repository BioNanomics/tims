<?php

namespace App\Http\Controllers;

use App\Models\Item;
use App\Models\ItemCheckout;
use App\Models\ItemHistory;
use App\Models\Location;
use App\Models\Transfer;
use App\Models\TransferItem;
use App\Services\TransferService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;

class TransferCompletionController extends Controller
{
    public function __construct(
        protected TransferService $transferService
    ) {}

    /**
     * Show the receipt configuration page for a transfer.
     */
    public function configureReceipt(Location $location, Transfer $transfer): Response|\Illuminate\Http\RedirectResponse
    {
        Gate::authorize('manageInventory', $location);

        // Must involve this location
        $involvesLocation = $transfer->source_location_id === $location->id
            || $transfer->destination_location_id === $location->id;
        if (! $involvesLocation) {
            abort(403, 'This transfer does not involve your location.');
        }

        $transfer->load([
            'sourceLocation',
            'destinationLocation',
            'requestedBy.locations',
            'approvedBy',
            'senderApprovedBy',
            'receiverApprovedBy',
            'transferItems.sourceItem',
            'transferItems.mergeWithItem',
        ]);

        $isDestination = $transfer->destination_location_id === $location->id;
        $isGlobalAdmin = auth()->user()->isAdmin();

        // Only destination (or admin) can configure receipt
        if (! $isDestination && ! $isGlobalAdmin) {
            abort(403, 'Only the destination location can configure receipt settings.');
        }

        // Do not allow on terminal states
        if (in_array($transfer->status, ['completed', 'cancelled', 'rejected'])) {
            return redirect()->route('locations.transfers.show', [$location, $transfer])
                ->with('info', 'This transfer is not configurable in its current state.');
        }

        // For ad-hoc transfers, enforce workflow constraints
        if (! $transfer->is_trusted_transfer) {
            // Check if sender has joined
            if (! $transfer->source_location_id) {
                return redirect()->route('locations.transfers.show', [$location, $transfer])
                    ->with('info', 'Waiting for the sender to join via the pairing link. You can configure receipt settings after they join.');
            }

            // Check if any source items exist
            $hasSourceItems = $transfer->transferItems->contains(fn ($ti) => $ti->source_item_id !== null);
            if (! $hasSourceItems) {
                return redirect()->route('locations.transfers.show', [$location, $transfer])
                    ->with('info', 'Waiting for the sender to select items. You can configure receipt settings after they select items.');
            }

            // Determine if this is sender-initiated or receiver-initiated
            $isSenderInitiated = false;
            if ($transfer->requestedBy && $transfer->requestedBy->locations) {
                if ($transfer->source_location_id) {
                    $isSenderInitiated = $transfer->requestedBy->locations->contains('id', $transfer->source_location_id);
                }
            }

            // For receiver-initiated transfers, sender must have approved before receiver can configure
            if (! $isSenderInitiated && ! $transfer->sender_approved_at) {
                return redirect()->route('locations.transfers.show', [$location, $transfer])
                    ->with('info', 'Waiting for the sender to approve. You can configure receipt settings after they approve.');
            }
        }

        // Get all destination items for manual selection (with vendor item numbers for search)
        $destinationItems = $this->getDestinationItemsWithVendors($location->id);

        // Build per-item data with suggested matches
        $itemsWithSuggestions = [];
        foreach ($transfer->transferItems as $transferItem) {
            $sourceItem = $transferItem->sourceItem;
            $suggestedMatch = null;

            if ($sourceItem) {
                // Find suggested match for this specific item
                $matchedItems = Item::findMatchesFor($sourceItem, $location->id);
                if ($matchedItems->isNotEmpty()) {
                    $best = $matchedItems->first();
                    if ($best->confidence >= 50) {
                        $suggestedMatch = [
                            'id' => $best->id,
                            'name' => $best->name,
                            'sku' => $best->sku,
                            'quantity_on_hand' => $best->quantity_on_hand,
                            'confidence' => $best->confidence,
                            'price' => $best->price,
                        ];
                    }
                }
            }

            $itemsWithSuggestions[] = [
                'id' => $transferItem->id,
                'source_item_id' => $transferItem->source_item_id,
                'source_item' => $sourceItem ? [
                    'id' => $sourceItem->id,
                    'name' => $sourceItem->name,
                    'sku' => $sourceItem->sku,
                    'price' => $sourceItem->price,
                ] : null,
                'quantity' => $transferItem->quantity,
                'quantity_approved' => $transferItem->quantity_approved,
                // Existing configuration (if any)
                'completion_option' => $transferItem->completion_option,
                'merge_with_item_id' => $transferItem->merge_with_item_id,
                'destination_storage_location_id' => $transferItem->destination_storage_location_id,
                'merge_with_item' => $transferItem->mergeWithItem ? [
                    'id' => $transferItem->mergeWithItem->id,
                    'name' => $transferItem->mergeWithItem->name,
                    'sku' => $transferItem->mergeWithItem->sku,
                ] : null,
                'new_item_name' => $transferItem->new_item_name,
                'new_item_sku' => $transferItem->new_item_sku,
                'new_item_price' => $transferItem->new_item_price,
                'new_item_notes' => $transferItem->new_item_notes,
                'receipt_configured_at' => $transferItem->receipt_configured_at,
                // Suggested match for this item
                'suggested_match' => $suggestedMatch,
            ];
        }

        // Add join_url to transfer if it has a join_token
        $transferData = $transfer->toArray();
        if ($transfer->join_token) {
            $transferData['join_url'] = $transfer->getJoinUrl();
        }

        // For backward compatibility, also pass the first item's data as sourceItem/suggestedMatch
        $firstItem = $itemsWithSuggestions[0] ?? null;

        return Inertia::render('Locations/Transfers/ConfigureReceipt', [
            'location' => $location,
            'transfer' => $transferData,
            'destinationItems' => $destinationItems,
            // Per-item data for multi-item support
            'transferItems' => $itemsWithSuggestions,
            // Legacy single-item props for backward compatibility
            'suggestedMatch' => $firstItem['suggested_match'] ?? null,
            'sourceItem' => $firstItem['source_item'] ?? null,
        ]);
    }

    /**
     * Get suggested item matches for a source item at the destination location.
     * Used when pre-configuring receipt options during transfer creation.
     */
    public function getSuggestedMatches(Request $request, Location $location)
    {
        Gate::authorize('manageInventory', $location);

        $validated = $request->validate([
            'source_item_id' => 'required|exists:items,id',
        ]);

        $sourceItem = Item::findOrFail($validated['source_item_id']);

        // Find potential matches with confidence scoring
        $matchedItems = Item::findMatchesFor($sourceItem, $location->id);

        $suggestedMatch = null;
        $destinationItems = [];

        // Get the best match (highest confidence)
        if ($matchedItems->isNotEmpty()) {
            $bestMatch = $matchedItems->first();
            // Only suggest if confidence is >= 50
            if ($bestMatch->confidence >= 50) {
                $suggestedMatch = [
                    'id' => $bestMatch->id,
                    'name' => $bestMatch->name,
                    'sku' => $bestMatch->sku,
                    'quantity_on_hand' => $bestMatch->quantity_on_hand,
                    'confidence' => $bestMatch->confidence,
                    'price' => $bestMatch->price,
                ];
            }
        }

        // Get all destination items for manual selection (with vendor item numbers for search)
        $destinationItems = $this->getDestinationItemsWithVendors($location->id);

        return response()->json([
            'suggestedMatch' => $suggestedMatch,
            'destinationItems' => $destinationItems,
            'sourceItem' => [
                'id' => $sourceItem->id,
                'name' => $sourceItem->name,
                'sku' => $sourceItem->sku,
                'price' => $sourceItem->price,
                'notes' => $sourceItem->notes,
            ],
        ]);
    }

    /**
     * Complete a transfer (receive items at destination).
     * Also allows receiver to configure merge settings while transfer is still pending (after receiver approval).
     */
    public function complete(Request $request, Location $location, Transfer $transfer)
    {
        Gate::authorize('manageInventory', $location);

        $isGlobalAdmin = $request->user()->isAdmin();
        $isDestination = $transfer->destination_location_id === $location->id;

        // Only destination can complete, unless global admin
        if (! $isDestination && ! $isGlobalAdmin) {
            return back()->withErrors(['error' => 'Only the destination location can complete transfers.']);
        }

        // A return goes back into the sender's original items when accepted; it's never completed here
        if ($transfer->isReturn()) {
            return back()->withErrors(['error' => 'Accept or reject a return transfer instead of completing it.']);
        }

        // While the sender decides on a return, the items may still go back
        if ($transfer->pendingReturn()) {
            return back()->withErrors(['error' => 'This transfer has a return waiting for the sender. You can complete it if they reject the return.']);
        }

        // Scenarios for configuring receipt settings:
        // 1. Transfer is approved (both parties approved) - complete the transfer
        // 2. Transfer is pending but receiver has approved - save merge settings for later completion
        // 3. For SENDER-INITIATED transfers: receiver can configure before approving (parallel workflow)
        //    - Sender-initiated: source_location_id is set initially, destination_location_id is null (awaiting receiver)
        //    - In this case, receiver can configure as soon as source item exists
        // 4. For RECEIVER-INITIATED transfers: receiver can only configure AFTER sender approves (sequential workflow)
        //    - Receiver-initiated: destination_location_id is set initially, source_location_id is null (awaiting sender)
        //    - In this case, receiver must wait for sender_approved_at before configuring

        $receiverHasApproved = $transfer->receiver_approved_at !== null;
        $sourceItem = $transfer->transferItems->first()?->sourceItem;
        $isPendingWithReceiverApproval = $transfer->status === 'pending' && $receiverHasApproved;
        $isApprovedAndReadyToComplete = $transfer->status === 'approved';

        // Determine if this is sender-initiated or receiver-initiated
        $transfer->load('requestedBy.locations');
        $isSenderInitiated = false;
        if ($transfer->requestedBy && $transfer->requestedBy->locations) {
            if ($transfer->source_location_id) {
                $isSenderInitiated = $transfer->requestedBy->locations->contains('id', $transfer->source_location_id);
            } elseif ($transfer->destination_location_id) {
                // If source is null but destination is set, it's receiver-initiated
                $isSenderInitiated = false;
            }
        }

        // For sender-initiated: allow configuration as soon as source item exists (parallel workflow)
        // For receiver-initiated: only allow configuration after sender approves (sequential workflow)
        $isPendingWithSourceItem = $transfer->status === 'pending' && $sourceItem && (
            ($isSenderInitiated) ||
            (! $isSenderInitiated && $transfer->sender_approved_at)
        );

        if (! $isApprovedAndReadyToComplete && ! $isPendingWithReceiverApproval && ! $isPendingWithSourceItem) {
            if (! $isSenderInitiated && ! $transfer->sender_approved_at && $sourceItem) {
                return back()->withErrors(['error' => 'You must wait for the sender to approve before configuring receipt settings.']);
            }

            return back()->withErrors(['error' => 'Transfer must have a source item before you can configure receipt settings.']);
        }

        // Log the incoming request data for debugging
        \Log::info('Transfer completion request', [
            'transfer_id' => $transfer->id,
            'request_data' => $request->all(),
        ]);

        // Check if this is a multi-item request (items array) or legacy single-item request
        $isMultiItem = $request->has('items') && is_array($request->input('items'));

        if ($isMultiItem) {
            // Multi-item validation
            $rules = [
                'items' => 'required|array|min:1',
                'items.*.transfer_item_id' => 'required|exists:transfer_items,id',
                'items.*.completion_option' => 'required|in:merge_suggested,merge_manual,create_new',
                'items.*.merge_with_item_id' => 'nullable|exists:items,id',
                'items.*.destination_storage_location_id' => 'nullable|integer',
                'items.*.new_item_name' => 'nullable|string|max:255',
                'items.*.new_item_sku' => 'nullable|string|max:255',
                'items.*.new_item_price' => 'nullable|numeric|min:0',
                'items.*.new_item_notes' => 'nullable|string',
            ];

            $validated = $request->validate($rules);

            // Validate each item's configuration
            foreach ($validated['items'] as $index => $itemConfig) {
                $option = $itemConfig['completion_option'];
                if (in_array($option, ['merge_suggested', 'merge_manual']) && empty($itemConfig['merge_with_item_id'])) {
                    return back()->withErrors(["items.{$index}.merge_with_item_id" => 'You must select an item to merge with.']);
                }
                if ($option === 'create_new' && empty($itemConfig['new_item_name'])) {
                    return back()->withErrors(["items.{$index}.new_item_name" => 'You must provide a name for the new item.']);
                }

                $this->transferService->validateDestinationStorageLocation(
                    $location,
                    $option,
                    isset($itemConfig['merge_with_item_id']) ? (int) $itemConfig['merge_with_item_id'] : null,
                    isset($itemConfig['destination_storage_location_id']) ? (int) $itemConfig['destination_storage_location_id'] : null,
                    "items.{$index}.destination_storage_location_id"
                );
            }
        } else {
            // Legacy single-item validation
            // For backward compatibility: infer completion_option from create_new_item if not provided
            $hasCompletionOption = $request->has('completion_option');
            $createNewItem = $request->input('create_new_item') === true || $request->input('create_new_item') === '1' || $request->input('create_new_item') === 1;
            $hasMergeItem = $request->filled('merge_with_item_id');

            // Infer completion_option for backward compatibility
            if (! $hasCompletionOption) {
                if ($createNewItem) {
                    $request->merge(['completion_option' => 'create_new']);
                } elseif ($hasMergeItem) {
                    $request->merge(['completion_option' => 'merge_manual']);
                }
            }

            $rules = [
                'completion_option' => 'required|in:merge_suggested,merge_manual,create_new',
                'merge_with_item_id' => [
                    'nullable',
                    'exists:items,id',
                    function ($attribute, $value, $fail) use ($request) {
                        $option = $request->input('completion_option');
                        if (in_array($option, ['merge_suggested', 'merge_manual']) && ! $value) {
                            $fail('You must select an item to merge with.');
                        }
                    },
                ],
                'create_new_item' => 'nullable|boolean',
                'destination_storage_location_id' => 'nullable|integer',
            ];

            // Only validate new item fields if creating a new item
            if ($createNewItem) {
                $rules['new_item_name'] = 'nullable|string|max:255';
                $rules['new_item_sku'] = 'nullable|string|max:255';
                $rules['new_item_price'] = 'nullable|numeric|min:0';
                $rules['new_item_notes'] = 'nullable|string';
            }

            $validated = $request->validate($rules);

            $this->transferService->validateDestinationStorageLocation(
                $location,
                $validated['completion_option'],
                isset($validated['merge_with_item_id']) ? (int) $validated['merge_with_item_id'] : null,
                isset($validated['destination_storage_location_id']) ? (int) $validated['destination_storage_location_id'] : null,
                'destination_storage_location_id'
            );

            // Convert legacy format to items array for unified processing
            $firstTransferItem = $transfer->transferItems->first();
            if ($firstTransferItem) {
                $validated['items'] = [[
                    'transfer_item_id' => $firstTransferItem->id,
                    'completion_option' => $validated['completion_option'],
                    'merge_with_item_id' => $validated['merge_with_item_id'] ?? null,
                    'destination_storage_location_id' => $validated['destination_storage_location_id'] ?? null,
                    'new_item_name' => $validated['new_item_name'] ?? null,
                    'new_item_sku' => $validated['new_item_sku'] ?? null,
                    'new_item_price' => $validated['new_item_price'] ?? null,
                    'new_item_notes' => $validated['new_item_notes'] ?? null,
                ]];
            }
        }

        // If transfer is still pending (not yet approved by both parties), save the merge settings
        // For receiver-initiated ad-hoc transfers where sender has approved, also auto-approve as receiver
        if ($isPendingWithReceiverApproval || $isPendingWithSourceItem) {
            DB::beginTransaction();
            try {
                // Save per-item receipt configuration
                foreach ($validated['items'] as $itemConfig) {
                    $transferItem = TransferItem::find($itemConfig['transfer_item_id']);
                    if ($transferItem && $transferItem->transfer_id === $transfer->id) {
                        $transferItem->update([
                            'completion_option' => $itemConfig['completion_option'],
                            'merge_with_item_id' => $itemConfig['merge_with_item_id'] ?? null,
                            'destination_storage_location_id' => $itemConfig['destination_storage_location_id'] ?? null,
                            'new_item_name' => $itemConfig['new_item_name'] ?? null,
                            'new_item_sku' => $itemConfig['new_item_sku'] ?? null,
                            'new_item_price' => $itemConfig['new_item_price'] ?? null,
                            'new_item_notes' => $itemConfig['new_item_notes'] ?? null,
                            'receipt_configured_at' => now(),
                        ]);
                    }
                }

                // Update transfer-level receipt configuration timestamp
                $transferUpdateData = [
                    'receipt_configured_at' => now(),
                    'receipt_configured_by_user_id' => $request->user()->id,
                ];

                // For receiver-initiated ad-hoc transfers: if sender has approved and receiver hasn't,
                // auto-approve as receiver when saving receipt settings (combine config + approve into one step)
                $shouldAutoApproveAsReceiver = ! $transfer->is_trusted_transfer &&
                    ! $isSenderInitiated &&
                    $transfer->sender_approved_at &&
                    ! $transfer->receiver_approved_at;

                if ($shouldAutoApproveAsReceiver) {
                    $transferUpdateData['receiver_approved_at'] = now();
                    $transferUpdateData['receiver_approved_by_user_id'] = $request->user()->id;
                }

                $transfer->update($transferUpdateData);

                // Check if transfer is now fully approved (both parties approved)
                $transfer->refresh();
                $nowFullyApproved = $transfer->sender_approved_at && $transfer->receiver_approved_at;

                if ($nowFullyApproved) {
                    if ($stockError = $this->transferService->lockAndCheckSourceStock($transfer)) {
                        DB::rollBack();

                        return back()->withErrors(['error' => $stockError]);
                    }

                    // Update status to approved and set quantity_approved so the completion logic can run
                    $totalQuantity = $transfer->transferItems->sum('quantity');
                    $transfer->update([
                        'status' => 'approved',
                        'quantity_approved' => $totalQuantity,
                        'approved_by_user_id' => $request->user()->id,
                    ]);

                    // Update transfer items with approved quantity
                    foreach ($transfer->transferItems as $transferItem) {
                        $transferItem->update([
                            'quantity_approved' => $transferItem->quantity,
                        ]);
                    }

                    // Refresh to get updated status
                    $transfer->refresh();

                    // Adjust inventory now that transfer is approved (for permanent transfers).
                    // This is needed because the auto-approve-as-receiver path bypasses the
                    // normal approval flow that would have called adjustInventoryOnApproval.
                    $this->transferService->adjustInventoryOnApproval($transfer, $request->user());

                    // Note: Trust charge is handled during the completion step below
                    // (it checks trust_relationship_transaction_id before applying).

                    DB::commit();

                    // Proceed to complete the transfer immediately
                    // (fall through to the completion logic below by not returning here)
                } else {
                    DB::commit();

                    // Different success messages based on approval status
                    $itemCount = count($validated['items']);
                    $itemText = $itemCount > 1 ? "for {$itemCount} items" : '';
                    if ($receiverHasApproved) {
                        $message = "Receipt settings saved{$itemText}. Transfer will be completed automatically when the sender approves.";
                    } else {
                        $message = "Receipt settings saved{$itemText}. You can now approve the transfer when ready.";
                    }

                    return redirect()->route('locations.transfers.show', [$location, $transfer])
                        ->with('success', $message);
                }
            } catch (\Exception $e) {
                DB::rollBack();
                \Log::error('Failed to save receipt settings', ['exception' => $e, 'transfer_id' => $transfer->id]);

                return back()->withErrors(['error' => 'Failed to save receipt settings. Please try again.']);
            }
        }

        // Transfer is approved - proceed with actual completion
        // Always use destination location for item creation, not the viewing location
        $destinationLocation = $transfer->destinationLocation;

        DB::beginTransaction();
        try {
            $totalTransferValue = 0;
            $itemsProcessed = 0;

            // Build a map of transfer_item_id to config from validated items
            $itemConfigMap = collect($validated['items'])->keyBy('transfer_item_id');

            // Process each transfer item
            foreach ($transfer->transferItems as $transferItem) {
                $sourceItem = $transferItem->sourceItem;
                if (! $sourceItem) {
                    continue; // No source item was ever chosen (shouldn't happen for approved transfers)
                }

                // Get config for this item - from request or from stored per-item config
                $itemConfig = $itemConfigMap->get($transferItem->id);
                $completionOption = $itemConfig['completion_option'] ?? $transferItem->completion_option;
                $mergeWithItemId = $itemConfig['merge_with_item_id'] ?? $transferItem->merge_with_item_id;
                $destinationStorageLocationId = $itemConfig['destination_storage_location_id']
                    ?? $transferItem->destination_storage_location_id
                    ?? $transfer->destination_storage_location_id;
                $newItemName = $itemConfig['new_item_name'] ?? $transferItem->new_item_name;
                $newItemSku = $itemConfig['new_item_sku'] ?? $transferItem->new_item_sku;
                $newItemPrice = $itemConfig['new_item_price'] ?? $transferItem->new_item_price;
                $newItemNotes = $itemConfig['new_item_notes'] ?? $transferItem->new_item_notes;

                $quantityApproved = $transferItem->quantity_approved ?? $transferItem->quantity;
                $isLoan = $transferItem->isLoan();

                // For permanent transfers, quantity was already reduced from source item at approval stage
                // (when transfer went through normal approval workflow).
                // However, if transfer was created directly as approved (e.g., in tests), the approval
                // timestamps won't be set, so we need to adjust inventory here as a fallback.
                // For loans, we do NOT reduce quantity_on_hand - the item stays at source
                // but will be tracked as "checked out" via ItemCheckout (created below if needed).
                $needsInventoryAdjustment = ! $isLoan &&
                    (! $transfer->sender_approved_at && ! $transfer->receiver_approved_at);

                if ($needsInventoryAdjustment) {
                    $this->transferService->takeOutgoingStock($sourceItem, $transferItem, $quantityApproved, 'Transferred to '.$destinationLocation->name);
                }

                $isCreateNew = $completionOption === 'create_new';
                $destinationItem = null;

                // A new item arrives without a storage location.
                if ($isCreateNew) {
                    $destinationStorageLocationId = null;
                }

                if ($isCreateNew) {
                    // Create new item at destination using provided or source item data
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

                    $this->transferService->copyCatalogLinks($sourceItem, $destinationItem);

                    // Update transfer item with item names for traceability
                    $transferItem->update([
                        'destination_item_id' => $destinationItem->id,
                        'destination_storage_location_id' => $destinationStorageLocationId,
                        'merged' => false,
                        'source_item_name' => $sourceItem->name,
                        'destination_item_name' => null, // New item, name is in the item record
                    ]);

                    // Log history for new item
                    ItemHistory::log(
                        $destinationItem,
                        'created',
                        $request->user(),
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

                    // Merge quantities (at the chosen storage location, if any)
                    $this->transferService->placeReceivedStock($destinationItem, $quantityApproved, $destinationStorageLocationId, 'Merged from transfer');

                    // Update transfer item with item names for traceability
                    $transferItem->update([
                        'destination_item_id' => $destinationItem->id,
                        'destination_storage_location_id' => $destinationStorageLocationId,
                        'merged' => true,
                        'source_item_name' => $sourceItem->name,
                        'destination_item_name' => $destinationItem->name,
                    ]);

                    // Log history for merged item
                    ItemHistory::log(
                        $destinationItem,
                        'merged',
                        $request->user(),
                        $quantityApproved,
                        "Merged from transfer from {$transfer->sourceLocation->name} (Transfer #{$transfer->id})",
                        ['transfer_id' => $transfer->id, 'source_item_id' => $sourceItem->id]
                    );
                }

                // For loan transfers, create ItemCheckout records at both source and destination
                // (a deleted source item can't have one; the transfer itself still tracks the loan)
                if ($isLoan && ! $sourceItem->trashed()) {
                    // Source checkout: track items loaned to destination
                    $sourceCheckout = $sourceItem->checkouts()->create([
                        'user_id' => $request->user()->id,
                        'borrowing_location_id' => $destinationLocation->id,
                        'transfer_item_id' => $transferItem->id,
                        'storage_location_id' => $this->transferService->outgoingStorageLocationId($sourceItem, $transferItem),
                        'quantity' => $quantityApproved,
                        'checked_out_at' => now(),
                        'expected_return_at' => $transferItem->expected_return_at,
                        'notes' => "Loan transfer #{$transfer->id} to {$destinationLocation->name}",
                    ]);

                    // Log history for the source checkout
                    ItemHistory::log(
                        $sourceItem,
                        'checkout',
                        $request->user(),
                        -$quantityApproved,
                        "Loan to {$destinationLocation->name} (Transfer #{$transfer->id})",
                        ['checkout_id' => $sourceCheckout->id, 'transfer_id' => $transfer->id]
                    );
                }

                if ($isLoan) {
                    // Destination checkout: indicate items need to be returned to source
                    // This is a tracking-only checkout - it doesn't reduce available quantity
                    if ($destinationItem) {
                        $destCheckout = $destinationItem->checkouts()->create([
                            'user_id' => $request->user()->id,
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
                            $request->user(),
                            0, // No quantity change - tracking only
                            "Borrowed from {$transfer->sourceLocation->name} (Transfer #{$transfer->id}) - tracking only",
                            ['checkout_id' => $destCheckout->id, 'transfer_id' => $transfer->id, 'is_tracking_only' => true]
                        );
                    }
                }

                // Log history for source item
                // Only log quantity change if inventory was actually adjusted at completion
                // (i.e., if it wasn't already adjusted at approval stage)
                $quantityChange = $needsInventoryAdjustment ? -$quantityApproved : 0;
                ItemHistory::log(
                    $sourceItem,
                    'transferred',
                    $request->user(),
                    $quantityChange,
                    "Transferred to {$destinationLocation->name} (Transfer #{$transfer->id})",
                    ['transfer_id' => $transfer->id]
                );

                // Same per-line rule as Transfer::calculateTotalValue(): loans are never charged.
                $totalTransferValue += $transferItem->chargeableValue();
                $itemsProcessed++;
            }

            // Update transfer status
            $transfer->update([
                'status' => 'completed',
                'completed_at' => now(),
            ]);

            // Handle balance updates for total transfer value
            // Skip if charge was already applied at approval time
            if (! $transfer->trust_relationship_transaction_id) {
                $this->transferService->applyCompletionTrustCharge($transfer, $request->user(), $totalTransferValue, $itemsProcessed);
            }

            DB::commit();

            $itemText = $itemsProcessed > 1 ? "{$itemsProcessed} items" : '1 item';

            return redirect()->route('locations.transfers.show', [$location, $transfer])
                ->with('success', "Transfer completed successfully. {$itemText} transferred.");
        } catch (\Exception $e) {
            DB::rollBack();
            \Log::error('Failed to complete transfer', ['exception' => $e, 'transfer_id' => $transfer->id]);

            return back()->withErrors(['error' => 'Failed to complete transfer. Please try again.']);
        }
    }

    /**
     * Return a loaned item.
     */
    public function returnLoan(Request $request, Location $location, Transfer $transfer)
    {
        Gate::authorize('manageInventory', $location);

        // Must involve this location, so another location can't return someone else's loan
        $involvesLocation = $transfer->source_location_id === $location->id
            || $transfer->destination_location_id === $location->id;
        if (! $involvesLocation) {
            abort(403, 'This transfer does not involve your location.');
        }

        // A return of a cancelled loan isn't a loan itself: there's nothing to give back
        if ($transfer->isReturn()) {
            return back()->withErrors(['error' => 'This transfer is a return, so it has no loan to give back.']);
        }

        // Verify this transfer has loan items
        if (! $transfer->hasLoanItems()) {
            return back()->withErrors(['error' => 'This is not a loan transfer.']);
        }

        // Verify transfer is completed
        if ($transfer->status !== 'completed') {
            return back()->withErrors(['error' => 'Transfer must be completed before return.']);
        }

        DB::beginTransaction();
        try {
            // With the new loan behavior:
            // - Source quantity was NOT reduced when loaned (items tracked via checkout)
            // - Destination quantity WAS added (they had physical possession)
            // On return:
            // - Source: No quantity adjustment needed (checkout will be marked returned)
            // - Destination: Reduce quantity (they no longer have the items)

            // Lock the loan lines not yet returned, so a repeated or concurrent request
            // (or a return already made from the checkout page) can't remove stock twice.
            $unreturnedLoanItems = $transfer->transferItems()
                ->where('transfer_type', 'loan')
                ->whereNull('actual_return_at')
                ->lockForUpdate()
                ->get();

            if ($unreturnedLoanItems->isEmpty()) {
                DB::rollBack();

                return back()->withErrors(['error' => 'Loan has already been returned.']);
            }

            $returnedAny = false;
            foreach ($unreturnedLoanItems as $transferItem) {
                // Safety net for loans returned before #332 was fixed: the checkouts are
                // already returned but the line never got its return date. Record the date
                // instead of removing the borrower's stock a second time.
                $checkoutReturns = ItemCheckout::where('transfer_item_id', $transferItem->id)->pluck('returned_at');
                if ($checkoutReturns->isNotEmpty() && $checkoutReturns->every(fn ($returnedAt) => $returnedAt !== null)) {
                    $transferItem->update(['actual_return_at' => $checkoutReturns->max()]);

                    continue;
                }

                $returnedAny = true;
                $sourceItem = $transferItem->sourceItem;
                $destinationItem = $transferItem->destinationItem;
                $quantity = $transferItem->quantity_approved ?? $transferItem->quantity;

                // Remove from destination (they're returning the physical items)
                if ($destinationItem) {
                    $destinationItem->adjustQuantity(-$quantity, 'Loan returned to '.$transfer->sourceLocation->name);
                }

                // Mark all checkouts associated with this transfer item as returned
                $checkouts = ItemCheckout::where('transfer_item_id', $transferItem->id)
                    ->whereNull('returned_at')
                    ->get();

                foreach ($checkouts as $checkout) {
                    $checkout->markAsReturned();

                    // Log checkout return history for the item
                    $item = $checkout->item;
                    if ($item) {
                        ItemHistory::log(
                            $item,
                            'checkin',
                            $request->user(),
                            $quantity,
                            "Loan returned (Transfer #{$transfer->id})",
                            ['checkout_id' => $checkout->id, 'transfer_id' => $transfer->id]
                        );
                    }
                }

                // Log history for source item
                if ($sourceItem) {
                    ItemHistory::log(
                        $sourceItem,
                        'loan_returned',
                        $request->user(),
                        $quantity,
                        "Loan returned from {$transfer->destinationLocation->name}",
                        ['transfer_id' => $transfer->id, 'transfer_item_id' => $transferItem->id]
                    );
                }

                $transferItem->update(['actual_return_at' => now()]);
            }

            DB::commit();

            if (! $returnedAny) {
                return back()->withErrors(['error' => 'Loan has already been returned.']);
            }

            return redirect()->route('locations.transfers.show', [$location, $transfer])
                ->with('success', 'Loan returned successfully.');
        } catch (\Exception $e) {
            DB::rollBack();
            \Log::error('Failed to return loan', ['exception' => $e, 'transfer_id' => $transfer->id]);

            return back()->withErrors(['error' => 'Failed to return loan. Please try again.']);
        }
    }

    /**
     * Get destination items with vendor item numbers and SKUs for searchable dropdown.
     */
    protected function getDestinationItemsWithVendors(int $locationId): array
    {
        return Item::where('location_id', $locationId)
            ->with(['vendors', 'storageLocations'])
            ->orderBy('name')
            ->get()
            ->map(function ($item) {
                $vendorItemNumbers = $item->vendors->flatMap(function ($vendor) {
                    return array_filter([$vendor->pivot->item_number, $vendor->pivot->vendor_sku]);
                })->values()->toArray();

                return [
                    'id' => $item->id,
                    'name' => $item->name,
                    'sku' => $item->sku,
                    'quantity_on_hand' => $item->quantity_on_hand,
                    'price' => $item->price,
                    'vendor_item_numbers' => $vendorItemNumbers,
                    // For items tracked per storage location: where merged stock can go.
                    ...$item->storageLocationChoicePayload(),
                ];
            })->toArray();
    }
}
