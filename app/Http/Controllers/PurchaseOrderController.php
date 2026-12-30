<?php

namespace App\Http\Controllers;

use App\Models\Item;
use App\Models\ItemHistory;
use App\Models\Location;
use App\Models\PurchaseOrder;
use App\Models\PurchaseOrderItem;
use App\Models\ShoppingListItem;
use App\Models\User;
use App\Models\Vendor;
use App\Notifications\PurchaseOrderItemsReceivedNotification;
use App\Notifications\PurchaseOrderItemsUnreceivedNotification;
use App\Notifications\ShoppingListItemOrderedNotification;
use App\Support\PackOrder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

class PurchaseOrderController extends Controller
{
    /**
     * Display purchase orders for a location.
     */
    public function index(Request $request, Location $location): Response
    {
        Gate::authorize('viewPurchaseOrders', $location);

        $query = $location->purchaseOrders()
            ->with(['vendor:id,name', 'orderedBy:id,name']);

        // Filter by status
        if ($request->filled('status')) {
            $query->where('status', $request->status);
        }

        // Search by order number or tracking number
        if ($request->filled('search')) {
            $search = $request->search;
            $query->where(function ($q) use ($search) {
                $q->where('order_number', 'like', "%{$search}%")
                  ->orWhere('tracking_number', 'like', "%{$search}%");
            });
        }

        $orders = $query->latest('created_at')
            ->paginate(20)
            ->through(fn($order) => [
                'id' => $order->id,
                'order_number' => $order->order_number,
                'vendor' => [
                    'id' => $order->vendor->id,
                    'name' => $order->vendor->name,
                ],
                'status' => $order->status,
                'order_date' => $order->order_date->format('Y-m-d'),
                'tracking_number' => $order->tracking_number,
                'total_items' => $order->total_items,
                'ordered_by' => $order->orderedBy->name,
                'created_at' => $order->created_at,
            ]);

        return Inertia::render('Locations/PurchaseOrders/Index', [
            'location' => $location,
            'orders' => $orders,
            'filters' => $request->only(['status', 'search']),
            'can' => [
                'managePurchaseOrders' => Gate::allows('managePurchaseOrders', $location),
            ],
        ]);
    }

    /**
     * Show the form for creating a new purchase order.
     */
    public function create(Request $request, Location $location): Response
    {
        Gate::authorize('managePurchaseOrders', $location);

        // Get selected shopping list items if provided
        $selectedItems = [];
        if ($request->filled('shopping_list_items')) {
            $itemIds = explode(',', $request->shopping_list_items);
            $selectedItems = ShoppingListItem::whereIn('id', $itemIds)
                ->where('location_id', $location->id)
                ->whereNull('trusted_location_id') // requested with a transfer instead
                ->with(['item.vendors', 'vendor'])
                ->get()
                ->map(fn($listItem) => [
                    'shopping_list_item_id' => $listItem->id,
                    'item_id' => $listItem->item_id,
                    'item_name' => $listItem->item_name,
                    // Units needed; the form rounds up to whole packs of the order's vendor.
                    'quantity' => $listItem->quantity,
                    // vendor id => pack size, so the form can follow a change of vendor.
                    'pack_sizes' => (object) ($listItem->item?->vendors
                        ->mapWithKeys(fn ($vendor) => [$vendor->id => max(1, (int) $vendor->pivot->pack_size)])
                        ->all() ?? []),
                    'unit_cost' => $listItem->item?->cost,
                    'notes' => $listItem->notes,
                    'vendor_id' => $listItem->vendor_id,
                ]);
        }

        $vendors = \App\Models\Vendor::forLocation($location->id)
            ->orderBy('name')
            ->get(['id', 'name', 'is_global']);

        return Inertia::render('Locations/PurchaseOrders/Create', [
            'location' => $location,
            'vendors' => $vendors,
            'selectedItems' => $selectedItems,
        ]);
    }

    /**
     * Store a newly created purchase order.
     */
    public function store(Request $request, Location $location): RedirectResponse
    {
        Gate::authorize('managePurchaseOrders', $location);

        $validated = $request->validate([
            'vendor_id' => 'required|exists:vendors,id',
            'order_date' => 'required|date',
            'vendor_order_number' => 'nullable|string|max:255',
            'tracking_number' => 'nullable|string|max:255',
            'expected_delivery_date' => 'nullable|date|after_or_equal:order_date',
            'notes' => 'nullable|string',
            'confirmation_file' => 'nullable|file|mimes:pdf,png,jpg,jpeg|max:10240', // 10MB max
            'items' => 'required|array|min:1',
            'items.*.item_id' => 'nullable|exists:items,id',
            'items.*.item_name' => 'required|string|max:255',
            'items.*.quantity_ordered' => 'required|integer|min:1',
            'items.*.packs_ordered' => 'nullable|integer|min:1',
            'items.*.pack_size' => 'nullable|integer|min:1',
            'items.*.unit_cost' => 'nullable|numeric|min:0',
            'items.*.notes' => 'nullable|string',
            'shopping_list_item_ids' => 'nullable|array',
            'shopping_list_item_ids.*' => 'exists:shopping_list_items,id',
        ]);

        DB::transaction(function () use ($validated, $location, $request, &$order) {
            // Fetch shopping list items BEFORE deletion to get added_by users for notifications
            $shoppingListItemsByUser = [];
            $shoppingListItemsMap = [];

            if (!empty($validated['shopping_list_item_ids'])) {
                $shoppingListItems = ShoppingListItem::whereIn('id', $validated['shopping_list_item_ids'])
                    ->where('location_id', $location->id)
                    ->whereNull('trusted_location_id')
                    ->with('addedBy')
                    ->get();

                // Create a map of shopping list item ID to the item data
                foreach ($shoppingListItems as $slItem) {
                    $shoppingListItemsMap[$slItem->id] = $slItem;
                }

                // Group items by user for notifications
                foreach ($shoppingListItems as $slItem) {
                    if ($slItem->added_by) {
                        if (!isset($shoppingListItemsByUser[$slItem->added_by])) {
                            $shoppingListItemsByUser[$slItem->added_by] = [];
                        }
                        $shoppingListItemsByUser[$slItem->added_by][] = [
                            'shopping_list_item_id' => $slItem->id,
                            'name' => $slItem->item_name,
                            'quantity' => $slItem->quantity,
                        ];
                    }
                }
            }

            // Handle file upload if provided
            $confirmationFilePath = null;
            if ($request->hasFile('confirmation_file')) {
                $file = $request->file('confirmation_file');
                // Store in a temporary location first, we'll move it after we have the order ID
                $tempPath = $file->store('temp');
            }

            // Create purchase order
            $order = $location->purchaseOrders()->create([
                'vendor_id' => $validated['vendor_id'],
                'order_date' => $validated['order_date'],
                'vendor_order_number' => $validated['vendor_order_number'] ?? null,
                'tracking_number' => $validated['tracking_number'] ?? null,
                'expected_delivery_date' => $validated['expected_delivery_date'] ?? null,
                'notes' => $validated['notes'] ?? null,
                'ordered_by' => auth()->id(),
                'status' => PurchaseOrder::STATUS_DRAFT,
            ]);

            // Move file to final location if uploaded
            if (isset($tempPath)) {
                $extension = $request->file('confirmation_file')->getClientOriginalExtension();
                $filename = 'confirmation_' . time() . '.' . $extension;
                $finalPath = "purchase_orders/{$location->id}/{$order->id}/{$filename}";

                // Move from temp to final location
                \Storage::move($tempPath, $finalPath);

                // Update order with file path
                $order->update(['confirmation_file_path' => $finalPath]);
            }

            // Create order items and track shopping_list_item_id
            foreach ($validated['items'] as $index => $itemData) {
                // Try to find matching shopping list item by comparing item details
                $shoppingListItemId = null;

                // If we have shopping list items, try to match this item to a shopping list item
                if (!empty($shoppingListItemsMap)) {
                    foreach ($shoppingListItemsMap as $slId => $slItem) {
                        // Match by item_name and quantity (or item_id if available)
                        $itemIdMatch = isset($itemData['item_id']) && $slItem->item_id == $itemData['item_id'];
                        $nameMatch = $slItem->item_name === $itemData['item_name'];

                        if ($itemIdMatch || $nameMatch) {
                            $shoppingListItemId = $slId;
                            // Remove from map so we don't match it again
                            unset($shoppingListItemsMap[$slId]);
                            break;
                        }
                    }
                }

                $packSize = PurchaseOrderItem::currentPackSize($itemData['item_id'] ?? null, (int) $validated['vendor_id']);

                $order->items()->create([
                    'item_id' => $itemData['item_id'] ?? null,
                    'item_name' => $itemData['item_name'],
                    ...$this->orderedAmounts($itemData, $packSize),
                    'unit_cost' => $itemData['unit_cost'] ?? null,
                    'notes' => $itemData['notes'] ?? null,
                    'shopping_list_item_id' => $shoppingListItemId,
                ]);
            }

            // Send notifications to users whose shopping list items were ordered
            foreach ($shoppingListItemsByUser as $userId => $items) {
                $user = User::find($userId);
                if ($user) {
                    $user->notify(new ShoppingListItemOrderedNotification($order, $items));
                }
            }

            // Auto-subscribe users who added shopping list items to this purchase order
            foreach ($shoppingListItemsByUser as $userId => $items) {
                // Use firstOrCreate to avoid duplicate subscription errors
                $order->subscribers()->syncWithoutDetaching([$userId]);
            }

            // Delete shopping list items if provided
            if (!empty($validated['shopping_list_item_ids'])) {
                ShoppingListItem::whereIn('id', $validated['shopping_list_item_ids'])
                    ->where('location_id', $location->id)
                    ->whereNull('trusted_location_id')
                    ->delete();
            }
        });

        return redirect()
            ->route('locations.purchase-orders.index', $location)
            ->with('success', 'Purchase order created successfully.');
    }

    /**
     * Show the form for editing the specified purchase order.
     */
    public function edit(Location $location, PurchaseOrder $purchaseOrder): Response
    {
        Gate::authorize('managePurchaseOrders', $location);

        abort_if($purchaseOrder->location_id !== $location->id, 404);

        // Only allow editing draft or ordered purchase orders
        abort_if(
            !in_array($purchaseOrder->status, [PurchaseOrder::STATUS_DRAFT, PurchaseOrder::STATUS_ORDERED]),
            403,
            'Cannot edit purchase orders with status: ' . $purchaseOrder->status
        );

        $purchaseOrder->load(['vendor', 'items']);

        // Get all vendors for the dropdown
        $vendors = Vendor::where(function ($query) use ($location) {
            $query->where('is_global', true)
                ->orWhere('location_id', $location->id);
        })->orderBy('name')->get();

        return Inertia::render('Locations/PurchaseOrders/Edit', [
            'location' => $location,
            'vendors' => $vendors,
            'order' => [
                'id' => $purchaseOrder->id,
                'order_number' => $purchaseOrder->order_number,
                'vendor_id' => $purchaseOrder->vendor_id,
                'vendor_order_number' => $purchaseOrder->vendor_order_number,
                'order_date' => $purchaseOrder->order_date->format('Y-m-d'),
                'tracking_number' => $purchaseOrder->tracking_number,
                'expected_delivery_date' => $purchaseOrder->expected_delivery_date?->format('Y-m-d'),
                'notes' => $purchaseOrder->notes,
                'confirmation_file_path' => $purchaseOrder->confirmation_file_path,
                'items' => $purchaseOrder->items->map(fn($item) => [
                    'id' => $item->id,
                    'item_id' => $item->item_id,
                    'item_name' => $item->item_name,
                    'quantity_ordered' => $item->quantity_ordered,
                    'quantity_received' => $item->quantity_received,
                    'pack_size' => $item->pack_size,
                    'packs_ordered' => $item->packs_ordered,
                    'unit_cost' => $item->unit_cost,
                    'notes' => $item->notes,
                ]),
            ],
        ]);
    }

    /**
     * Display a specific purchase order.
     */
    public function show(Request $request, Location $location, PurchaseOrder $purchaseOrder): Response
    {
        Gate::authorize('viewPurchaseOrders', $location);

        abort_if($purchaseOrder->location_id !== $location->id, 404);

        $purchaseOrder->load(['vendor', 'orderedBy:id,name', 'items.item']);

        // Check if current user is subscribed
        $isSubscribed = $purchaseOrder->subscribers()
            ->where('user_id', $request->user()->id)
            ->exists();

        return Inertia::render('Locations/PurchaseOrders/Show', [
            'location' => $location,
            'order' => [
                'id' => $purchaseOrder->id,
                'order_number' => $purchaseOrder->order_number,
                'vendor_order_number' => $purchaseOrder->vendor_order_number,
                'vendor' => [
                    'id' => $purchaseOrder->vendor->id,
                    'name' => $purchaseOrder->vendor->name,
                ],
                'status' => $purchaseOrder->status,
                'order_date' => $purchaseOrder->order_date->format('Y-m-d'),
                'tracking_number' => $purchaseOrder->tracking_number,
                'expected_delivery_date' => $purchaseOrder->expected_delivery_date?->format('Y-m-d'),
                'notes' => $purchaseOrder->notes,
                'confirmation_file_path' => $purchaseOrder->confirmation_file_path,
                'confirmation_file_url' => $purchaseOrder->confirmation_file_path
                    ? route('locations.purchase-orders.download-confirmation', [$location, $purchaseOrder])
                    : null,
                'ordered_by' => $purchaseOrder->orderedBy->name,
                'created_at' => $purchaseOrder->created_at,
                'is_subscribed' => $isSubscribed,
                'items' => $purchaseOrder->items->map(fn($item) => [
                    'id' => $item->id,
                    'item_id' => $item->item_id,
                    'item_name' => $item->item_name,
                    'quantity_ordered' => $item->quantity_ordered,
                    'quantity_received' => $item->quantity_received,
                    'remaining_quantity' => $item->remaining_quantity,
                    'pack_size' => $item->pack_size,
                    'packs_ordered' => $item->packs_ordered,
                    'unit_cost' => $item->unit_cost,
                    'notes' => $item->notes,
                ]),
            ],
            'can' => [
                'managePurchaseOrders' => Gate::allows('managePurchaseOrders', $location),
            ],
        ]);
    }

    /**
     * Update the specified purchase order.
     */
    public function update(Request $request, Location $location, PurchaseOrder $purchaseOrder): RedirectResponse
    {
        Gate::authorize('managePurchaseOrders', $location);

        abort_if($purchaseOrder->location_id !== $location->id, 404);

        // Only allow editing draft or ordered purchase orders
        abort_if(
            !in_array($purchaseOrder->status, [PurchaseOrder::STATUS_DRAFT, PurchaseOrder::STATUS_ORDERED]),
            403,
            'Cannot edit purchase orders with status: ' . $purchaseOrder->status
        );

        $validated = $request->validate([
            'vendor_id' => 'required|exists:vendors,id',
            'order_date' => 'required|date',
            'vendor_order_number' => 'nullable|string|max:255',
            'tracking_number' => 'nullable|string|max:255',
            'expected_delivery_date' => 'nullable|date|after_or_equal:order_date',
            'notes' => 'nullable|string',
            'confirmation_file' => 'nullable|file|mimes:pdf,png,jpg,jpeg|max:10240', // 10MB max
            'items' => 'required|array|min:1',
            'items.*.id' => 'nullable|exists:purchase_order_items,id',
            'items.*.item_id' => 'nullable|exists:items,id',
            'items.*.item_name' => 'required|string|max:255',
            'items.*.quantity_ordered' => 'required|integer|min:1',
            'items.*.packs_ordered' => 'nullable|integer|min:1',
            'items.*.pack_size' => 'nullable|integer|min:1',
            'items.*.quantity_received' => 'nullable|integer|min:0',
            'items.*.unit_cost' => 'nullable|numeric|min:0',
            'items.*.notes' => 'nullable|string',
        ]);

        // Lines already on the order keep the pack size saved when they were added; new lines
        // take the vendor's current one. Quantities are then rounded up to whole packs.
        foreach ($validated['items'] as $index => $itemData) {
            $existingLine = isset($itemData['id']) ? $purchaseOrder->items()->find($itemData['id']) : null;
            $packSize = $existingLine
                ? max(1, (int) $existingLine->pack_size)
                : PurchaseOrderItem::currentPackSize($itemData['item_id'] ?? null, (int) $validated['vendor_id']);

            $validated['items'][$index] = array_merge($itemData, $this->orderedAmounts($itemData, $packSize));
        }

        // Validate that quantity_ordered is not less than quantity_received for existing items
        foreach ($validated['items'] as $itemData) {
            if (isset($itemData['id']) && isset($itemData['quantity_received'])) {
                if ($itemData['quantity_ordered'] < $itemData['quantity_received']) {
                    return back()->withErrors([
                        'items' => 'Cannot reduce quantity ordered below quantity already received.'
                    ]);
                }
            }
        }

        DB::transaction(function () use ($validated, $location, $purchaseOrder, $request) {
            // Handle file upload if provided
            if ($request->hasFile('confirmation_file')) {
                // Delete old file if exists
                if ($purchaseOrder->confirmation_file_path) {
                    \Storage::delete($purchaseOrder->confirmation_file_path);
                }

                $file = $request->file('confirmation_file');
                $extension = $file->getClientOriginalExtension();
                $filename = 'confirmation_' . time() . '.' . $extension;
                $finalPath = "purchase_orders/{$location->id}/{$purchaseOrder->id}/{$filename}";

                $file->storeAs(dirname($finalPath), basename($finalPath));
                $validated['confirmation_file_path'] = $finalPath;
            }

            // Update purchase order
            $purchaseOrder->update([
                'vendor_id' => $validated['vendor_id'],
                'order_date' => $validated['order_date'],
                'vendor_order_number' => $validated['vendor_order_number'] ?? null,
                'tracking_number' => $validated['tracking_number'] ?? null,
                'expected_delivery_date' => $validated['expected_delivery_date'] ?? null,
                'notes' => $validated['notes'] ?? null,
                'confirmation_file_path' => $validated['confirmation_file_path'] ?? $purchaseOrder->confirmation_file_path,
            ]);

            // Get existing item IDs
            $existingItemIds = collect($validated['items'])
                ->pluck('id')
                ->filter()
                ->toArray();

            // Delete items that are not in the update (but only if they haven't been received)
            $purchaseOrder->items()
                ->whereNotIn('id', $existingItemIds)
                ->where('quantity_received', 0)
                ->delete();

            // Update or create items
            foreach ($validated['items'] as $itemData) {
                if (isset($itemData['id'])) {
                    // Update existing item (only if not received)
                    $existingItem = $purchaseOrder->items()->find($itemData['id']);
                    if ($existingItem && $existingItem->quantity_received == 0) {
                        $existingItem->update([
                            'item_id' => $itemData['item_id'] ?? null,
                            'item_name' => $itemData['item_name'],
                            'quantity_ordered' => $itemData['quantity_ordered'],
                            'packs_ordered' => $itemData['packs_ordered'],
                            'unit_cost' => $itemData['unit_cost'] ?? null,
                            'notes' => $itemData['notes'] ?? null,
                        ]);
                    } elseif ($existingItem) {
                        // Item has been received, only update quantity_ordered if it's >= quantity_received
                        $existingItem->update([
                            'quantity_ordered' => $itemData['quantity_ordered'],
                            'packs_ordered' => $itemData['packs_ordered'],
                            'unit_cost' => $itemData['unit_cost'] ?? null,
                            'notes' => $itemData['notes'] ?? null,
                        ]);
                    }
                } else {
                    // Create new item
                    $purchaseOrder->items()->create([
                        'item_id' => $itemData['item_id'] ?? null,
                        'item_name' => $itemData['item_name'],
                        'quantity_ordered' => $itemData['quantity_ordered'],
                        'pack_size' => $itemData['pack_size'],
                        'packs_ordered' => $itemData['packs_ordered'],
                        'unit_cost' => $itemData['unit_cost'] ?? null,
                        'notes' => $itemData['notes'] ?? null,
                    ]);
                }
            }
        });

        return redirect()
            ->route('locations.purchase-orders.show', [$location, $purchaseOrder])
            ->with('success', 'Purchase order updated successfully.');
    }

    /**
     * Show the form for receiving a purchase order.
     */
    public function receive(Location $location, PurchaseOrder $purchaseOrder): Response
    {
        Gate::authorize('managePurchaseOrders', $location);

        abort_if($purchaseOrder->location_id !== $location->id, 404);
        abort_if($purchaseOrder->status === PurchaseOrder::STATUS_CANCELLED, 403, 'Cannot receive cancelled order.');

        $purchaseOrder->load(['vendor', 'items.item.storageLocations']);

        return Inertia::render('Locations/PurchaseOrders/Receive', [
            'location' => $location,
            'order' => [
                'id' => $purchaseOrder->id,
                'order_number' => $purchaseOrder->order_number,
                'vendor' => [
                    'id' => $purchaseOrder->vendor->id,
                    'name' => $purchaseOrder->vendor->name,
                ],
                'order_date' => $purchaseOrder->order_date->format('Y-m-d'),
                'tracking_number' => $purchaseOrder->tracking_number,
                'items' => $purchaseOrder->items->map(fn($item) => [
                    'id' => $item->id,
                    'item_id' => $item->item_id,
                    'item_name' => $item->item_name,
                    'quantity_ordered' => $item->quantity_ordered,
                    'quantity_received' => $item->quantity_received,
                    'remaining_quantity' => $item->remaining_quantity,
                    'pack_size' => $item->pack_size,
                    'unit_cost' => $item->unit_cost,
                    'quantity_to_receive' => 0, // Default to 0; user must confirm each line
                    // For items tracked per storage location: where received stock can go.
                    'storage_location_choices' => $item->item?->storageLocationChoices() ?? [],
                    'default_storage_location_id' => $item->item?->defaultReceivingStorageLocation()?->id,
                ]),
            ],
        ]);
    }

    /**
     * Process receiving items for a purchase order.
     */
    public function processReceive(Request $request, Location $location, PurchaseOrder $purchaseOrder): RedirectResponse
    {
        Gate::authorize('managePurchaseOrders', $location);

        abort_if($purchaseOrder->location_id !== $location->id, 404);
        abort_if($purchaseOrder->status === PurchaseOrder::STATUS_CANCELLED, 403, 'Cannot receive cancelled order.');

        $validated = $request->validate([
            'items' => 'required|array',
            'items.*.id' => 'required|exists:purchase_order_items,id',
            // Units, or for lines ordered in packs: whole packs plus loose units, which the
            // server turns into units using the pack size saved on the line.
            'items.*.quantity_to_receive' => 'nullable|integer|min:0',
            'items.*.packs_to_receive' => 'nullable|integer|min:0',
            'items.*.loose_units' => 'nullable|integer|min:0',
            // Destination for items tracked per storage location; defaults to the location
            // holding the most of the item when omitted.
            'items.*.storage_location_id' => 'nullable|integer',
        ]);

        // Validate all items before starting the transaction
        $validationErrors = [];
        foreach ($validated['items'] as $index => $itemData) {
            $orderItem = $purchaseOrder->items()->find($itemData['id']);
            if (!$orderItem) {
                continue;
            }

            $quantityToReceive = $this->unitsEntered($orderItem, $itemData, 'quantity_to_receive', 'packs_to_receive');
            $validated['items'][$index]['quantity_to_receive'] = $quantityToReceive;

            if ($quantityToReceive <= 0) {
                continue;
            }

            // Validate we're not receiving more than ordered
            $maxReceivable = $orderItem->quantity_ordered - $orderItem->quantity_received;
            if ($quantityToReceive > $maxReceivable) {
                $validationErrors["items.{$index}.quantity_to_receive"] = [
                    "Cannot receive {$quantityToReceive} units of {$orderItem->item_name}. Only {$maxReceivable} units remaining to receive."
                ];
            }

            $linkedItem = $orderItem->item_id ? Item::find($orderItem->item_id) : null;
            if ($linkedItem && $linkedItem->location_id === $location->id) {
                try {
                    $linkedItem->resolveReceivingStorageLocation($itemData['storage_location_id'] ?? null, "items.{$index}.storage_location_id");
                } catch (ValidationException $e) {
                    $validationErrors += $e->errors();
                }
            }
        }

        // If there are validation errors, throw ValidationException
        if (!empty($validationErrors)) {
            throw ValidationException::withMessages($validationErrors);
        }

        DB::transaction(function () use ($validated, $purchaseOrder, $location) {
            $receivedSummary = [];
            $receivedItems = [];

            foreach ($validated['items'] as $itemData) {
                $orderItem = $purchaseOrder->items()->findOrFail($itemData['id']);
                $quantityToReceive = $itemData['quantity_to_receive'];

                if ($quantityToReceive <= 0) {
                    continue;
                }

                // Update order item received quantity
                $orderItem->quantity_received += $quantityToReceive;
                $orderItem->save();

                // Track received items for notifications
                $receivedItems[] = [
                    'name' => $orderItem->item_name,
                    'quantity_received' => $quantityToReceive,
                ];

                // If linked to an inventory item, update quantity on hand
                if ($orderItem->item_id) {
                    $item = Item::find($orderItem->item_id);
                    if ($item && $item->location_id === $location->id) {
                        // For items split by storage location, goes into the chosen location (or
                        // the default receiving location); records the movement and schedules a
                        // low-stock check.
                        // Record where the stock actually went (the default location when none was
                        // chosen), so un-receiving takes it back out of the same place.
                        $chosenStorageLocation = $item->resolveReceivingStorageLocation($itemData['storage_location_id'] ?? null, 'storage_location_id');
                        $storageLocation = $item->receiveQuantity($quantityToReceive, $chosenStorageLocation, "Received on purchase order {$purchaseOrder->order_number}");

                        // Create item history entry
                        // Build notes with vendor order number if available
                        $historyNotes = null;
                        if ($purchaseOrder->vendor && $purchaseOrder->vendor_order_number) {
                            $historyNotes = "{$purchaseOrder->vendor->name} Order: {$purchaseOrder->vendor_order_number}";
                        }

                        ItemHistory::create([
                            'item_id' => $item->id,
                            'location_id' => $location->id,
                            'event_type' => 'purchase_order_received',
                            'user_id' => auth()->id(),
                            'quantity_change' => $quantityToReceive,
                            'notes' => $historyNotes,
                            'metadata' => [
                                'purchase_order_id' => $purchaseOrder->id,
                                'purchase_order_number' => $purchaseOrder->order_number,
                                'quantity_after' => $item->quantity_on_hand,
                                'vendor_name' => $purchaseOrder->vendor->name,
                                'storage_location_id' => $storageLocation?->id,
                                'storage_location_path' => $storageLocation?->path,
                                'pack_size' => $orderItem->pack_size,
                            ],
                        ]);

                        $receivedSummary[] = "{$item->name}: {$quantityToReceive} units";
                    }
                } else {
                    $receivedSummary[] = "{$orderItem->item_name}: {$quantityToReceive} units";
                }
            }

            // Update order status
            $purchaseOrder->updateStatus();

            // Send notifications to subscribed users if items were received
            if (!empty($receivedItems)) {
                // Refresh the purchase order to get updated status
                $purchaseOrder->refresh();

                $isFullyReceived = $purchaseOrder->status === PurchaseOrder::STATUS_RECEIVED;

                // Get all subscribers and send notifications
                $subscribers = $purchaseOrder->subscribers;
                foreach ($subscribers as $subscriber) {
                    $subscriber->notify(new PurchaseOrderItemsReceivedNotification(
                        $purchaseOrder,
                        $receivedItems,
                        $isFullyReceived
                    ));
                }
            }
        });

        return redirect()
            ->route('locations.purchase-orders.show', [$location, $purchaseOrder])
            ->with('success', 'Items received successfully.');
    }

    /**
     * Show the form for un-receiving a purchase order.
     */
    public function unreceive(Location $location, PurchaseOrder $purchaseOrder): Response
    {
        Gate::authorize('managePurchaseOrders', $location);

        abort_if($purchaseOrder->location_id !== $location->id, 404);
        abort_if($purchaseOrder->status === PurchaseOrder::STATUS_CANCELLED, 403, 'Cannot un-receive cancelled order.');
        abort_if($purchaseOrder->status === PurchaseOrder::STATUS_DRAFT, 403, 'Cannot un-receive draft order.');
        abort_if($purchaseOrder->status === PurchaseOrder::STATUS_ORDERED, 403, 'No items have been received yet.');

        $purchaseOrder->load(['vendor', 'items.item']);

        // Filter to only show items that have been received
        $receivedItems = $purchaseOrder->items->filter(fn($item) => $item->quantity_received > 0);

        abort_if($receivedItems->isEmpty(), 403, 'No items have been received yet.');

        return Inertia::render('Locations/PurchaseOrders/Unreceive', [
            'location' => $location,
            'order' => [
                'id' => $purchaseOrder->id,
                'order_number' => $purchaseOrder->order_number,
                'vendor' => [
                    'id' => $purchaseOrder->vendor->id,
                    'name' => $purchaseOrder->vendor->name,
                ],
                'order_date' => $purchaseOrder->order_date->format('Y-m-d'),
                'tracking_number' => $purchaseOrder->tracking_number,
                'status' => $purchaseOrder->status,
                'items' => $receivedItems->map(fn($item) => [
                    'id' => $item->id,
                    'item_id' => $item->item_id,
                    'item_name' => $item->item_name,
                    'quantity_ordered' => $item->quantity_ordered,
                    'quantity_received' => $item->quantity_received,
                    'pack_size' => $item->pack_size,
                    'unit_cost' => $item->unit_cost,
                    'quantity_to_unreceive' => 0, // Default to 0
                ])->values(),
            ],
        ]);
    }

    /**
     * Process un-receiving items for a purchase order.
     */
    public function processUnreceive(Request $request, Location $location, PurchaseOrder $purchaseOrder): RedirectResponse
    {
        Gate::authorize('managePurchaseOrders', $location);

        abort_if($purchaseOrder->location_id !== $location->id, 404);
        abort_if($purchaseOrder->status === PurchaseOrder::STATUS_CANCELLED, 403, 'Cannot un-receive cancelled order.');

        $validated = $request->validate([
            'items' => 'required|array',
            'items.*.id' => 'required|exists:purchase_order_items,id',
            'items.*.quantity_to_unreceive' => 'nullable|integer|min:0',
            'items.*.packs_to_unreceive' => 'nullable|integer|min:0',
            'items.*.loose_units' => 'nullable|integer|min:0',
        ]);

        // Validate all items before starting the transaction
        $validationErrors = [];
        foreach ($validated['items'] as $index => $itemData) {
            $orderItem = $purchaseOrder->items()->find($itemData['id']);
            if (!$orderItem) {
                continue;
            }

            $quantityToUnreceive = $this->unitsEntered($orderItem, $itemData, 'quantity_to_unreceive', 'packs_to_unreceive');
            $validated['items'][$index]['quantity_to_unreceive'] = $quantityToUnreceive;

            if ($quantityToUnreceive <= 0) {
                continue;
            }

            // Validate we're not un-receiving more than received
            if ($quantityToUnreceive > $orderItem->quantity_received) {
                $validationErrors["items.{$index}.quantity_to_unreceive"] = [
                    "Cannot un-receive {$quantityToUnreceive} units of {$orderItem->item_name}. Only {$orderItem->quantity_received} units have been received."
                ];
                continue;
            }

            // If linked to an inventory item, validate we have enough quantity
            if ($orderItem->item_id) {
                $item = Item::find($orderItem->item_id);
                if ($item && $item->location_id === $location->id) {
                    if ($item->quantity_on_hand < $quantityToUnreceive) {
                        $validationErrors["items.{$index}.quantity_to_unreceive"] = [
                            "Cannot un-receive {$quantityToUnreceive} units of {$item->name}. Only {$item->quantity_on_hand} units available in inventory."
                        ];
                    }
                }
            }
        }

        // If there are validation errors, throw ValidationException
        if (!empty($validationErrors)) {
            throw ValidationException::withMessages($validationErrors);
        }

        DB::transaction(function () use ($validated, $purchaseOrder, $location) {
            $unreceivedSummary = [];
            $unreceivedItems = [];

            foreach ($validated['items'] as $itemData) {
                $orderItem = $purchaseOrder->items()->findOrFail($itemData['id']);
                $quantityToUnreceive = $itemData['quantity_to_unreceive'];

                if ($quantityToUnreceive <= 0) {
                    continue;
                }

                // Update order item received quantity
                $orderItem->quantity_received -= $quantityToUnreceive;
                $orderItem->save();

                // Track unreceived items for notifications
                $unreceivedItems[] = [
                    'name' => $orderItem->item_name,
                    'quantity_unreceived' => $quantityToUnreceive,
                ];

                // If linked to an inventory item, update quantity on hand
                if ($orderItem->item_id) {
                    $item = Item::find($orderItem->item_id);
                    if ($item && $item->location_id === $location->id) {
                        // Taken back out of the storage locations this order was received into.
                        $removedByLocation = $this->removeUnreceivedStock($item, $purchaseOrder, $quantityToUnreceive);

                        // Create item history entry
                        // Build notes with vendor order number if available
                        $historyNotes = null;
                        if ($purchaseOrder->vendor && $purchaseOrder->vendor_order_number) {
                            $historyNotes = "{$purchaseOrder->vendor->name} Order: {$purchaseOrder->vendor_order_number}";
                        }

                        ItemHistory::create([
                            'item_id' => $item->id,
                            'location_id' => $location->id,
                            'event_type' => 'purchase_order_unreceived',
                            'user_id' => auth()->id(),
                            'quantity_change' => -$quantityToUnreceive, // Negative for un-receive
                            'notes' => $historyNotes,
                            'metadata' => [
                                'purchase_order_id' => $purchaseOrder->id,
                                'purchase_order_number' => $purchaseOrder->order_number,
                                'quantity_after' => $item->quantity_on_hand,
                                'vendor_name' => $purchaseOrder->vendor->name,
                                // storage location id => quantity taken from it (split items only)
                                'storage_locations' => $removedByLocation,
                            ],
                        ]);

                        $unreceivedSummary[] = "{$item->name}: {$quantityToUnreceive} units";
                    }
                } else {
                    $unreceivedSummary[] = "{$orderItem->item_name}: {$quantityToUnreceive} units";
                }
            }

            // Update order status
            $purchaseOrder->updateStatus();

            // Send notifications to subscribed users if items were unreceived
            if (!empty($unreceivedItems)) {
                // Refresh the purchase order to get updated status
                $purchaseOrder->refresh();

                // Get all subscribers and send notifications
                $subscribers = $purchaseOrder->subscribers;
                foreach ($subscribers as $subscriber) {
                    $subscriber->notify(new PurchaseOrderItemsUnreceivedNotification(
                        $purchaseOrder,
                        $unreceivedItems
                    ));
                }
            }
        });

        return redirect()
            ->route('locations.purchase-orders.show', [$location, $purchaseOrder])
            ->with('success', 'Items un-received successfully.');
    }

    /**
     * Update purchase order status.
     */
    public function updateStatus(Request $request, Location $location, PurchaseOrder $purchaseOrder): RedirectResponse
    {
        Gate::authorize('managePurchaseOrders', $location);

        abort_if($purchaseOrder->location_id !== $location->id, 404);

        $validated = $request->validate([
            'status' => 'required|in:draft,ordered,partially_received,received,cancelled',
        ]);

        $newStatus = $validated['status'];

        // Validate status transitions
        if ($purchaseOrder->status === PurchaseOrder::STATUS_RECEIVED && $newStatus !== PurchaseOrder::STATUS_RECEIVED) {
            return redirect()
                ->back()
                ->withErrors(['status' => 'Cannot change status of a fully received order.']);
        }

        if ($purchaseOrder->status === PurchaseOrder::STATUS_CANCELLED && $newStatus !== PurchaseOrder::STATUS_CANCELLED) {
            return redirect()
                ->back()
                ->withErrors(['status' => 'Cannot change status of a cancelled order.']);
        }

        // Don't allow manually setting to partially_received or received
        // These should only be set automatically when receiving items
        if (in_array($newStatus, [PurchaseOrder::STATUS_PARTIALLY_RECEIVED, PurchaseOrder::STATUS_RECEIVED])) {
            return redirect()
                ->back()
                ->withErrors(['status' => 'This status can only be set automatically when receiving items.']);
        }

        $purchaseOrder->status = $newStatus;
        $purchaseOrder->save();

        return redirect()
            ->route('locations.purchase-orders.show', [$location, $purchaseOrder])
            ->with('success', 'Purchase order status updated successfully.');
    }

    /**
     * Download/view the confirmation file for a purchase order.
     */
    public function downloadConfirmation(Location $location, PurchaseOrder $purchaseOrder)
    {
        Gate::authorize('viewPurchaseOrders', $location);

        abort_if($purchaseOrder->location_id !== $location->id, 404);
        abort_if(!$purchaseOrder->confirmation_file_path, 404, 'No confirmation file found.');

        // Check if file exists
        if (!\Storage::exists($purchaseOrder->confirmation_file_path)) {
            abort(404, 'File not found.');
        }

        // Get the file
        $file = \Storage::get($purchaseOrder->confirmation_file_path);
        $mimeType = \Storage::mimeType($purchaseOrder->confirmation_file_path);
        $filename = basename($purchaseOrder->confirmation_file_path);

        // Return the file as a response
        return response($file, 200)
            ->header('Content-Type', $mimeType)
            ->header('Content-Disposition', 'inline; filename="' . $filename . '"');
    }

    /**
     * Cancel a purchase order.
     */
    public function cancel(Location $location, PurchaseOrder $purchaseOrder): RedirectResponse
    {
        Gate::authorize('managePurchaseOrders', $location);

        abort_if($purchaseOrder->location_id !== $location->id, 404);
        abort_if($purchaseOrder->status === PurchaseOrder::STATUS_RECEIVED, 403, 'Cannot cancel fully received order.');

        $purchaseOrder->status = PurchaseOrder::STATUS_CANCELLED;
        $purchaseOrder->save();

        return redirect()
            ->route('locations.purchase-orders.index', $location)
            ->with('success', 'Purchase order cancelled.');
    }

    /**
     * Subscribe to a purchase order to receive notifications when items are received.
     */
    public function subscribe(Request $request, Location $location, PurchaseOrder $purchaseOrder): RedirectResponse
    {
        // Any location member can subscribe to purchase orders
        Gate::authorize('viewPurchaseOrders', $location);

        abort_if($purchaseOrder->location_id !== $location->id, 404);

        // Subscribe the user (syncWithoutDetaching prevents duplicates)
        $purchaseOrder->subscribers()->syncWithoutDetaching([$request->user()->id]);

        return redirect()
            ->route('locations.purchase-orders.show', [$location, $purchaseOrder])
            ->with('success', 'You are now subscribed to this purchase order.');
    }

    /**
     * Unsubscribe from a purchase order.
     */
    public function unsubscribe(Request $request, Location $location, PurchaseOrder $purchaseOrder): RedirectResponse
    {
        // Any location member can unsubscribe from purchase orders
        Gate::authorize('viewPurchaseOrders', $location);

        abort_if($purchaseOrder->location_id !== $location->id, 404);

        // Unsubscribe the user
        $purchaseOrder->subscribers()->detach($request->user()->id);

        return redirect()
            ->route('locations.purchase-orders.show', [$location, $purchaseOrder])
            ->with('success', 'You have been unsubscribed from this purchase order.');
    }

    /**
     * quantity_ordered (units), packs_ordered and pack_size for an order line. Lines sold in
     * packs are rounded up to whole packs, so an order never comes up short.
     *
     * packs_ordered is used only when the form counted those packs in the same pack size the
     * server has for the line. A line added by hand (form pack size 1) or a pack size that
     * changed after the page loaded falls back to the units asked for, rounded up.
     *
     * @return array{quantity_ordered: int, packs_ordered: int, pack_size: int}
     */
    private function orderedAmounts(array $itemData, int $packSize): array
    {
        $packsMatchPackSize = ! empty($itemData['packs_ordered'])
            && (int) ($itemData['pack_size'] ?? 0) === $packSize;

        $packs = $packSize > 1 && $packsMatchPackSize
            ? (int) $itemData['packs_ordered']
            : PackOrder::for((int) $itemData['quantity_ordered'], $packSize)->packs;

        return [
            'quantity_ordered' => $packs * $packSize,
            'packs_ordered' => $packs,
            'pack_size' => $packSize,
        ];
    }

    /**
     * Units entered for a receive or un-receive line: whole packs plus loose units when
     * either was sent, otherwise the plain unit quantity.
     */
    private function unitsEntered(PurchaseOrderItem $orderItem, array $itemData, string $unitsKey, string $packsKey): int
    {
        if (isset($itemData[$packsKey]) || isset($itemData['loose_units'])) {
            return $orderItem->unitsFor((int) ($itemData[$packsKey] ?? 0), (int) ($itemData['loose_units'] ?? 0));
        }

        return (int) ($itemData[$unitsKey] ?? 0);
    }

    /**
     * Remove un-received stock from the storage locations this purchase order put it into,
     * most recent receipt first. Only stock still on the shelf there (not checked out) is
     * taken; anything left over (stock since moved or used, receipts made before locations
     * were recorded, items not tracked per location) is taken by Item::adjustQuantity()
     * from the fullest non-robot locations.
     *
     * @return array<int, int> storage location id => quantity taken from it
     */
    private function removeUnreceivedStock(Item $item, PurchaseOrder $purchaseOrder, int $quantity): array
    {
        $reason = "Un-received on purchase order {$purchaseOrder->order_number}";
        $removed = [];
        $remaining = $quantity;

        if ($item->quantity_split_by_location) {
            foreach ($this->receivedQuantitiesByLocation($item, $purchaseOrder) as $storageLocationId => $receivedThere) {
                $storageLocation = $item->storageLocations->firstWhere('id', $storageLocationId);
                if ($storageLocation === null) {
                    continue;
                }

                $take = min($remaining, $receivedThere, max(0, $item->lowStockQuantityAt($storageLocation)));
                if ($take <= 0) {
                    continue;
                }

                $item->adjustLocationQuantity($storageLocation, -$take, $reason);
                $removed[$storageLocationId] = $take;
                $remaining -= $take;

                if ($remaining === 0) {
                    break;
                }
            }
        }

        if ($remaining > 0) {
            $item->adjustQuantity(-$remaining, $reason);
        }

        return $removed;
    }

    /**
     * How much of $item this purchase order received into each storage location and hasn't
     * since un-received, from item history, ordered most recent receipt first.
     *
     * @return array<int, int> storage location id => quantity
     */
    private function receivedQuantitiesByLocation(Item $item, PurchaseOrder $purchaseOrder): array
    {
        $history = ItemHistory::query()
            ->where('item_id', $item->id)
            ->whereIn('event_type', ['purchase_order_received', 'purchase_order_unreceived'])
            ->latest('id')
            ->get(['event_type', 'quantity_change', 'metadata'])
            ->filter(fn ($entry) => ($entry->metadata['purchase_order_id'] ?? null) === $purchaseOrder->id);

        $received = [];
        foreach ($history as $entry) {
            if ($entry->event_type === 'purchase_order_received' && ! empty($entry->metadata['storage_location_id'])) {
                $storageLocationId = (int) $entry->metadata['storage_location_id'];
                $received[$storageLocationId] = ($received[$storageLocationId] ?? 0) + (int) $entry->quantity_change;
            }
        }

        foreach ($history as $entry) {
            if ($entry->event_type === 'purchase_order_unreceived') {
                foreach ($entry->metadata['storage_locations'] ?? [] as $storageLocationId => $taken) {
                    if (isset($received[(int) $storageLocationId])) {
                        $received[(int) $storageLocationId] -= (int) $taken;
                    }
                }
            }
        }

        return array_filter($received, fn ($quantity) => $quantity > 0);
    }
}
