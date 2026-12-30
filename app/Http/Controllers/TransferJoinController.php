<?php

namespace App\Http\Controllers;

use App\Models\Item;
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

class TransferJoinController extends Controller
{
    public function __construct(
        protected TransferService $transferService
    ) {}

    /**
     * Show the pairing code entry form.
     */
    public function showJoinForm(Location $location): Response
    {
        Gate::authorize('manageInventory', $location);

        // Get items from this location (for when joining as sender)
        $items = $location->items()
            ->with('storageLocations', 'activeCheckouts')
            ->orderBy('name')
            ->get(['id', 'location_id', 'name', 'sku', 'quantity_on_hand', 'quantity_split_by_location'])
            // Where outgoing stock can be taken from, for items tracked per storage location.
            ->map(fn (Item $item) => [
                'id' => $item->id,
                'name' => $item->name,
                'sku' => $item->sku,
                'quantity_on_hand' => $item->quantity_on_hand,
                'source_storage_location_choices' => $item->sourceStorageLocationChoices(),
            ]);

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

        // Get all locations the user can access (for multi-location selection)
        // For global admins, they can access ALL locations
        // For regular users, only get locations they're members of
        $user = $request->user();
        if ($user->isAdmin()) {
            $allUserLocations = \App\Models\Location::orderBy('name')
                ->select(['id', 'name'])
                ->get();
        } else {
            $allUserLocations = $user->activeLocations()
                ->select(['locations.id', 'locations.name'])
                ->get();
        }

        $userLocations = $allUserLocations
            ->map(function ($loc) use ($transfer) {
                // Determine the role each location would play
                $needsSource = $transfer->source_location_id === null;
                $needsDestination = $transfer->destination_location_id === null;
                $isExistingSource = $transfer->source_location_id === $loc->id;
                $isExistingDestination = $transfer->destination_location_id === $loc->id;

                // Determine if this location can join
                $canJoin = $needsSource || $needsDestination || $isExistingSource || $isExistingDestination;

                // Determine the role this location would have
                $role = null;
                if ($isExistingSource) {
                    $role = 'existing_source';
                } elseif ($isExistingDestination) {
                    $role = 'existing_destination';
                } elseif ($needsSource) {
                    $role = 'new_source';
                } elseif ($needsDestination) {
                    $role = 'new_destination';
                }

                return [
                    'id' => $loc->id,
                    'name' => $loc->name,
                    'can_join' => $canJoin,
                    'role' => $role,
                ];
            })
            ->filter(fn ($loc) => $loc['can_join']); // Only return locations that can join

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
                'transfer_type' => $transfer->effective_transfer_type,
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
            'user_locations' => $userLocations->values(), // All locations user can join with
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
                    'transfer_type' => $transfer->effective_transfer_type,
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

        // User is authenticated - get their locations with role information
        // For global admins, they can access ALL locations
        // For regular users, only get locations they're members of
        $user = auth()->user();
        if ($user->isAdmin()) {
            $allUserLocations = \App\Models\Location::orderBy('name')
                ->select(['id', 'name'])
                ->get();
        } else {
            $allUserLocations = $user->activeLocations()
                ->select(['locations.id', 'locations.name'])
                ->get();
        }

        $userLocations = $allUserLocations
            ->map(function ($loc) use ($transfer) {
                // Determine the role each location would play
                $needsSource = $transfer->source_location_id === null;
                $needsDestination = $transfer->destination_location_id === null;
                $isExistingSource = $transfer->source_location_id === $loc->id;
                $isExistingDestination = $transfer->destination_location_id === $loc->id;

                // Determine if this location can join
                $canJoin = $needsSource || $needsDestination || $isExistingSource || $isExistingDestination;

                // Determine the role this location would have
                $role = null;
                if ($isExistingSource) {
                    $role = 'existing_source';
                } elseif ($isExistingDestination) {
                    $role = 'existing_destination';
                } elseif ($needsSource) {
                    $role = 'new_source';
                } elseif ($needsDestination) {
                    $role = 'new_destination';
                }

                return [
                    'id' => $loc->id,
                    'name' => $loc->name,
                    'can_join' => $canJoin,
                    'role' => $role,
                ];
            })
            ->filter(fn ($loc) => $loc['can_join']); // Only return locations that can join

        // Auto-redirect ONLY if user belongs to exactly ONE location total (not just one that can join)
        // This ensures multi-location users always see the selection page, even if only one location can join
        if ($allUserLocations->count() === 1 && $userLocations->count() === 1) {
            $location = $userLocations->first();

            // Redirect directly to the join form for this location with the token
            return redirect()->route('locations.transfers.join', $location['id'])
                ->with('token', $token);
        }

        // Determine what's needed
        $needsSource = $transfer->source_location_id === null;
        $needsDestination = $transfer->destination_location_id === null;

        return Inertia::render('Transfers/JoinByToken', [
            'error' => null,
            'transfer' => [
                'id' => $transfer->id,
                'transfer_type' => $transfer->effective_transfer_type,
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
            'userLocations' => $userLocations->values(),
            'isAuthenticated' => true,
        ]);
    }

    /**
     * Join a transfer using a join token or pairing code.
     *
     * Supports both single-item (legacy) and multi-item formats:
     * - Legacy: item_id + quantity (single item)
     * - Multi-item: items[] array with each item having item_id, quantity, and transfer type
     */
    public function joinWithPairingCode(Request $request, Location $location)
    {
        Gate::authorize('manageInventory', $location);

        // Determine if multi-item format is being used
        $isMultiItem = $request->has('items') && is_array($request->input('items'));

        // Accept either token (new 64-char) or pairing_code (old 6-char) for backward compatibility
        $rules = [
            'token' => 'nullable|string|min:6',
            'pairing_code' => 'nullable|string|size:6',
            // Receipt configuration (for joining as receiver)
            'completion_option' => 'nullable|in:merge_suggested,merge_manual,create_new',
            'merge_with_item_id' => 'nullable|exists:items,id',
            'destination_storage_location_id' => 'nullable|integer',
            'new_item_name' => 'nullable|string|max:255',
            'new_item_sku' => 'nullable|string|max:255',
            'new_item_price' => 'nullable|numeric|min:0',
            'new_item_notes' => 'nullable|string',
        ];

        if ($isMultiItem) {
            // Multi-item format
            $rules['items'] = 'nullable|array';
            $rules['items.*.item_id'] = 'required|exists:items,id';
            $rules['items.*.quantity'] = 'required|integer|min:1';
            $rules['items.*.transfer_type'] = 'required|in:permanent,loan';
            $rules['items.*.expected_return_at'] = 'nullable|date|after:now';
            // Where the sender takes stock from (items tracked per storage location)
            $rules['items.*.source_storage_location_id'] = 'nullable|integer';
        } else {
            // Legacy single-item format
            $rules['item_id'] = 'nullable|exists:items,id';
            $rules['quantity'] = 'nullable|integer|min:1';
            $rules['transfer_type'] = 'nullable|in:permanent,loan';
            $rules['expected_return_at'] = 'nullable|date|after:now';
        }

        $validated = $request->validate($rules);

        // A chosen "receive into" location must be one of this (receiving) team's locations.
        if (isset($validated['completion_option'])) {
            $this->transferService->validateDestinationStorageLocation(
                $location,
                $validated['completion_option'],
                isset($validated['merge_with_item_id']) ? (int) $validated['merge_with_item_id'] : null,
                isset($validated['destination_storage_location_id']) ? (int) $validated['destination_storage_location_id'] : null,
                'destination_storage_location_id'
            );
        }

        // Convert legacy format to items array for unified processing
        if (!$isMultiItem && isset($validated['item_id']) && isset($validated['quantity'])) {
            $validated['items'] = [[
                'item_id' => $validated['item_id'],
                'quantity' => $validated['quantity'],
                'transfer_type' => $validated['transfer_type'] ?? 'permanent',
                'expected_return_at' => $validated['expected_return_at'] ?? null,
            ]];
        }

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
                // Sender needs to provide items and quantities
                $items = $validated['items'] ?? [];

                if (empty($items)) {
                    DB::rollBack();
                    return back()->withErrors(['item_id' => 'Please select at least one item to send.']);
                }

                // Validate all items first
                $totalQuantity = 0;
                $validatedItems = [];
                $usedLegacyFormat = !$isMultiItem;

                foreach ($items as $index => $itemData) {
                    $item = Item::findOrFail($itemData['item_id']);

                    // Use legacy error keys if legacy format was used
                    $itemIdKey = $usedLegacyFormat ? 'item_id' : "items.{$index}.item_id";
                    $quantityKey = $usedLegacyFormat ? 'quantity' : "items.{$index}.quantity";

                    if ($item->location_id !== $location->id) {
                        DB::rollBack();
                        return back()->withErrors([$itemIdKey => "Item '{$item->name}' does not belong to this location."]);
                    }
                    if ($item->available_quantity < $itemData['quantity']) {
                        DB::rollBack();
                        return back()->withErrors([$quantityKey => "Cannot transfer {$itemData['quantity']} units of '{$item->name}'. Only {$item->available_quantity} units available."]);
                    }

                    try {
                        $sourceStorageLocation = $item->resolveSourceStorageLocation(
                            isset($itemData['source_storage_location_id']) ? (int) $itemData['source_storage_location_id'] : null,
                            (int) $itemData['quantity'],
                            "items.{$index}.source_storage_location_id"
                        );
                    } catch (\Illuminate\Validation\ValidationException $e) {
                        DB::rollBack();

                        return back()->withErrors($e->errors());
                    }

                    $validatedItems[] = [
                        'item' => $item,
                        'quantity' => $itemData['quantity'],
                        'transfer_type' => $itemData['transfer_type'] ?? 'permanent',
                        'expected_return_at' => $itemData['expected_return_at'] ?? null,
                        'source_storage_location_id' => $sourceStorageLocation?->id,
                    ];
                    $totalQuantity += $itemData['quantity'];
                }

                if ($stockError = $this->transferService->lockAndCheckNewLines($validatedItems)) {
                    DB::rollBack();

                    return back()->withErrors(['items' => $stockError]);
                }

                // Set this location as source
                $transfer->update([
                    'source_location_id' => $location->id,
                    'quantity_requested' => $totalQuantity,
                    'sender_approved_at' => now(),
                    'sender_approved_by_user_id' => $request->user()->id,
                ]);

                // Create transfer items
                foreach ($validatedItems as $validatedItem) {
                    TransferItem::create([
                        'transfer_id' => $transfer->id,
                        'source_item_id' => $validatedItem['item']->id,
                        'quantity' => $validatedItem['quantity'],
                        'transfer_type' => $validatedItem['transfer_type'],
                        'expected_return_at' => $validatedItem['expected_return_at'],
                        'source_storage_location_id' => $validatedItem['source_storage_location_id'],
                    ]);

                    // Log history for each item
                    ItemHistory::log(
                        $validatedItem['item'],
                        'transfer_joined',
                        $request->user(),
                        null,
                        "{$location->name} joined as sender via pairing code (Transfer #{$transfer->id})",
                        ['transfer_id' => $transfer->id]
                    );
                }

                // Refresh to get updated approval status before checking
                $transfer->refresh();

                // Only notify receiver if they haven't approved yet AND both parties aren't already approved
                // If both parties have approved, we'll send TransferApprovedNotification below instead
                if (!$transfer->receiver_approved_at && !$transfer->isBothPartiesApproved()) {
                    $this->transferService->sendApprovalNotification($transfer, 'receiver');
                }
            } elseif ($needsDestination) {
                // Sender-initiated transfer: this location becomes the destination (receiver)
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
                    'destination_location_id' => $location->id,
                    'receiver_approved_at' => now(),
                    'receiver_approved_by_user_id' => $request->user()->id,
                ], $receiptConfig));

                // Log history for existing items
                $sourceItem = $transfer->transferItems->first()?->sourceItem;
                if ($sourceItem) {
                    ItemHistory::log(
                        $sourceItem,
                        'transfer_joined',
                        $request->user(),
                        null,
                        "{$location->name} joined as receiver via pairing code (Transfer #{$transfer->id})",
                        ['transfer_id' => $transfer->id]
                    );
                }

                // Refresh to get updated approval status before checking
                $transfer->refresh();

                // Only notify sender if they haven't approved yet AND both parties aren't already approved
                // If both parties have approved, we'll send TransferApprovedNotification below instead
                if (!$transfer->sender_approved_at && !$transfer->isBothPartiesApproved()) {
                    $this->transferService->sendApprovalNotification($transfer, 'sender');
                }
            } elseif ($isExistingSource && !$transfer->sender_approved_at) {
                // Source is already this location, just approve
                $transfer->update([
                    'sender_approved_at' => now(),
                    'sender_approved_by_user_id' => $request->user()->id,
                ]);
            } elseif ($isExistingDestination && !$transfer->receiver_approved_at) {
                // Destination is already this location, just approve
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
            }

            // Check if both parties have now approved
            $transfer->refresh();
            if ($transfer->sender_approved_at && $transfer->receiver_approved_at && $transfer->source_location_id && $transfer->destination_location_id) {
                // Note: Join token transfers are exclusively for ad-hoc (non-trusted) transfers,
                // so no trust charge is applied here. Trust charges only apply to trusted transfers.
                if ($stockError = $this->transferService->lockAndCheckSourceStock($transfer)) {
                    DB::rollBack();

                    return back()->withErrors(['error' => $stockError]);
                }

                $this->transferService->finalizeFullApproval($transfer, $request->user(), false);
            }

            DB::commit();

            // Determine success message based on transfer status and type
            if ($transfer->status === 'completed') {
                $message = 'Transfer joined, approved, and completed! Items have been received.';
            } elseif ($transfer->status === 'approved') {
                $message = 'Transfer joined and fully approved! You can now complete the transfer to receive the items.';
            } else {
                $message = 'Successfully joined transfer. Waiting for the other party to approve.';
            }

            // If the joiner is the receiver on an ad-hoc transfer and receipt isn't configured yet,
            // take them to the dedicated configuration step first.
            $redirectRoute = 'locations.transfers.show';
            if ($transfer->destination_location_id === $location->id
                && !$transfer->is_trusted_transfer
                && !$transfer->receipt_configured_at) {
                $redirectRoute = 'locations.transfers.configure-receipt';
            }

            return redirect()->route($redirectRoute, [$location, $transfer])
                ->with('success', $message);
        } catch (\Exception $e) {
            DB::rollBack();
            \Log::error('Failed to join transfer', ['exception' => $e, 'transfer_id' => $transfer->id]);
            return back()->withErrors(['error' => 'Failed to join transfer. Please try again.']);
        }
    }
}
