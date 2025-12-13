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
    public function create(Location $location): Response
    {
        Gate::authorize('manageInventory', $location);

        // Get items from this location (for outgoing transfers)
        $items = $location->items()->orderBy('name')->get();

        // Get trusted locations (where we can send/request transfers)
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

        $trustedLocations = $outgoingTrusted->merge($incomingTrusted)->unique('id')->values();

        return Inertia::render('Locations/Transfers/Create', [
            'location' => $location,
            'items' => $items,
            'trustedLocations' => $trustedLocations,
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

        $validated = $request->validate([
            'direction' => 'required|in:outgoing,incoming',
            'other_location_id' => 'required|exists:locations,id|different:' . $location->id,
            'item_id' => 'required|exists:items,id',
            'quantity' => 'required|integer|min:1',
            'transfer_type' => 'required|in:permanent,loan',
            'expected_return_at' => 'required_if:transfer_type,loan|nullable|date|after:now',
            'notes' => 'nullable|string',
        ]);

        // Determine source and destination based on direction
        if ($validated['direction'] === 'outgoing') {
            $sourceLocationId = $location->id;
            $destinationLocationId = $validated['other_location_id'];
            $sourceLocation = $location;
            $destinationLocation = Location::findOrFail($destinationLocationId);
        } else {
            // Incoming: we are the destination, requesting from source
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

        // Check if item has enough available quantity
        if ($item->available_quantity < $validated['quantity']) {
            return back()->withErrors(['quantity' => 'Not enough available quantity. Available: ' . $item->available_quantity]);
        }

        // Check trust relationship exists
        $trustAccount = TrustAccount::where('location_id', $sourceLocationId)
            ->where('trusted_location_id', $destinationLocationId)
            ->first();

        if (!$trustAccount) {
            // Try the reverse direction
            $trustAccount = TrustAccount::where('location_id', $destinationLocationId)
                ->where('trusted_location_id', $sourceLocationId)
                ->first();
        }

        if (!$trustAccount) {
            return back()->withErrors(['other_location_id' => 'No trust relationship exists with this location.']);
        }

        DB::beginTransaction();
        try {
            // Create transfer
            $transfer = Transfer::create([
                'source_location_id' => $sourceLocationId,
                'destination_location_id' => $destinationLocationId,
                'transfer_type' => $validated['transfer_type'],
                'status' => 'pending',
                'quantity_requested' => $validated['quantity'],
                'requested_by_user_id' => $request->user()->id,
                'expected_return_at' => $validated['expected_return_at'] ?? null,
                'notes' => $validated['notes'] ?? null,
            ]);

            // Create transfer item
            TransferItem::create([
                'transfer_id' => $transfer->id,
                'source_item_id' => $item->id,
                'quantity' => $validated['quantity'],
            ]);

            // Log history
            $historyMessage = $validated['direction'] === 'outgoing'
                ? "Transfer requested to {$destinationLocation->name}"
                : "Transfer requested from {$sourceLocation->name}";

            ItemHistory::log(
                $item,
                'transfer_requested',
                $request->user(),
                null,
                $historyMessage,
                ['transfer_id' => $transfer->id]
            );

            DB::commit();

            return redirect()->route('locations.transfers.show', [$location, $transfer])
                ->with('success', 'Transfer request created successfully.');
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
        if ($transfer->source_location_id !== $location->id && $transfer->destination_location_id !== $location->id) {
            abort(403, 'This transfer does not involve your location.');
        }

        $transfer->load([
            'sourceLocation',
            'destinationLocation',
            'requestedBy',
            'approvedBy',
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
        // This shows how much the OTHER location owes THIS location (or vice versa)
        $otherLocationId = $isSource ? $transfer->destination_location_id : $transfer->source_location_id;
        $otherLocationName = $isSource ? $transfer->destinationLocation->name : $transfer->sourceLocation->name;

        $trustAccountBalance = null;
        $trustAccount = TrustAccount::where('location_id', $location->id)
            ->where('trusted_location_id', $otherLocationId)
            ->first();
        if ($trustAccount) {
            $trustAccountBalance = $trustAccount->balance;
        }

        // Calculate total transfer value from all transfer items
        $transferValue = 0;
        foreach ($transfer->transferItems as $transferItem) {
            $itemPrice = $transferItem->sourceItem->price ?? 0;
            $quantity = $transfer->quantity_approved ?? $transfer->quantity_requested;
            $transferValue += $itemPrice * $quantity;
        }

        // Source can approve/reject, or global admin from either side
        $canApprove = $transfer->status === 'pending' && $canManageInventory && ($isSource || $isGlobalAdmin);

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
            'canCancel' => $canCancel,
            'canComplete' => $canComplete,
            'isSource' => $isSource,
            'isDestination' => $isDestination,
            'isGlobalAdmin' => $isGlobalAdmin,
        ]);
    }

    /**
     * Approve a transfer (with optional partial approval).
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
}
