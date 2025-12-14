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

        $items = $sourceLocation->items()
            ->select(['id', 'name', 'sku', 'quantity_on_hand'])
            ->orderBy('name')
            ->get();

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
                        return back()->withErrors(['quantity' => 'Not enough available quantity. Available: ' . $item->available_quantity]);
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
                        'pairing_code' => $pairingCode,
                        'pairing_code_expires_at' => now()->addMinutes(30),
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
                        'transfer_requested',
                        $request->user(),
                        null,
                        "Ad-hoc transfer initiated (pairing code: {$pairingCode})",
                        ['transfer_id' => $transfer->id]
                    );

                    $successMessage = "Transfer created! Share this pairing code with the recipient: {$pairingCode}";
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
                        'pairing_code' => $pairingCode,
                        'pairing_code_expires_at' => now()->addMinutes(30),
                        'receiver_approved_at' => now(),
                        'receiver_approved_by_user_id' => $request->user()->id,
                    ]);

                    $successMessage = "Transfer request created! Share this pairing code with the sender: {$pairingCode}";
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
                    return back()->withErrors(['quantity' => 'Not enough available quantity. Available: ' . $item->available_quantity]);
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
        if ($transfer->destination_location_id === $location->id && $transfer->status === 'approved') {
            $destinationItems = Item::where('location_id', $location->id)
                ->select(['id', 'name', 'sku', 'quantity_on_hand'])
                ->orderBy('name')
                ->get();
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
            $itemPrice = $transferItem->sourceItem->price ?? 0;
            $quantity = $transfer->quantity_approved ?? $transfer->quantity_requested;
            $transferValue += $itemPrice * $quantity;
        }

        // Determine approval permissions based on transfer status
        // For trusted transfers, the initiator auto-approves, and the other party may need to approve
        // For ad-hoc transfers, dual approval is required
        if ($transfer->status === 'pending' && $canManageInventory) {
            // The user can approve as sender if they are at source and sender hasn't approved yet
            $canSenderApprove = $isSource && !$transfer->sender_approved_at;
            // The user can approve as receiver if they are at destination and receiver hasn't approved yet
            $canReceiverApprove = $isDestination && !$transfer->receiver_approved_at;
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

        return Inertia::render('Locations/Transfers/Show', [
            'location' => $location,
            'transfer' => $transfer,
            'destinationItems' => $destinationItems,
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
     * Sender approves their side of an ad-hoc transfer.
     */
    public function senderApprove(Request $request, Location $location, Transfer $transfer)
    {
        Gate::authorize('manageInventory', $location);

        if ($transfer->source_location_id !== $location->id) {
            return back()->withErrors(['error' => 'Only the source location can provide sender approval.']);
        }

        if ($transfer->is_trusted_transfer) {
            return back()->withErrors(['error' => 'Trusted transfers do not require dual approval.']);
        }

        if ($transfer->sender_approved_at) {
            return back()->withErrors(['error' => 'Sender has already approved this transfer.']);
        }

        if ($transfer->status !== 'pending') {
            return back()->withErrors(['error' => 'Transfer is not pending.']);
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
                    'status' => 'approved',
                    'quantity_approved' => $transfer->quantity_requested,
                    'approved_by_user_id' => $request->user()->id,
                ]);

                // Update transfer items
                foreach ($transfer->transferItems as $transferItem) {
                    $transferItem->update(['quantity' => $transfer->quantity_requested]);
                }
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

            $message = $transfer->status === 'approved'
                ? 'Transfer fully approved! Both parties have confirmed.'
                : 'Sender approval recorded. Waiting for receiver approval.';

            return redirect()->route('locations.transfers.show', [$location, $transfer])
                ->with('success', $message);
        } catch (\Exception $e) {
            DB::rollBack();
            return back()->withErrors(['error' => 'Failed to approve transfer: ' . $e->getMessage()]);
        }
    }

    /**
     * Receiver approves their side of an ad-hoc transfer.
     */
    public function receiverApprove(Request $request, Location $location, Transfer $transfer)
    {
        Gate::authorize('manageInventory', $location);

        if ($transfer->destination_location_id !== $location->id) {
            return back()->withErrors(['error' => 'Only the destination location can provide receiver approval.']);
        }

        if ($transfer->is_trusted_transfer) {
            return back()->withErrors(['error' => 'Trusted transfers do not require dual approval.']);
        }

        if ($transfer->receiver_approved_at) {
            return back()->withErrors(['error' => 'Receiver has already approved this transfer.']);
        }

        if ($transfer->status !== 'pending') {
            return back()->withErrors(['error' => 'Transfer is not pending.']);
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
                    'status' => 'approved',
                    'quantity_approved' => $transfer->quantity_requested,
                    'approved_by_user_id' => $request->user()->id,
                ]);

                // Update transfer items
                foreach ($transfer->transferItems as $transferItem) {
                    $transferItem->update(['quantity' => $transfer->quantity_requested]);
                }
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

            $message = $transfer->status === 'approved'
                ? 'Transfer fully approved! Both parties have confirmed.'
                : 'Receiver approval recorded. Waiting for sender approval.';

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

        $validated = $request->validate([
            'merge_with_item_id' => 'nullable|exists:items,id',
            'create_new_item' => 'required|boolean',
        ]);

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
                // Create new item at destination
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

                // Update transfer item
                $transferItem->update([
                    'destination_item_id' => $existingItem->id,
                    'merged' => true,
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

        return Inertia::render('Locations/Transfers/Join', [
            'location' => $location,
            'items' => $items,
        ]);
    }

    /**
     * Lookup a transfer by pairing code (for AJAX validation).
     */
    public function lookupPairingCode(Request $request, Location $location)
    {
        Gate::authorize('manageInventory', $location);

        $validated = $request->validate([
            'pairing_code' => 'required|string|size:6',
        ]);

        $pairingCode = strtoupper($validated['pairing_code']);
        $transfer = Transfer::byPairingCode($pairingCode)
            ->with(['sourceLocation', 'destinationLocation', 'transferItems.sourceItem'])
            ->first();

        if (!$transfer) {
            return response()->json(['error' => 'Invalid or expired pairing code.'], 404);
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
     * Join a transfer using a pairing code.
     */
    public function joinWithPairingCode(Request $request, Location $location)
    {
        Gate::authorize('manageInventory', $location);

        // Validation depends on whether sender needs to provide items
        $validated = $request->validate([
            'pairing_code' => 'required|string|size:6',
            'item_id' => 'nullable|exists:items,id',
            'quantity' => 'nullable|integer|min:1',
        ]);

        $pairingCode = strtoupper($validated['pairing_code']);

        // Find the transfer with this pairing code
        $transfer = Transfer::byPairingCode($pairingCode)->first();

        if (!$transfer) {
            return back()->withErrors(['pairing_code' => 'Invalid or expired pairing code.']);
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
                    return back()->withErrors(['quantity' => 'Not enough available quantity. Available: ' . $item->available_quantity]);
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
                    'status' => 'approved',
                    'quantity_approved' => $transfer->quantity_requested,
                    'approved_by_user_id' => $request->user()->id,
                ]);
            }

            DB::commit();

            $message = $transfer->status === 'approved'
                ? 'Transfer joined and fully approved! Both parties have confirmed.'
                : 'Successfully joined transfer. Waiting for the other party to approve.';

            return redirect()->route('locations.transfers.show', [$location, $transfer])
                ->with('success', $message);
        } catch (\Exception $e) {
            DB::rollBack();
            return back()->withErrors(['error' => 'Failed to join transfer: ' . $e->getMessage()]);
        }
    }
}
