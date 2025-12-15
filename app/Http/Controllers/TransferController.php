<?php

namespace App\Http\Controllers;

use App\Models\Item;
use App\Models\ItemHistory;
use App\Models\Location;
use App\Models\Transfer;
use App\Models\TransferItem;
use App\Models\TrustAccount;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;

class TransferController extends Controller
{
    /**
     * Display a listing of transfers for a location.
     */
    public function index(Request $request, Location $location): Response
    {
        Gate::authorize('view', $location);

        $query = Transfer::query()
            ->where(function ($q) use ($location) {
                $q->where('source_location_id', $location->id)
                  ->orWhere('destination_location_id', $location->id);
            })
            ->with(['sourceLocation', 'destinationLocation', 'requestedBy', 'approvedBy', 'transferItems.sourceItem']);

        // Filter by status
        if ($request->filled('status')) {
            $query->where('status', $request->input('status'));
        }

        // Filter by type
        if ($request->filled('type')) {
            $query->where('transfer_type', $request->input('type'));
        }

        // Filter by direction
        if ($request->filled('direction')) {
            if ($request->input('direction') === 'outgoing') {
                $query->where('source_location_id', $location->id);
            } elseif ($request->input('direction') === 'incoming') {
                $query->where('destination_location_id', $location->id);
            }
        }

        $transfers = $query->orderBy('created_at', 'desc')->paginate(20);

        return Inertia::render('Locations/Transfers/Index', [
            'location' => $location,
            'transfers' => $transfers,
            'filters' => $request->only(['status', 'type', 'direction']),
        ]);
    }

    /**
     * Show the form for creating a new transfer.
     */
    public function create(Request $request, Location $location): Response
    {
        Gate::authorize('manageInventory', $location);

        // Get items from this location (for outgoing transfers)
        $items = $location->items()->orderBy('name')->get();

        // Get trusted locations (where we can send/request transfers with auto-approval)
        $outgoingTrusted = $location->outgoingTrustRequests()
            ->where('status', 'approved')
            ->with('requestedLocation')
            ->get()
            ->pluck('requestedLocation');

        $incomingTrusted = $location->incomingTrustRequests()
            ->where('status', 'approved')
            ->with('requesterLocation')
            ->get()
            ->pluck('requesterLocation');

        // Only return trusted locations - ad-hoc transfers use pairing code flow
        $trustedLocations = $outgoingTrusted->merge($incomingTrusted)
            ->unique('id')
            ->map(fn ($loc) => ['id' => $loc->id, 'name' => $loc->name])
            ->values();

        // Check for pre-selected item (when coming from item show page)
        $preselectedItemId = null;
        if ($request->has('item_id')) {
            $itemId = (int) $request->query('item_id');
            // Verify the item belongs to this location
            if ($items->contains('id', $itemId)) {
                $preselectedItemId = $itemId;
            }
        }

        return Inertia::render('Locations/Transfers/Create', [
            'location' => $location,
            'items' => $items,
            'trustedLocations' => $trustedLocations,
            'preselectedItemId' => $preselectedItemId,
        ]);
    }

    /**
     * Get items from a trusted location (for incoming transfer requests).
     */
    public function getItemsFromLocation(Location $location, Location $sourceLocation): \Illuminate\Http\JsonResponse
    {
        Gate::authorize('view', $location);

        // Verify trust relationship exists between these locations
        $hasTrust = TrustAccount::where(function ($q) use ($location, $sourceLocation) {
            $q->where('location_id', $location->id)
              ->where('trusted_location_id', $sourceLocation->id);
        })->orWhere(function ($q) use ($location, $sourceLocation) {
            $q->where('location_id', $sourceLocation->id)
              ->where('trusted_location_id', $location->id);
        })->exists();

        if (!$hasTrust) {
            return response()->json(['error' => 'No trust relationship with this location.'], 403);
        }

        // Get all items with appended attributes (available_quantity, checked_out_quantity)
        $items = $sourceLocation->items()
            ->orderBy('name')
            ->get()
            ->map(fn ($item) => [
                'id' => $item->id,
                'name' => $item->name,
                'sku' => $item->sku,
                'quantity_on_hand' => $item->quantity_on_hand,
                'available_quantity' => $item->available_quantity,
                'checked_out_quantity' => $item->checked_out_quantity,
            ]);

        return response()->json($items);
    }

    /**
     * Store a newly created transfer.
     */
    public function store(Request $request, Location $location)
    {
        Gate::authorize('manageInventory', $location);

        $isAdHoc = $request->boolean('use_pairing_code');

        // Different validation rules for trusted vs ad-hoc transfers
        if ($isAdHoc) {
            // Ad-hoc transfer - no destination/source location required
            $validated = $request->validate([
                'direction' => 'required|in:outgoing,incoming',
                'use_pairing_code' => 'required|boolean',
                'item_id' => 'required_if:direction,outgoing|nullable|exists:items,id',
                'quantity' => 'required_if:direction,outgoing|nullable|integer|min:1',
                'transfer_type' => 'required|in:permanent,loan',
                'expected_return_at' => 'required_if:transfer_type,loan|nullable|date|after:now',
                'notes' => 'nullable|string',
            ]);
        } else {
            // Trusted transfer - destination/source required
            $validated = $request->validate([
                'direction' => 'required|in:outgoing,incoming',
                'other_location_id' => 'required|exists:locations,id|different:' . $location->id,
                'item_id' => 'required|exists:items,id',
                'quantity' => 'required|integer|min:1',
                'transfer_type' => 'required|in:permanent,loan',
                'expected_return_at' => 'required_if:transfer_type,loan|nullable|date|after:now',
                'notes' => 'nullable|string',
            ]);
        }

        DB::beginTransaction();
        try {
            if ($isAdHoc) {
                // Ad-hoc transfer with pairing code
                $pairingCode = Transfer::generatePairingCode();

                if ($validated['direction'] === 'outgoing') {
                    // Sender-initiated: we are source, destination unknown
                    $item = Item::findOrFail($validated['item_id']);

                    if ($item->location_id !== $location->id) {
                        return back()->withErrors(['item_id' => 'Item does not belong to this location.']);
                    }
                    if ($item->available_quantity < $validated['quantity']) {
                        return back()->withErrors(['quantity' => "Cannot transfer {$validated['quantity']} units. Only {$item->available_quantity} units available in stock."]);
                    }

                    $transfer = Transfer::create([
                        'source_location_id' => $location->id,
                        'destination_location_id' => null, // Will be set when receiver joins
                        'transfer_type' => $validated['transfer_type'],
                        'status' => 'pending',
                        'quantity_requested' => $validated['quantity'],
                        'requested_by_user_id' => $request->user()->id,
                        'expected_return_at' => $validated['expected_return_at'] ?? null,
                        'notes' => $validated['notes'] ?? null,
                        'is_trusted_transfer' => false,
                        'join_token' => $pairingCode,
                        'join_token_expires_at' => now()->addDays(7), // 7 days expiration
                        // Sender approval is pending - they must approve after receiver joins
                        'sender_approved_at' => null,
                        'sender_approved_by_user_id' => null,
                    ]);

                    // Create transfer item
                    TransferItem::create([
                        'transfer_id' => $transfer->id,
                        'source_item_id' => $item->id,
                        'quantity' => $validated['quantity'],
                    ]);

                    // Log history
                    ItemHistory::log(
                        $item,
                        'transfer_requested',
                        $request->user(),
                        null,
                        "Ad-hoc transfer initiated",
                        ['transfer_id' => $transfer->id]
                    );

                    $successMessage = "Transfer created! Share the link with the recipient to complete the transfer.";
                } else {
                    // Receiver-initiated: we are destination, source unknown
                    // Can't select items since source is unknown
                    $transfer = Transfer::create([
                        'source_location_id' => null, // Will be set when sender joins
                        'destination_location_id' => $location->id,
                        'transfer_type' => $validated['transfer_type'],
                        'status' => 'pending',
                        'quantity_requested' => 0, // Will be set when sender joins with items
                        'requested_by_user_id' => $request->user()->id,
                        'expected_return_at' => $validated['expected_return_at'] ?? null,
                        'notes' => $validated['notes'] ?? null,
                        'is_trusted_transfer' => false,
                        'join_token' => $pairingCode,
                        'join_token_expires_at' => now()->addDays(7), // 7 days expiration
                        // Receiver approval is pending - they must approve after sender joins
                        'receiver_approved_at' => null,
                        'receiver_approved_by_user_id' => null,
                    ]);

                    $successMessage = "Transfer request created! Share the link with the sender to complete the transfer.";
                }
            } else {
                // Trusted transfer with known location
                if ($validated['direction'] === 'outgoing') {
                    $sourceLocationId = $location->id;
                    $destinationLocationId = $validated['other_location_id'];
                    $sourceLocation = $location;
                    $destinationLocation = Location::findOrFail($destinationLocationId);
                } else {
                    $sourceLocationId = $validated['other_location_id'];
                    $destinationLocationId = $location->id;
                    $sourceLocation = Location::findOrFail($sourceLocationId);
                    $destinationLocation = $location;
                }

                // Verify item belongs to source location
                $item = Item::findOrFail($validated['item_id']);
                if ($item->location_id !== $sourceLocationId) {
                    return back()->withErrors(['item_id' => 'Item does not belong to the source location.']);
                }

                if ($item->available_quantity < $validated['quantity']) {
                    return back()->withErrors(['quantity' => "Cannot transfer {$validated['quantity']} units. Only {$item->available_quantity} units available in stock."]);
                }

                // Verify trust relationship exists
                $hasTrust = TrustAccount::where(function ($q) use ($sourceLocationId, $destinationLocationId) {
                    $q->where('location_id', $sourceLocationId)
                      ->where('trusted_location_id', $destinationLocationId);
                })->orWhere(function ($q) use ($sourceLocationId, $destinationLocationId) {
                    $q->where('location_id', $destinationLocationId)
                      ->where('trusted_location_id', $sourceLocationId);
                })->exists();

                if (!$hasTrust) {
                    return back()->withErrors(['other_location_id' => 'No trust relationship with this location. Use pairing code for ad-hoc transfers.']);
                }

                // Determine if approval is required from the other party
                // If EITHER location requires approval, the non-initiator must approve
                $requireApproval = $sourceLocation->require_transfer_approval || $destinationLocation->require_transfer_approval;

                // Initiator is always considered approved (implicit approval by creation)
                $isOutgoing = $validated['direction'] === 'outgoing';
                $initiatorIsSender = $isOutgoing;

                if ($requireApproval) {
                    // Require approval from the other party
                    $transfer = Transfer::create([
                        'source_location_id' => $sourceLocationId,
                        'destination_location_id' => $destinationLocationId,
                        'transfer_type' => $validated['transfer_type'],
                        'status' => 'pending',
                        'quantity_requested' => $validated['quantity'],
                        'requested_by_user_id' => $request->user()->id,
                        'expected_return_at' => $validated['expected_return_at'] ?? null,
                        'notes' => $validated['notes'] ?? null,
                        'is_trusted_transfer' => true,
                        // Initiator auto-approves
                        'sender_approved_at' => $initiatorIsSender ? now() : null,
                        'sender_approved_by_user_id' => $initiatorIsSender ? $request->user()->id : null,
                        'receiver_approved_at' => $initiatorIsSender ? null : now(),
                        'receiver_approved_by_user_id' => $initiatorIsSender ? null : $request->user()->id,
                    ]);

                    $successMessage = $initiatorIsSender
                        ? 'Transfer created! Waiting for the receiver to approve.'
                        : 'Transfer request created! Waiting for the sender to approve.';
                } else {
                    // Neither location requires approval - auto-approve immediately
                    $transfer = Transfer::create([
                        'source_location_id' => $sourceLocationId,
                        'destination_location_id' => $destinationLocationId,
                        'transfer_type' => $validated['transfer_type'],
                        'status' => 'approved',
                        'quantity_requested' => $validated['quantity'],
                        'quantity_approved' => $validated['quantity'],
                        'requested_by_user_id' => $request->user()->id,
                        'approved_by_user_id' => $request->user()->id,
                        'expected_return_at' => $validated['expected_return_at'] ?? null,
                        'notes' => $validated['notes'] ?? null,
                        'is_trusted_transfer' => true,
                        'sender_approved_at' => now(),
                        'sender_approved_by_user_id' => $request->user()->id,
                        'receiver_approved_at' => now(),
                        'receiver_approved_by_user_id' => $request->user()->id,
                    ]);

                    $successMessage = 'Transfer auto-approved! The destination can now receive the items.';
                }

                // Create transfer item
                TransferItem::create([
                    'transfer_id' => $transfer->id,
                    'source_item_id' => $item->id,
                    'quantity' => $validated['quantity'],
                ]);

                // Log history
                ItemHistory::log(
                    $item,
                    'transfer_requested',
                    $request->user(),
                    null,
                    $requireApproval
                        ? "Trusted transfer created, awaiting approval from " . ($initiatorIsSender ? $destinationLocation->name : $sourceLocation->name)
                        : "Trusted transfer auto-approved to {$destinationLocation->name}",
                    ['transfer_id' => $transfer->id]
                );
            }

            DB::commit();

            return redirect()->route('locations.transfers.show', [$location, $transfer])
                ->with('success', $successMessage);
        } catch (\Exception $e) {
            DB::rollBack();
            return back()->withErrors(['error' => 'Failed to create transfer: ' . $e->getMessage()]);
        }
    }

    /**
     * Display the specified transfer.
     */
    public function show(Location $location, Transfer $transfer): Response
    {
        Gate::authorize('view', $location);

        // Verify transfer involves this location
        // For ad-hoc transfers, one location may be null (awaiting pairing code)
        $involvesLocation = $transfer->source_location_id === $location->id
            || $transfer->destination_location_id === $location->id;

        if (!$involvesLocation) {
            abort(403, 'This transfer does not involve your location.');
        }

        $transfer->load([
            'sourceLocation',
            'destinationLocation',
            'requestedBy',
            'approvedBy',
            'senderApprovedBy',
            'receiverApprovedBy',
            'transferItems.sourceItem',
            'transferItems.destinationItem',
        ]);

        // Get destination location items for merge option (only if this is the destination)
        $destinationItems = [];
        $suggestedMatch = null;
        if ($transfer->destination_location_id === $location->id && $transfer->status === 'approved') {
            $sourceItem = $transfer->transferItems->first()?->sourceItem;

            if ($sourceItem) {
                // Find potential matches with confidence scoring
                $matchedItems = Item::findMatchesFor($sourceItem, $location->id);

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

                // Get all destination items for manual selection
                $destinationItems = Item::where('location_id', $location->id)
                    ->select(['id', 'name', 'sku', 'quantity_on_hand', 'price'])
                    ->orderBy('name')
                    ->get()
                    ->toArray();
            }
        }

        // Determine permissions
        $isSource = $transfer->source_location_id === $location->id;
        $isDestination = $transfer->destination_location_id === $location->id;
        $isGlobalAdmin = auth()->user()->isAdmin();
        $canManageInventory = Gate::allows('manageInventory', $location);

        // Get trust account balance from the current location's perspective
        $otherLocationId = $isSource ? $transfer->destination_location_id : $transfer->source_location_id;
        $otherLocationName = $isSource
            ? ($transfer->destinationLocation?->name ?? 'Awaiting pairing')
            : ($transfer->sourceLocation?->name ?? 'Awaiting pairing');

        $trustAccountBalance = null;
        if ($otherLocationId) {
            $trustAccount = TrustAccount::where('location_id', $location->id)
                ->where('trusted_location_id', $otherLocationId)
                ->first();
            if ($trustAccount) {
                $trustAccountBalance = $trustAccount->balance;
            }
        }

        // Calculate total transfer value from all transfer items
        $transferValue = 0;
        foreach ($transfer->transferItems as $transferItem) {
            $itemPrice = $transferItem->sourceItem?->price ?? 0;
            $quantity = $transfer->quantity_approved ?? $transfer->quantity_requested;
            $transferValue += $itemPrice * $quantity;
        }

        // Determine approval permissions based on transfer status
        // For trusted transfers, the initiator auto-approves, and the other party may need to approve
        // For ad-hoc transfers, dual approval is required
        if ($transfer->status === 'pending' && $canManageInventory) {
            // The user can approve as sender if they are at source and sender hasn't approved yet
            // For ad-hoc transfers, also require that the receiver has joined (destination_location_id is set)
            $canSenderApprove = $isSource && !$transfer->sender_approved_at &&
                ($transfer->is_trusted_transfer || $transfer->destination_location_id !== null);

            // The user can approve as receiver if they are at destination and receiver hasn't approved yet
            // For ad-hoc transfers, also require that the sender has joined (source_location_id is set)
            $canReceiverApprove = $isDestination && !$transfer->receiver_approved_at &&
                ($transfer->is_trusted_transfer || $transfer->source_location_id !== null);
        } else {
            $canSenderApprove = false;
            $canReceiverApprove = false;
        }
        $canApprove = false; // Legacy single approval not used

        // Destination can cancel pending, source can cancel approved, admin can cancel any
        $canCancel = $canManageInventory && in_array($transfer->status, ['pending', 'approved']) && (
            $isGlobalAdmin ||
            ($isDestination && $transfer->status === 'pending') ||
            ($isSource && $transfer->status === 'approved')
        );

        // Destination can complete approved transfers
        $canComplete = $transfer->status === 'approved' && $canManageInventory && ($isDestination || $isGlobalAdmin);

        // Add join_url to transfer if it has a join_token
        $transferData = $transfer->toArray();
        if ($transfer->join_token) {
            $transferData['join_url'] = $transfer->getJoinUrl();
        }

        return Inertia::render('Locations/Transfers/Show', [
            'location' => $location,
            'transfer' => $transferData,
            'destinationItems' => $destinationItems,
            'suggestedMatch' => $suggestedMatch,
            'trustAccountBalance' => $trustAccountBalance,
            'otherLocationName' => $otherLocationName,
            'transferValue' => $transferValue,
            'canApprove' => $canApprove,
            'canSenderApprove' => $canSenderApprove,
            'canReceiverApprove' => $canReceiverApprove,
            'canCancel' => $canCancel,
            'canComplete' => $canComplete,
            'isSource' => $isSource,
            'isDestination' => $isDestination,
            'isGlobalAdmin' => $isGlobalAdmin,
        ]);
    }

    /**
     * Approve a transfer (with optional partial approval) - for trusted transfers.
     */
    public function approve(Request $request, Location $location, Transfer $transfer)
    {
        Gate::authorize('manageInventory', $location);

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

        // Validate that the approved quantity is available
        $transferItem = $transfer->transferItems->first();
        $sourceItem = $transferItem->sourceItem;
        if ($sourceItem->available_quantity < $validated['quantity_approved']) {
            return back()->withErrors(['quantity_approved' => "Cannot approve {$validated['quantity_approved']} units. Only {$sourceItem->available_quantity} units available in stock."]);
        }

        DB::beginTransaction();
        try {
            // Update transfer
            $transfer->update([
                'status' => 'approved',
                'quantity_approved' => $validated['quantity_approved'],
                'approved_by_user_id' => $request->user()->id,
            ]);

            // Update transfer items
            foreach ($transfer->transferItems as $transferItem) {
                $transferItem->update([
                    'quantity' => $validated['quantity_approved'],
                ]);
            }

            // Log history
            $sourceItem = $transfer->transferItems->first()->sourceItem;
            ItemHistory::log(
                $sourceItem,
                'transfer_approved',
                $request->user(),
                null,
                "Transfer approved by {$location->name}",
                ['transfer_id' => $transfer->id, 'quantity_approved' => $validated['quantity_approved']]
            );

            DB::commit();

            return redirect()->route('locations.transfers.show', [$location, $transfer])
                ->with('success', 'Transfer approved successfully.');
        } catch (\Exception $e) {
            DB::rollBack();
            return back()->withErrors(['error' => 'Failed to approve transfer: ' . $e->getMessage()]);
        }
    }

    /**
     * Auto-complete an ad-hoc transfer after dual approval.
     * Ad-hoc transfers are automatically completed when both parties approve.
     * Exception: Loan transfers remain in "approved" status until returned.
     */
    private function autoCompleteAdHocTransfer(Transfer $transfer, \App\Models\User $user)
    {
        $transferItem = $transfer->transferItems->first();
        $sourceItem = $transferItem->sourceItem;
        $quantityApproved = $transfer->quantity_approved;
        $destinationLocation = $transfer->destinationLocation;

        // For loan transfers, don't auto-complete - they remain "approved" until returned
        if ($transfer->transfer_type === 'loan') {
            // Reduce quantity from source item (mark as loaned out)
            $sourceItem->adjustQuantity(-$quantityApproved, 'Loaned to ' . $destinationLocation->name);

            // Create new item at destination with loaned status
            $newItem = $destinationLocation->items()->create([
                'name' => $sourceItem->name,
                'sku' => $sourceItem->sku,
                'price' => $sourceItem->price,
                'quantity_on_hand' => $quantityApproved,
                'restock_threshold' => $sourceItem->restock_threshold,
                'consumable' => $sourceItem->consumable,
                'notes' => $sourceItem->notes,
                'storage_location' => $sourceItem->storage_location,
                'custom_field_values' => $sourceItem->custom_field_values,
            ]);

            // Copy categories
            $newItem->categories()->attach($sourceItem->categories->pluck('id'));

            // Copy vendor associations with their pivot data
            foreach ($sourceItem->vendors as $vendor) {
                $newItem->vendors()->attach($vendor->id, [
                    'item_number' => $vendor->pivot->item_number,
                    'product_link' => $vendor->pivot->product_link,
                ]);
            }

            // Update transfer item
            $transferItem->update([
                'destination_item_id' => $newItem->id,
                'merged' => false,
            ]);

            // Keep transfer in "approved" status - will be completed when returned
            $transfer->update([
                'status' => 'approved',
            ]);

            // Log history for new item
            ItemHistory::log(
                $newItem,
                'loan_received',
                $user,
                $quantityApproved,
                "Received as loan from {$transfer->sourceLocation->name}",
                ['transfer_id' => $transfer->id, 'source_item_id' => $sourceItem->id]
            );

            // Log history for source item
            ItemHistory::log(
                $sourceItem,
                'loan_sent',
                $user,
                -$quantityApproved,
                "Loaned to {$destinationLocation->name}",
                ['transfer_id' => $transfer->id, 'destination_item_id' => $newItem->id]
            );

            return;
        }

        // For permanent transfers, proceed with auto-completion
        // Reduce quantity from source item
        $sourceItem->adjustQuantity(-$quantityApproved, 'Transferred to ' . $destinationLocation->name);

        // Create new item at destination (ad-hoc transfers always create new items)
        $newItem = $destinationLocation->items()->create([
            'name' => $sourceItem->name,
            'sku' => $sourceItem->sku,
            'price' => $sourceItem->price,
            'quantity_on_hand' => $quantityApproved,
            'restock_threshold' => $sourceItem->restock_threshold,
            'consumable' => $sourceItem->consumable,
            'notes' => $sourceItem->notes,
            'storage_location' => $sourceItem->storage_location,
            'custom_field_values' => $sourceItem->custom_field_values,
        ]);

        // Copy categories
        $newItem->categories()->attach($sourceItem->categories->pluck('id'));

        // Copy vendor associations with their pivot data
        foreach ($sourceItem->vendors as $vendor) {
            $newItem->vendors()->attach($vendor->id, [
                'item_number' => $vendor->pivot->item_number,
                'product_link' => $vendor->pivot->product_link,
            ]);
        }

        // Update transfer item
        $transferItem->update([
            'destination_item_id' => $newItem->id,
            'merged' => false,
        ]);

        // Update transfer status to completed
        $transfer->update([
            'status' => 'completed',
            'completed_at' => now(),
        ]);

        // Log history for new item
        ItemHistory::log(
            $newItem,
            'created',
            $user,
            $quantityApproved,
            "Created from ad-hoc transfer from {$transfer->sourceLocation->name}",
            ['transfer_id' => $transfer->id, 'source_item_id' => $sourceItem->id]
        );

        // Log history for source item
        ItemHistory::log(
            $sourceItem,
            'transferred',
            $user,
            -$quantityApproved,
            "Transferred to {$destinationLocation->name}",
            ['transfer_id' => $transfer->id]
        );

        // Calculate the transfer value (item price × quantity)
        $transferValue = ($sourceItem->price ?? 0) * $quantityApproved;

        if ($transferValue > 0) {
            // Update actual location balances
            if (!$transfer->sourceLocation->is_supplier) {
                $transfer->sourceLocation->increment('balance', $transferValue);
            }

            if (!$destinationLocation->is_supplier) {
                $destinationLocation->decrement('balance', $transferValue);
            }

            // Update trust account balances
            $sourceTrustAccount = TrustAccount::where('location_id', $transfer->source_location_id)
                ->where('trusted_location_id', $transfer->destination_location_id)
                ->first();

            if ($sourceTrustAccount) {
                $sourceTrustAccount->credit(
                    $transferValue,
                    $user,
                    "Transfer #{$transfer->id}: {$quantityApproved}x {$sourceItem->name} to {$destinationLocation->name}"
                );
            }

            $destTrustAccount = TrustAccount::where('location_id', $transfer->destination_location_id)
                ->where('trusted_location_id', $transfer->source_location_id)
                ->first();

            if ($destTrustAccount) {
                $destTrustAccount->debit(
                    $transferValue,
                    $user,
                    "Transfer #{$transfer->id}: {$quantityApproved}x {$sourceItem->name} from {$transfer->sourceLocation->name}"
                );
            }
        }
    }

    /**
     * Sender approves their side of a transfer (dual approval workflow).
     * Used for both ad-hoc and trusted transfers that require dual approval.
     */
    public function senderApprove(Request $request, Location $location, Transfer $transfer)
    {
        Gate::authorize('manageInventory', $location);

        if ($transfer->source_location_id !== $location->id) {
            return back()->withErrors(['error' => 'Only the source location can provide sender approval.']);
        }

        if ($transfer->sender_approved_at) {
            return back()->withErrors(['error' => 'Sender has already approved this transfer.']);
        }

        if ($transfer->status !== 'pending') {
            return back()->withErrors(['error' => 'Transfer is not pending.']);
        }

        // For ad-hoc transfers, ensure the other party has joined before allowing approval
        if (!$transfer->is_trusted_transfer && !$transfer->destination_location_id) {
            return back()->withErrors(['error' => 'Cannot approve transfer until the receiver has joined via the pairing link.']);
        }

        // Validate that the requested quantity is still available
        $transferItem = $transfer->transferItems->first();
        $sourceItem = $transferItem->sourceItem;
        if ($sourceItem->available_quantity < $transfer->quantity_requested) {
            return back()->withErrors(['error' => "Cannot approve transfer. Requested {$transfer->quantity_requested} units, but only {$sourceItem->available_quantity} units available in stock."]);
        }

        DB::beginTransaction();
        try {
            $transfer->update([
                'sender_approved_at' => now(),
                'sender_approved_by_user_id' => $request->user()->id,
            ]);

            // Check if both parties have now approved
            if ($transfer->receiver_approved_at) {
                $transfer->update([
                    'quantity_approved' => $transfer->quantity_requested,
                    'approved_by_user_id' => $request->user()->id,
                ]);

                // Update transfer items
                foreach ($transfer->transferItems as $transferItem) {
                    $transferItem->update(['quantity' => $transfer->quantity_requested]);
                }

                // Both trusted and ad-hoc transfers move to "approved" status
                // Receiver must manually complete the transfer to receive items
                $transfer->update(['status' => 'approved']);
                $transfer->refresh();
            }

            // Log history
            $sourceItem = $transfer->transferItems->first()->sourceItem;
            ItemHistory::log(
                $sourceItem,
                'transfer_sender_approved',
                $request->user(),
                null,
                "Sender approved transfer from {$location->name}",
                ['transfer_id' => $transfer->id]
            );

            DB::commit();

            // Determine success message based on transfer status and type
            if ($transfer->status === 'approved') {
                $message = 'Transfer fully approved! The receiver can now complete the transfer to receive the items.';
            } else {
                $message = 'Sender approval recorded. Waiting for receiver approval.';
            }

            return redirect()->route('locations.transfers.show', [$location, $transfer])
                ->with('success', $message);
        } catch (\Exception $e) {
            DB::rollBack();
            return back()->withErrors(['error' => 'Failed to approve transfer: ' . $e->getMessage()]);
        }
    }

    /**
     * Receiver approves their side of a transfer (dual approval workflow).
     * Used for both ad-hoc and trusted transfers that require dual approval.
     */
    public function receiverApprove(Request $request, Location $location, Transfer $transfer)
    {
        Gate::authorize('manageInventory', $location);

        if ($transfer->destination_location_id !== $location->id) {
            return back()->withErrors(['error' => 'Only the destination location can provide receiver approval.']);
        }

        if ($transfer->receiver_approved_at) {
            return back()->withErrors(['error' => 'Receiver has already approved this transfer.']);
        }

        if ($transfer->status !== 'pending') {
            return back()->withErrors(['error' => 'Transfer is not pending.']);
        }

        // For ad-hoc transfers, ensure the other party has joined before allowing approval
        if (!$transfer->is_trusted_transfer && !$transfer->source_location_id) {
            return back()->withErrors(['error' => 'Cannot approve transfer until the sender has joined via the pairing link.']);
        }

        DB::beginTransaction();
        try {
            $transfer->update([
                'receiver_approved_at' => now(),
                'receiver_approved_by_user_id' => $request->user()->id,
            ]);

            // Check if both parties have now approved
            if ($transfer->sender_approved_at) {
                $transfer->update([
                    'quantity_approved' => $transfer->quantity_requested,
                    'approved_by_user_id' => $request->user()->id,
                ]);

                // Update transfer items
                foreach ($transfer->transferItems as $transferItem) {
                    $transferItem->update(['quantity' => $transfer->quantity_requested]);
                }

                // Both trusted and ad-hoc transfers move to "approved" status
                // Receiver must manually complete the transfer to receive items
                $transfer->update(['status' => 'approved']);
                $transfer->refresh();
            }

            // Log history
            $sourceItem = $transfer->transferItems->first()->sourceItem;
            ItemHistory::log(
                $sourceItem,
                'transfer_receiver_approved',
                $request->user(),
                null,
                "Receiver approved transfer at {$location->name}",
                ['transfer_id' => $transfer->id]
            );

            DB::commit();

            // Determine success message based on transfer status and type
            if ($transfer->status === 'completed') {
                $message = 'Transfer fully approved and completed! Items have been transferred.';
            } elseif ($transfer->status === 'approved' && $transfer->transfer_type === 'loan' && !$transfer->is_trusted_transfer) {
                $message = 'Loan transfer fully approved! Items have been transferred. Remember to return the items by the expected return date.';
            } elseif ($transfer->status === 'approved' && $transfer->is_trusted_transfer) {
                $message = 'Transfer fully approved! You can now complete the transfer to receive the items.';
            } else {
                $message = 'Receiver approval recorded. Waiting for sender approval.';
            }

            return redirect()->route('locations.transfers.show', [$location, $transfer])
                ->with('success', $message);
        } catch (\Exception $e) {
            DB::rollBack();
            return back()->withErrors(['error' => 'Failed to approve transfer: ' . $e->getMessage()]);
        }
    }

    /**
     * Reject a transfer.
     */
    public function reject(Request $request, Location $location, Transfer $transfer)
    {
        Gate::authorize('manageInventory', $location);

        // Source location can reject, or global admin can reject from either side
        $isSource = $transfer->source_location_id === $location->id;
        $isGlobalAdmin = $request->user()->isAdmin();

        if (!$isSource && !$isGlobalAdmin) {
            return back()->withErrors(['error' => 'Only the source location can reject transfers.']);
        }

        // Verify transfer is pending
        if ($transfer->status !== 'pending') {
            return back()->withErrors(['error' => 'Transfer is not pending.']);
        }

        $validated = $request->validate([
            'notes' => 'nullable|string',
        ]);

        DB::beginTransaction();
        try {
            $transfer->update([
                'status' => 'rejected',
                'notes' => $validated['notes'] ?? $transfer->notes,
            ]);

            // Log history
            $sourceItem = $transfer->transferItems->first()->sourceItem;
            ItemHistory::log(
                $sourceItem,
                'transfer_rejected',
                $request->user(),
                null,
                "Transfer rejected by {$location->name}",
                ['transfer_id' => $transfer->id]
            );

            DB::commit();

            return redirect()->route('locations.transfers.index', $location)
                ->with('success', 'Transfer rejected.');
        } catch (\Exception $e) {
            DB::rollBack();
            return back()->withErrors(['error' => 'Failed to reject transfer: ' . $e->getMessage()]);
        }
    }

    /**
     * Cancel a transfer.
     */
    public function cancel(Request $request, Location $location, Transfer $transfer)
    {
        Gate::authorize('manageInventory', $location);

        $isSource = $transfer->source_location_id === $location->id;
        $isDestination = $transfer->destination_location_id === $location->id;
        $isGlobalAdmin = $request->user()->isAdmin();

        // Source can cancel approved transfers, destination can cancel pending requests, admin can cancel any
        $canCancel = false;
        if ($isGlobalAdmin) {
            $canCancel = true;
        } elseif ($isSource && $transfer->status === 'approved') {
            $canCancel = true;
        } elseif ($isDestination && $transfer->status === 'pending') {
            $canCancel = true;
        }

        if (!$canCancel) {
            return back()->withErrors(['error' => 'You cannot cancel this transfer.']);
        }

        // Verify transfer is pending or approved
        if (!in_array($transfer->status, ['pending', 'approved'])) {
            return back()->withErrors(['error' => 'Transfer cannot be cancelled.']);
        }

        DB::beginTransaction();
        try {
            $transfer->update(['status' => 'cancelled']);

            // Log history
            $sourceItem = $transfer->transferItems->first()->sourceItem;
            ItemHistory::log(
                $sourceItem,
                'transfer_cancelled',
                $request->user(),
                null,
                "Transfer cancelled by {$location->name}",
                ['transfer_id' => $transfer->id]
            );

            DB::commit();

            return redirect()->route('locations.transfers.index', $location)
                ->with('success', 'Transfer cancelled.');
        } catch (\Exception $e) {
            DB::rollBack();
            return back()->withErrors(['error' => 'Failed to cancel transfer: ' . $e->getMessage()]);
        }
    }

    /**
     * Complete a transfer (receive items at destination).
     */
    public function complete(Request $request, Location $location, Transfer $transfer)
    {
        Gate::authorize('manageInventory', $location);

        $isGlobalAdmin = $request->user()->isAdmin();
        $isDestination = $transfer->destination_location_id === $location->id;

        // Only destination can complete, unless global admin
        if (!$isDestination && !$isGlobalAdmin) {
            return back()->withErrors(['error' => 'Only the destination location can complete transfers.']);
        }

        // Verify transfer is approved
        if ($transfer->status !== 'approved') {
            return back()->withErrors(['error' => 'Transfer must be approved before completion.']);
        }

        // Log the incoming request data for debugging
        \Log::info('Transfer completion request', [
            'transfer_id' => $transfer->id,
            'request_data' => $request->all(),
        ]);

        // Validate based on completion option
        $rules = [
            'completion_option' => 'required|in:merge_suggested,merge_manual,create_new',
            'merge_with_item_id' => [
                'nullable',
                'exists:items,id',
                function ($attribute, $value, $fail) use ($request) {
                    $option = $request->input('completion_option');
                    if (in_array($option, ['merge_suggested', 'merge_manual']) && !$value) {
                        $fail('You must select an item to merge with.');
                    }
                },
            ],
            'create_new_item' => 'required|boolean',
        ];

        // Only validate new item fields if creating a new item
        if ($request->input('create_new_item') === true || $request->input('create_new_item') === '1') {
            $rules['new_item_name'] = 'required|string|max:255';
            $rules['new_item_sku'] = 'nullable|string|max:255';
            $rules['new_item_price'] = 'nullable|numeric|min:0';
            $rules['new_item_notes'] = 'nullable|string';
        }

        $validated = $request->validate($rules);

        // Always use destination location for item creation, not the viewing location
        $destinationLocation = $transfer->destinationLocation;

        DB::beginTransaction();
        try {
            $transferItem = $transfer->transferItems->first();
            $sourceItem = $transferItem->sourceItem;
            $quantityApproved = $transfer->quantity_approved;

            // Reduce quantity from source item
            $sourceItem->adjustQuantity(-$quantityApproved, 'Transferred to ' . $destinationLocation->name);

            if ($validated['create_new_item']) {
                // Create new item at destination using provided or source item data
                $newItem = $destinationLocation->items()->create([
                    'name' => $validated['new_item_name'] ?? $sourceItem->name,
                    'sku' => $validated['new_item_sku'] ?? $sourceItem->sku,
                    'price' => $validated['new_item_price'] ?? $sourceItem->price,
                    'quantity_on_hand' => $quantityApproved,
                    'restock_threshold' => $sourceItem->restock_threshold,
                    'consumable' => $sourceItem->consumable,
                    'notes' => $validated['new_item_notes'] ?? $sourceItem->notes,
                    'storage_location' => $sourceItem->storage_location,
                    'custom_field_values' => $sourceItem->custom_field_values,
                ]);

                // Copy categories
                $newItem->categories()->attach($sourceItem->categories->pluck('id'));

                // Copy vendor associations with their pivot data
                foreach ($sourceItem->vendors as $vendor) {
                    $newItem->vendors()->attach($vendor->id, [
                        'item_number' => $vendor->pivot->item_number,
                        'product_link' => $vendor->pivot->product_link,
                    ]);
                }

                // Update transfer item with item names for traceability
                $transferItem->update([
                    'destination_item_id' => $newItem->id,
                    'merged' => false,
                    'source_item_name' => $sourceItem->name,
                    'destination_item_name' => null, // New item, name is in the item record
                ]);

                // Log history for new item
                ItemHistory::log(
                    $newItem,
                    'created',
                    $request->user(),
                    $quantityApproved,
                    "Created from transfer from {$transfer->sourceLocation->name}",
                    ['transfer_id' => $transfer->id, 'source_item_id' => $sourceItem->id]
                );
            } elseif ($validated['merge_with_item_id']) {
                // Merge with existing item
                $existingItem = Item::findOrFail($validated['merge_with_item_id']);

                // Verify item belongs to destination location
                if ($existingItem->location_id !== $destinationLocation->id) {
                    throw new \Exception('Target item does not belong to the destination location.');
                }

                // Merge quantities
                $existingItem->adjustQuantity($quantityApproved, 'Merged from transfer');

                // Update transfer item with item names for traceability
                $transferItem->update([
                    'destination_item_id' => $existingItem->id,
                    'merged' => true,
                    'source_item_name' => $sourceItem->name,
                    'destination_item_name' => $existingItem->name,
                ]);

                // Log history for merged item
                ItemHistory::log(
                    $existingItem,
                    'merged',
                    $request->user(),
                    $quantityApproved,
                    "Merged from transfer from {$transfer->sourceLocation->name}",
                    ['transfer_id' => $transfer->id, 'source_item_id' => $sourceItem->id]
                );
            }

            // Update transfer status
            $transfer->update(['status' => 'completed']);

            // Log history for source item
            ItemHistory::log(
                $sourceItem,
                'transferred',
                $request->user(),
                -$quantityApproved,
                "Transferred to {$destinationLocation->name}",
                ['transfer_id' => $transfer->id]
            );

            // Calculate the transfer value (item price × quantity)
            $transferValue = ($sourceItem->price ?? 0) * $quantityApproved;

            if ($transferValue > 0) {
                // Update actual location balances
                // Supplier locations don't accumulate balance - they absorb payments
                // (e.g., parent org that provisions money to teams)
                if (!$transfer->sourceLocation->is_supplier) {
                    // Source receives payment (balance increases)
                    $transfer->sourceLocation->increment('balance', $transferValue);
                }

                // Destination always pays for items (balance decreases)
                // unless destination is a supplier (returning items to org)
                if (!$destinationLocation->is_supplier) {
                    $destinationLocation->decrement('balance', $transferValue);
                }

                // Update trust account balances (tracks running tab between locations)
                // Source's trust account with destination: they are owed money (credit)
                $sourceTrustAccount = TrustAccount::where('location_id', $transfer->source_location_id)
                    ->where('trusted_location_id', $transfer->destination_location_id)
                    ->first();

                if ($sourceTrustAccount) {
                    $sourceTrustAccount->credit(
                        $transferValue,
                        $request->user(),
                        "Transfer #{$transfer->id}: {$quantityApproved}x {$sourceItem->name} to {$destinationLocation->name}"
                    );
                }

                // Destination's trust account with source: they owe money (debit)
                $destTrustAccount = TrustAccount::where('location_id', $transfer->destination_location_id)
                    ->where('trusted_location_id', $transfer->source_location_id)
                    ->first();

                if ($destTrustAccount) {
                    $destTrustAccount->debit(
                        $transferValue,
                        $request->user(),
                        "Transfer #{$transfer->id}: {$quantityApproved}x {$sourceItem->name} from {$transfer->sourceLocation->name}"
                    );
                }
            }

            DB::commit();

            return redirect()->route('locations.transfers.show', [$location, $transfer])
                ->with('success', 'Transfer completed successfully.');
        } catch (\Exception $e) {
            DB::rollBack();
            return back()->withErrors(['error' => 'Failed to complete transfer: ' . $e->getMessage()]);
        }
    }

    /**
     * Return a loaned item.
     */
    public function returnLoan(Request $request, Location $location, Transfer $transfer)
    {
        Gate::authorize('manageInventory', $location);

        // Verify this is a loan
        if ($transfer->transfer_type !== 'loan') {
            return back()->withErrors(['error' => 'This is not a loan transfer.']);
        }

        // Verify transfer is completed
        if ($transfer->status !== 'completed') {
            return back()->withErrors(['error' => 'Transfer must be completed before return.']);
        }

        // Verify not already returned
        if ($transfer->actual_return_at) {
            return back()->withErrors(['error' => 'Loan has already been returned.']);
        }

        DB::beginTransaction();
        try {
            $transferItem = $transfer->transferItems->first();
            $sourceItem = $transferItem->sourceItem;
            $destinationItem = $transferItem->destinationItem;
            $quantity = $transfer->quantity_approved;

            // Return quantity to source
            $sourceItem->adjustQuantity($quantity, 'Loan returned from ' . $location->name);

            // Remove from destination
            if ($destinationItem) {
                $destinationItem->adjustQuantity(-$quantity, 'Loan returned to ' . $transfer->sourceLocation->name);
            }

            // Update transfer
            $transfer->update(['actual_return_at' => now()]);

            // Log history
            ItemHistory::log(
                $sourceItem,
                'loan_returned',
                $request->user(),
                $quantity,
                "Loan returned from {$location->name}",
                ['transfer_id' => $transfer->id]
            );

            DB::commit();

            return redirect()->route('locations.transfers.show', [$location, $transfer])
                ->with('success', 'Loan returned successfully.');
        } catch (\Exception $e) {
            DB::rollBack();
            return back()->withErrors(['error' => 'Failed to return loan: ' . $e->getMessage()]);
        }
    }

    /**
     * Show the pairing code entry form.
     */
    public function showJoinForm(Location $location): Response
    {
        Gate::authorize('manageInventory', $location);

        // Get items from this location (for when joining as sender)
        $items = $location->items()->orderBy('name')->get(['id', 'name', 'sku', 'quantity_on_hand']);

        // Get token from session flash (for auto-redirect from join link)
        $token = session('token');

        return Inertia::render('Locations/Transfers/Join', [
            'location' => $location,
            'items' => $items,
            'token' => $token, // Pass token to Vue component for auto-lookup
        ]);
    }

    /**
     * Lookup a transfer by join token or pairing code (for AJAX validation).
     */
    public function lookupPairingCode(Request $request, Location $location)
    {
        Gate::authorize('manageInventory', $location);

        $validated = $request->validate([
            'token' => 'nullable|string|min:6',
            'pairing_code' => 'nullable|string|size:6',
        ]);

        // Use token if provided, otherwise fall back to pairing_code
        $token = $validated['token'] ?? strtoupper($validated['pairing_code'] ?? '');

        if (!$token) {
            return response()->json(['error' => 'Please provide a join code.'], 400);
        }

        $transfer = Transfer::byJoinToken($token)
            ->with(['sourceLocation', 'destinationLocation', 'transferItems.sourceItem'])
            ->first();

        if (!$transfer) {
            return response()->json(['error' => 'Invalid or expired join link.'], 404);
        }

        // Determine the role this location would play
        $needsSource = $transfer->source_location_id === null;
        $needsDestination = $transfer->destination_location_id === null;
        $isExistingSource = $transfer->source_location_id === $location->id;
        $isExistingDestination = $transfer->destination_location_id === $location->id;

        // Check if location can join this transfer
        if (!$needsSource && !$needsDestination && !$isExistingSource && !$isExistingDestination) {
            return response()->json(['error' => 'This transfer is already fully assigned to other locations.'], 403);
        }

        return response()->json([
            'transfer' => [
                'id' => $transfer->id,
                'transfer_type' => $transfer->transfer_type,
                'notes' => $transfer->notes,
                'source_location' => $transfer->sourceLocation,
                'destination_location' => $transfer->destinationLocation,
                'needs_source' => $needsSource,
                'needs_destination' => $needsDestination,
                'is_existing_source' => $isExistingSource,
                'is_existing_destination' => $isExistingDestination,
                'items' => $transfer->transferItems->map(fn ($ti) => [
                    'name' => $ti->sourceItem?->name,
                    'quantity' => $ti->quantity,
                ]),
                'quantity_requested' => $transfer->quantity_requested,
            ],
        ]);
    }

    /**
     * Show the join form for a transfer using a join token (public route).
     */
    public function showJoinByToken(string $token)
    {
        // Find the transfer by token
        $transfer = Transfer::byJoinToken($token)
            ->with(['sourceLocation', 'destinationLocation', 'transferItems.sourceItem', 'requestedBy'])
            ->first();

        if (!$transfer) {
            return Inertia::render('Transfers/JoinByToken', [
                'error' => 'Invalid or expired transfer link.',
                'transfer' => null,
                'userLocations' => collect(),
                'isAuthenticated' => auth()->check(),
            ]);
        }

        // If user is not authenticated, store the intended URL and show login prompt
        if (!auth()->check()) {
            // Store the intended URL in the session for redirect after login
            session()->put('url.intended', request()->fullUrl());

            return Inertia::render('Transfers/JoinByToken', [
                'error' => null,
                'transfer' => [
                    'id' => $transfer->id,
                    'transfer_type' => $transfer->transfer_type,
                    'notes' => $transfer->notes,
                    'source_location' => $transfer->sourceLocation,
                    'destination_location' => $transfer->destinationLocation,
                    'needs_source' => $transfer->source_location_id === null,
                    'needs_destination' => $transfer->destination_location_id === null,
                    'items' => $transfer->transferItems->map(fn ($ti) => [
                        'name' => $ti->sourceItem?->name,
                        'quantity' => $ti->quantity,
                    ]),
                    'quantity_requested' => $transfer->quantity_requested,
                    'requested_by' => $transfer->requestedBy->name,
                    'created_at' => $transfer->created_at,
                    'join_token' => $transfer->join_token,
                    'expires_at' => $transfer->join_token_expires_at,
                ],
                'userLocations' => collect(),
                'isAuthenticated' => false,
            ]);
        }

        // User is authenticated - get their locations
        $userLocations = auth()->user()->locations()->get(['locations.id', 'locations.name']);

        // Enhancement 2: Auto-select location for single-location users
        if ($userLocations->count() === 1) {
            $location = $userLocations->first();

            // Redirect directly to the join form for this location with the token
            return redirect()->route('locations.transfers.join', $location->id)
                ->with('token', $token);
        }

        // Determine what's needed
        $needsSource = $transfer->source_location_id === null;
        $needsDestination = $transfer->destination_location_id === null;

        return Inertia::render('Transfers/JoinByToken', [
            'error' => null,
            'transfer' => [
                'id' => $transfer->id,
                'transfer_type' => $transfer->transfer_type,
                'notes' => $transfer->notes,
                'source_location' => $transfer->sourceLocation,
                'destination_location' => $transfer->destinationLocation,
                'needs_source' => $needsSource,
                'needs_destination' => $needsDestination,
                'items' => $transfer->transferItems->map(fn ($ti) => [
                    'name' => $ti->sourceItem?->name,
                    'quantity' => $ti->quantity,
                ]),
                'quantity_requested' => $transfer->quantity_requested,
                'requested_by' => $transfer->requestedBy->name,
                'created_at' => $transfer->created_at,
                'join_token' => $transfer->join_token,
                'expires_at' => $transfer->join_token_expires_at,
            ],
            'userLocations' => $userLocations,
            'isAuthenticated' => true,
        ]);
    }

    /**
     * Join a transfer using a join token or pairing code.
     */
    public function joinWithPairingCode(Request $request, Location $location)
    {
        Gate::authorize('manageInventory', $location);

        // Accept either token (new 64-char) or pairing_code (old 6-char) for backward compatibility
        $validated = $request->validate([
            'token' => 'nullable|string|min:6',
            'pairing_code' => 'nullable|string|size:6',
            'item_id' => 'nullable|exists:items,id',
            'quantity' => 'nullable|integer|min:1',
        ]);

        // Use token if provided, otherwise fall back to pairing_code
        $token = $validated['token'] ?? strtoupper($validated['pairing_code'] ?? '');

        if (!$token) {
            return back()->withErrors(['pairing_code' => 'Please provide a join code.']);
        }

        // Find the transfer with this token
        $transfer = Transfer::byJoinToken($token)->first();

        if (!$transfer) {
            return back()->withErrors(['pairing_code' => 'Invalid or expired join link.']);
        }

        // Determine how this location fits into the transfer
        $needsSource = $transfer->source_location_id === null;
        $needsDestination = $transfer->destination_location_id === null;
        $isExistingSource = $transfer->source_location_id === $location->id;
        $isExistingDestination = $transfer->destination_location_id === $location->id;

        // Check if location can join this transfer
        if (!$needsSource && !$needsDestination && !$isExistingSource && !$isExistingDestination) {
            return back()->withErrors(['pairing_code' => 'This transfer is already assigned to other locations.']);
        }

        DB::beginTransaction();
        try {
            if ($needsSource) {
                // Receiver-initiated transfer: this location becomes the source (sender)
                // Sender needs to provide item and quantity
                if (!$validated['item_id'] || !$validated['quantity']) {
                    return back()->withErrors(['item_id' => 'Please select an item and quantity to send.']);
                }

                $item = Item::findOrFail($validated['item_id']);
                if ($item->location_id !== $location->id) {
                    return back()->withErrors(['item_id' => 'Item does not belong to this location.']);
                }
                if ($item->available_quantity < $validated['quantity']) {
                    return back()->withErrors(['quantity' => "Cannot transfer {$validated['quantity']} units. Only {$item->available_quantity} units available in stock."]);
                }

                // Set this location as source and add the items
                $transfer->update([
                    'source_location_id' => $location->id,
                    'quantity_requested' => $validated['quantity'],
                    'sender_approved_at' => now(),
                    'sender_approved_by_user_id' => $request->user()->id,
                ]);

                // Create transfer item
                TransferItem::create([
                    'transfer_id' => $transfer->id,
                    'source_item_id' => $item->id,
                    'quantity' => $validated['quantity'],
                ]);

                // Log history
                ItemHistory::log(
                    $item,
                    'transfer_joined',
                    $request->user(),
                    null,
                    "{$location->name} joined as sender via pairing code",
                    ['transfer_id' => $transfer->id]
                );
            } elseif ($needsDestination) {
                // Sender-initiated transfer: this location becomes the destination (receiver)
                $transfer->update([
                    'destination_location_id' => $location->id,
                    'receiver_approved_at' => now(),
                    'receiver_approved_by_user_id' => $request->user()->id,
                ]);

                // Log history for existing items
                $sourceItem = $transfer->transferItems->first()?->sourceItem;
                if ($sourceItem) {
                    ItemHistory::log(
                        $sourceItem,
                        'transfer_joined',
                        $request->user(),
                        null,
                        "{$location->name} joined as receiver via pairing code",
                        ['transfer_id' => $transfer->id]
                    );
                }
            } elseif ($isExistingSource && !$transfer->sender_approved_at) {
                // Source is already this location, just approve
                $transfer->update([
                    'sender_approved_at' => now(),
                    'sender_approved_by_user_id' => $request->user()->id,
                ]);
            } elseif ($isExistingDestination && !$transfer->receiver_approved_at) {
                // Destination is already this location, just approve
                $transfer->update([
                    'receiver_approved_at' => now(),
                    'receiver_approved_by_user_id' => $request->user()->id,
                ]);
            }

            // Check if both parties have now approved
            $transfer->refresh();
            if ($transfer->sender_approved_at && $transfer->receiver_approved_at && $transfer->source_location_id && $transfer->destination_location_id) {
                $transfer->update([
                    'quantity_approved' => $transfer->quantity_requested,
                    'approved_by_user_id' => $request->user()->id,
                ]);

                // Update transfer items
                foreach ($transfer->transferItems as $transferItem) {
                    $transferItem->update(['quantity' => $transfer->quantity_requested]);
                }

                // Refresh to get updated values before auto-completing
                $transfer->refresh();

                // Auto-complete ad-hoc transfers after dual approval
                $this->autoCompleteAdHocTransfer($transfer, $request->user());
                $transfer->refresh(); // Refresh to get updated status
            }

            DB::commit();

            // Determine success message based on transfer status and type
            if ($transfer->status === 'completed') {
                $message = 'Transfer joined and completed! Items have been transferred.';
            } elseif ($transfer->status === 'approved' && $transfer->transfer_type === 'loan') {
                $message = 'Loan transfer joined and approved! Items have been transferred. Remember to return the items by the expected return date.';
            } else {
                $message = 'Successfully joined transfer. Waiting for the other party to approve.';
            }

            return redirect()->route('locations.transfers.show', [$location, $transfer])
                ->with('success', $message);
        } catch (\Exception $e) {
            DB::rollBack();
            return back()->withErrors(['error' => 'Failed to join transfer: ' . $e->getMessage()]);
        }
    }
}
