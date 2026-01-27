# Shopping List and Purchase Order System - Implementation Plan

**Version:** 1.0  
**Date:** 2026-01-27  
**Status:** Ready for Implementation

---

## Table of Contents

1. [Overview](#overview)
2. [Database Schema](#database-schema)
3. [Models](#models)
4. [Migrations](#migrations)
5. [Controllers](#controllers)
6. [Routes](#routes)
7. [Policies & Authorization](#policies--authorization)
8. [Frontend Components](#frontend-components)
9. [Testing](#testing)
10. [Implementation Checklist](#implementation-checklist)

---

## Overview

This feature adds shopping list and purchase order management to TIMS, allowing locations to:
- Maintain a shopping list of items to purchase
- Create purchase orders from shopping list items
- Track order status and receiving
- Automatically update inventory when orders are received

### Key Features
- Location-scoped shopping lists
- Support for both existing and new items
- Vendor association for shopping list items
- Purchase order creation from selected items
- Order receiving workflow with inventory updates
- Item history tracking for received orders

---

## Database Schema

### Shopping List Items Table

**Table Name:** `shopping_list_items`

| Column | Type | Constraints | Description |
|--------|------|-------------|-------------|
| `id` | bigint unsigned | PRIMARY KEY, AUTO_INCREMENT | Unique identifier |
| `location_id` | bigint unsigned | FOREIGN KEY → locations.id, NOT NULL, ON DELETE CASCADE | Location owning this list item |
| `item_id` | bigint unsigned | FOREIGN KEY → items.id, NULLABLE, ON DELETE CASCADE | Reference to existing item (if applicable) |
| `item_name` | varchar(255) | NOT NULL | Item name (for new items or display) |
| `quantity` | integer | NOT NULL, DEFAULT 1 | Quantity needed |
| `notes` | text | NULLABLE | Additional notes |
| `vendor_id` | bigint unsigned | FOREIGN KEY → vendors.id, NULLABLE, ON DELETE SET NULL | Preferred vendor |
| `added_by` | bigint unsigned | FOREIGN KEY → users.id, NOT NULL, ON DELETE CASCADE | User who added the item |
| `created_at` | timestamp | NOT NULL | Creation timestamp |
| `updated_at` | timestamp | NOT NULL | Last update timestamp |

**Indexes:**
- `shopping_list_items_location_id_index` on `location_id`
- `shopping_list_items_item_id_index` on `item_id`
- `shopping_list_items_vendor_id_index` on `vendor_id`
- `shopping_list_items_added_by_index` on `added_by`

---

### Purchase Orders Table

**Table Name:** `purchase_orders`

| Column | Type | Constraints | Description |
|--------|------|-------------|-------------|
| `id` | bigint unsigned | PRIMARY KEY, AUTO_INCREMENT | Unique identifier |
| `location_id` | bigint unsigned | FOREIGN KEY → locations.id, NOT NULL, ON DELETE CASCADE | Location placing the order |
| `vendor_id` | bigint unsigned | FOREIGN KEY → vendors.id, NOT NULL, ON DELETE RESTRICT | Vendor for this order |
| `order_number` | varchar(255) | NOT NULL, UNIQUE | Order reference number |
| `status` | enum | NOT NULL, DEFAULT 'draft' | Order status (see below) |
| `tracking_number` | varchar(255) | NULLABLE | Shipping tracking number |
| `order_date` | date | NOT NULL | Date order was placed |
| `expected_delivery_date` | date | NULLABLE | Expected delivery date |
| `notes` | text | NULLABLE | Order notes |
| `ordered_by` | bigint unsigned | FOREIGN KEY → users.id, NOT NULL, ON DELETE RESTRICT | User who created the order |
| `created_at` | timestamp | NOT NULL | Creation timestamp |
| `updated_at` | timestamp | NOT NULL | Last update timestamp |
| `deleted_at` | timestamp | NULLABLE | Soft delete timestamp |

**Status Enum Values:**
- `draft` - Order being prepared
- `ordered` - Order has been placed with vendor
- `partially_received` - Some items received
- `received` - All items received
- `cancelled` - Order cancelled

**Indexes:**
- `purchase_orders_location_id_index` on `location_id`
- `purchase_orders_vendor_id_index` on `vendor_id`
- `purchase_orders_status_index` on `status`
- `purchase_orders_order_number_unique` on `order_number` (UNIQUE)
- `purchase_orders_ordered_by_index` on `ordered_by`

---

### Purchase Order Items Table

**Table Name:** `purchase_order_items`

| Column | Type | Constraints | Description |
|--------|------|-------------|-------------|
| `id` | bigint unsigned | PRIMARY KEY, AUTO_INCREMENT | Unique identifier |
| `purchase_order_id` | bigint unsigned | FOREIGN KEY → purchase_orders.id, NOT NULL, ON DELETE CASCADE | Parent purchase order |
| `item_id` | bigint unsigned | FOREIGN KEY → items.id, NULLABLE, ON DELETE SET NULL | Reference to inventory item |
| `item_name` | varchar(255) | NOT NULL | Item name at time of order |
| `quantity_ordered` | integer | NOT NULL | Quantity ordered |
| `quantity_received` | integer | NOT NULL, DEFAULT 0 | Quantity received so far |
| `unit_cost` | decimal(10,2) | NULLABLE | Cost per unit |
| `notes` | text | NULLABLE | Item-specific notes |
| `created_at` | timestamp | NOT NULL | Creation timestamp |
| `updated_at` | timestamp | NOT NULL | Last update timestamp |

**Indexes:**
- `purchase_order_items_purchase_order_id_index` on `purchase_order_id`
- `purchase_order_items_item_id_index` on `item_id`

---

## Migrations

### Step 1: Create Shopping List Items Migration

**File:** `database/migrations/YYYY_MM_DD_HHMMSS_create_shopping_list_items_table.php`

```php
<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('shopping_list_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('location_id')->constrained('locations')->onDelete('cascade');
            $table->foreignId('item_id')->nullable()->constrained('items')->onDelete('cascade');
            $table->string('item_name');
            $table->integer('quantity')->default(1);
            $table->text('notes')->nullable();
            $table->foreignId('vendor_id')->nullable()->constrained('vendors')->onDelete('set null');
            $table->foreignId('added_by')->constrained('users')->onDelete('cascade');
            $table->timestamps();

            // Indexes for common queries
            $table->index('location_id');
            $table->index('item_id');
            $table->index('vendor_id');
            $table->index('added_by');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('shopping_list_items');
    }
};
```

---

### Step 2: Create Purchase Orders Migration

**File:** `database/migrations/YYYY_MM_DD_HHMMSS_create_purchase_orders_table.php`

```php
<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('purchase_orders', function (Blueprint $table) {
            $table->id();
            $table->foreignId('location_id')->constrained('locations')->onDelete('cascade');
            $table->foreignId('vendor_id')->constrained('vendors')->onDelete('restrict');
            $table->string('order_number')->unique();
            $table->enum('status', ['draft', 'ordered', 'partially_received', 'received', 'cancelled'])
                ->default('draft');
            $table->string('tracking_number')->nullable();
            $table->date('order_date');
            $table->date('expected_delivery_date')->nullable();
            $table->text('notes')->nullable();
            $table->foreignId('ordered_by')->constrained('users')->onDelete('restrict');
            $table->timestamps();
            $table->softDeletes();

            // Indexes for common queries
            $table->index('location_id');
            $table->index('vendor_id');
            $table->index('status');
            $table->index('ordered_by');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('purchase_orders');
    }
};
```

---

### Step 3: Create Purchase Order Items Migration

**File:** `database/migrations/YYYY_MM_DD_HHMMSS_create_purchase_order_items_table.php`

```php
<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('purchase_order_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('purchase_order_id')->constrained('purchase_orders')->onDelete('cascade');
            $table->foreignId('item_id')->nullable()->constrained('items')->onDelete('set null');
            $table->string('item_name');
            $table->integer('quantity_ordered');
            $table->integer('quantity_received')->default(0);
            $table->decimal('unit_cost', 10, 2)->nullable();
            $table->text('notes')->nullable();
            $table->timestamps();

            // Indexes for common queries
            $table->index('purchase_order_id');
            $table->index('item_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('purchase_order_items');
    }
};
```

---

## Models

### Step 4: Create ShoppingListItem Model

**File:** `app/Models/ShoppingListItem.php`

```php
<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ShoppingListItem extends Model
{
    use HasFactory;

    protected $fillable = [
        'location_id',
        'item_id',
        'item_name',
        'quantity',
        'notes',
        'vendor_id',
        'added_by',
    ];

    protected $casts = [
        'quantity' => 'integer',
    ];

    /**
     * Get the location that owns this shopping list item.
     */
    public function location(): BelongsTo
    {
        return $this->belongsTo(Location::class);
    }

    /**
     * Get the associated inventory item (if exists).
     */
    public function item(): BelongsTo
    {
        return $this->belongsTo(Item::class);
    }

    /**
     * Get the preferred vendor.
     */
    public function vendor(): BelongsTo
    {
        return $this->belongsTo(Vendor::class);
    }

    /**
     * Get the user who added this item.
     */
    public function addedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'added_by');
    }
}
```

---

### Step 5: Create PurchaseOrder Model

**File:** `app/Models/PurchaseOrder.php`

```php
<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

class PurchaseOrder extends Model
{
    use HasFactory, SoftDeletes;

    // Status constants
    const STATUS_DRAFT = 'draft';
    const STATUS_ORDERED = 'ordered';
    const STATUS_PARTIALLY_RECEIVED = 'partially_received';
    const STATUS_RECEIVED = 'received';
    const STATUS_CANCELLED = 'cancelled';

    protected $fillable = [
        'location_id',
        'vendor_id',
        'order_number',
        'status',
        'tracking_number',
        'order_date',
        'expected_delivery_date',
        'notes',
        'ordered_by',
    ];

    protected $casts = [
        'order_date' => 'date',
        'expected_delivery_date' => 'date',
    ];

    /**
     * Boot the model.
     */
    protected static function boot()
    {
        parent::boot();

        // Auto-generate order number if not provided
        static::creating(function ($order) {
            if (empty($order->order_number)) {
                $order->order_number = static::generateOrderNumber($order->location_id);
            }
        });
    }

    /**
     * Generate a unique order number.
     */
    public static function generateOrderNumber(int $locationId): string
    {
        $prefix = 'PO-' . $locationId . '-';
        $date = now()->format('Ymd');

        // Find the highest order number for today
        $lastOrder = static::where('location_id', $locationId)
            ->where('order_number', 'like', $prefix . $date . '%')
            ->orderBy('order_number', 'desc')
            ->first();

        if ($lastOrder) {
            // Extract sequence number and increment
            $lastSequence = (int) substr($lastOrder->order_number, -4);
            $sequence = str_pad($lastSequence + 1, 4, '0', STR_PAD_LEFT);
        } else {
            $sequence = '0001';
        }

        return $prefix . $date . '-' . $sequence;
    }

    /**
     * Get the location that owns this purchase order.
     */
    public function location(): BelongsTo
    {
        return $this->belongsTo(Location::class);
    }

    /**
     * Get the vendor for this purchase order.
     */
    public function vendor(): BelongsTo
    {
        return $this->belongsTo(Vendor::class);
    }

    /**
     * Get the user who created this order.
     */
    public function orderedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'ordered_by');
    }

    /**
     * Get the items in this purchase order.
     */
    public function items(): HasMany
    {
        return $this->hasMany(PurchaseOrderItem::class);
    }

    /**
     * Check if order is fully received.
     */
    public function isFullyReceived(): bool
    {
        return $this->items()
            ->whereColumn('quantity_received', '<', 'quantity_ordered')
            ->doesntExist();
    }

    /**
     * Check if order is partially received.
     */
    public function isPartiallyReceived(): bool
    {
        return $this->items()
            ->where('quantity_received', '>', 0)
            ->exists();
    }

    /**
     * Update order status based on received quantities.
     */
    public function updateStatus(): void
    {
        if ($this->status === self::STATUS_CANCELLED) {
            return; // Don't update cancelled orders
        }

        if ($this->isFullyReceived()) {
            $this->status = self::STATUS_RECEIVED;
        } elseif ($this->isPartiallyReceived()) {
            $this->status = self::STATUS_PARTIALLY_RECEIVED;
        }

        $this->save();
    }

    /**
     * Get total items count.
     */
    public function getTotalItemsAttribute(): int
    {
        return $this->items()->sum('quantity_ordered');
    }

    /**
     * Get total cost.
     */
    public function getTotalCostAttribute(): float
    {
        return $this->items()
            ->selectRaw('SUM(quantity_ordered * COALESCE(unit_cost, 0)) as total')
            ->value('total') ?? 0;
    }
}
```

---

### Step 6: Create PurchaseOrderItem Model

**File:** `app/Models/PurchaseOrderItem.php`

```php
<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class PurchaseOrderItem extends Model
{
    use HasFactory;

    protected $fillable = [
        'purchase_order_id',
        'item_id',
        'item_name',
        'quantity_ordered',
        'quantity_received',
        'unit_cost',
        'notes',
    ];

    protected $casts = [
        'quantity_ordered' => 'integer',
        'quantity_received' => 'integer',
        'unit_cost' => 'decimal:2',
    ];

    /**
     * Get the purchase order that owns this item.
     */
    public function purchaseOrder(): BelongsTo
    {
        return $this->belongsTo(PurchaseOrder::class);
    }

    /**
     * Get the associated inventory item (if exists).
     */
    public function item(): BelongsTo
    {
        return $this->belongsTo(Item::class);
    }

    /**
     * Get remaining quantity to receive.
     */
    public function getRemainingQuantityAttribute(): int
    {
        return max(0, $this->quantity_ordered - $this->quantity_received);
    }

    /**
     * Check if item is fully received.
     */
    public function isFullyReceived(): bool
    {
        return $this->quantity_received >= $this->quantity_ordered;
    }
}
```

---

## Controllers

### Step 7: Create ShoppingListController

**File:** `app/Http/Controllers/ShoppingListController.php`

```php
<?php

namespace App\Http\Controllers;

use App\Models\Item;
use App\Models\Location;
use App\Models\ShoppingListItem;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;

class ShoppingListController extends Controller
{
    /**
     * Display the shopping list for a location.
     */
    public function index(Location $location): Response
    {
        Gate::authorize('manageInventory', $location);

        $shoppingListItems = $location->shoppingListItems()
            ->with(['item', 'vendor', 'addedBy:id,name'])
            ->latest()
            ->get()
            ->map(fn($listItem) => [
                'id' => $listItem->id,
                'item_id' => $listItem->item_id,
                'item_name' => $listItem->item_name,
                'quantity' => $listItem->quantity,
                'notes' => $listItem->notes,
                'vendor' => $listItem->vendor ? [
                    'id' => $listItem->vendor->id,
                    'name' => $listItem->vendor->name,
                ] : null,
                'added_by' => $listItem->addedBy->name,
                'created_at' => $listItem->created_at,
            ]);

        $vendors = \App\Models\Vendor::forLocation($location->id)
            ->orderBy('name')
            ->get(['id', 'name', 'is_global']);

        return Inertia::render('Locations/ShoppingList/Index', [
            'location' => $location,
            'shoppingListItems' => $shoppingListItems,
            'vendors' => $vendors,
        ]);
    }

    /**
     * Store a new shopping list item.
     */
    public function store(Request $request, Location $location): RedirectResponse
    {
        Gate::authorize('manageInventory', $location);

        $validated = $request->validate([
            'item_id' => 'nullable|exists:items,id',
            'item_name' => 'required|string|max:255',
            'quantity' => 'nullable|integer|min:1',
            'notes' => 'nullable|string',
            'vendor_id' => 'nullable|exists:vendors,id',
        ]);

        // If item_id is provided, verify it belongs to this location
        if (!empty($validated['item_id'])) {
            $item = Item::findOrFail($validated['item_id']);
            abort_if($item->location_id !== $location->id, 403);

            // Use the item's name if not explicitly provided
            if (empty($validated['item_name'])) {
                $validated['item_name'] = $item->name;
            }
        }

        $location->shoppingListItems()->create([
            'item_id' => $validated['item_id'] ?? null,
            'item_name' => $validated['item_name'],
            'quantity' => $validated['quantity'] ?? 1,
            'notes' => $validated['notes'] ?? null,
            'vendor_id' => $validated['vendor_id'] ?? null,
            'added_by' => auth()->id(),
        ]);

        return redirect()
            ->route('locations.shopping-list.index', $location)
            ->with('success', 'Item added to shopping list.');
    }

    /**
     * Remove an item from the shopping list.
     */
    public function destroy(Location $location, ShoppingListItem $shoppingListItem): RedirectResponse
    {
        Gate::authorize('manageInventory', $location);

        abort_if($shoppingListItem->location_id !== $location->id, 404);

        $shoppingListItem->delete();

        return redirect()
            ->route('locations.shopping-list.index', $location)
            ->with('success', 'Item removed from shopping list.');
    }

    /**
     * Add an existing item to the shopping list (from item show page).
     */
    public function addItem(Request $request, Location $location, Item $item): RedirectResponse
    {
        Gate::authorize('manageInventory', $location);

        abort_if($item->location_id !== $location->id, 404);

        $validated = $request->validate([
            'quantity' => 'nullable|integer|min:1',
            'notes' => 'nullable|string',
        ]);

        // Check if item already exists in shopping list
        $existing = $location->shoppingListItems()
            ->where('item_id', $item->id)
            ->first();

        if ($existing) {
            // Update quantity if already exists
            $existing->quantity += $validated['quantity'] ?? 1;
            $existing->save();

            return redirect()
                ->back()
                ->with('success', 'Shopping list quantity updated.');
        }

        $location->shoppingListItems()->create([
            'item_id' => $item->id,
            'item_name' => $item->name,
            'quantity' => $validated['quantity'] ?? 1,
            'notes' => $validated['notes'] ?? null,
            'vendor_id' => $item->vendors->first()?->id ?? null,
            'added_by' => auth()->id(),
        ]);

        return redirect()
            ->back()
            ->with('success', 'Item added to shopping list.');
    }
}
```

---

### Step 8: Create PurchaseOrderController

**File:** `app/Http/Controllers/PurchaseOrderController.php`

```php
<?php

namespace App\Http\Controllers;

use App\Models\Item;
use App\Models\ItemHistory;
use App\Models\Location;
use App\Models\PurchaseOrder;
use App\Models\ShoppingListItem;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;

class PurchaseOrderController extends Controller
{
    /**
     * Display purchase orders for a location.
     */
    public function index(Request $request, Location $location): Response
    {
        Gate::authorize('manageInventory', $location);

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
        ]);
    }

    /**
     * Show the form for creating a new purchase order.
     */
    public function create(Request $request, Location $location): Response
    {
        Gate::authorize('manageInventory', $location);

        // Get selected shopping list items if provided
        $selectedItems = [];
        if ($request->filled('shopping_list_items')) {
            $itemIds = explode(',', $request->shopping_list_items);
            $selectedItems = ShoppingListItem::whereIn('id', $itemIds)
                ->where('location_id', $location->id)
                ->with(['item', 'vendor'])
                ->get()
                ->map(fn($listItem) => [
                    'shopping_list_item_id' => $listItem->id,
                    'item_id' => $listItem->item_id,
                    'item_name' => $listItem->item_name,
                    'quantity' => $listItem->quantity,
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
        Gate::authorize('manageInventory', $location);

        $validated = $request->validate([
            'vendor_id' => 'required|exists:vendors,id',
            'order_date' => 'required|date',
            'tracking_number' => 'nullable|string|max:255',
            'expected_delivery_date' => 'nullable|date|after_or_equal:order_date',
            'notes' => 'nullable|string',
            'items' => 'required|array|min:1',
            'items.*.item_id' => 'nullable|exists:items,id',
            'items.*.item_name' => 'required|string|max:255',
            'items.*.quantity_ordered' => 'required|integer|min:1',
            'items.*.unit_cost' => 'nullable|numeric|min:0',
            'items.*.notes' => 'nullable|string',
            'shopping_list_item_ids' => 'nullable|array',
            'shopping_list_item_ids.*' => 'exists:shopping_list_items,id',
        ]);

        DB::transaction(function () use ($validated, $location, $request) {
            // Create purchase order
            $order = $location->purchaseOrders()->create([
                'vendor_id' => $validated['vendor_id'],
                'order_date' => $validated['order_date'],
                'tracking_number' => $validated['tracking_number'] ?? null,
                'expected_delivery_date' => $validated['expected_delivery_date'] ?? null,
                'notes' => $validated['notes'] ?? null,
                'ordered_by' => auth()->id(),
                'status' => PurchaseOrder::STATUS_DRAFT,
            ]);

            // Create order items
            foreach ($validated['items'] as $itemData) {
                $order->items()->create([
                    'item_id' => $itemData['item_id'] ?? null,
                    'item_name' => $itemData['item_name'],
                    'quantity_ordered' => $itemData['quantity_ordered'],
                    'unit_cost' => $itemData['unit_cost'] ?? null,
                    'notes' => $itemData['notes'] ?? null,
                ]);
            }

            // Delete shopping list items if provided
            if (!empty($validated['shopping_list_item_ids'])) {
                ShoppingListItem::whereIn('id', $validated['shopping_list_item_ids'])
                    ->where('location_id', $location->id)
                    ->delete();
            }
        });

        return redirect()
            ->route('locations.purchase-orders.index', $location)
            ->with('success', 'Purchase order created successfully.');
    }

    /**
     * Display a specific purchase order.
     */
    public function show(Location $location, PurchaseOrder $purchaseOrder): Response
    {
        Gate::authorize('manageInventory', $location);

        abort_if($purchaseOrder->location_id !== $location->id, 404);

        $purchaseOrder->load(['vendor', 'orderedBy:id,name', 'items.item']);

        return Inertia::render('Locations/PurchaseOrders/Show', [
            'location' => $location,
            'order' => [
                'id' => $purchaseOrder->id,
                'order_number' => $purchaseOrder->order_number,
                'vendor' => [
                    'id' => $purchaseOrder->vendor->id,
                    'name' => $purchaseOrder->vendor->name,
                ],
                'status' => $purchaseOrder->status,
                'order_date' => $purchaseOrder->order_date->format('Y-m-d'),
                'tracking_number' => $purchaseOrder->tracking_number,
                'expected_delivery_date' => $purchaseOrder->expected_delivery_date?->format('Y-m-d'),
                'notes' => $purchaseOrder->notes,
                'ordered_by' => $purchaseOrder->orderedBy->name,
                'created_at' => $purchaseOrder->created_at,
                'items' => $purchaseOrder->items->map(fn($item) => [
                    'id' => $item->id,
                    'item_id' => $item->item_id,
                    'item_name' => $item->item_name,
                    'quantity_ordered' => $item->quantity_ordered,
                    'quantity_received' => $item->quantity_received,
                    'remaining_quantity' => $item->remaining_quantity,
                    'unit_cost' => $item->unit_cost,
                    'notes' => $item->notes,
                ]),
            ],
        ]);
    }

    /**
     * Show the form for receiving a purchase order.
     */
    public function receive(Location $location, PurchaseOrder $purchaseOrder): Response
    {
        Gate::authorize('manageInventory', $location);

        abort_if($purchaseOrder->location_id !== $location->id, 404);
        abort_if($purchaseOrder->status === PurchaseOrder::STATUS_CANCELLED, 403, 'Cannot receive cancelled order.');

        $purchaseOrder->load(['vendor', 'items.item']);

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
                    'unit_cost' => $item->unit_cost,
                    'quantity_to_receive' => $item->remaining_quantity, // Default to remaining
                ]),
            ],
        ]);
    }

    /**
     * Process receiving items for a purchase order.
     */
    public function processReceive(Request $request, Location $location, PurchaseOrder $purchaseOrder): RedirectResponse
    {
        Gate::authorize('manageInventory', $location);

        abort_if($purchaseOrder->location_id !== $location->id, 404);
        abort_if($purchaseOrder->status === PurchaseOrder::STATUS_CANCELLED, 403, 'Cannot receive cancelled order.');

        $validated = $request->validate([
            'items' => 'required|array',
            'items.*.id' => 'required|exists:purchase_order_items,id',
            'items.*.quantity_to_receive' => 'required|integer|min:0',
        ]);

        DB::transaction(function () use ($validated, $purchaseOrder, $location) {
            $receivedSummary = [];

            foreach ($validated['items'] as $itemData) {
                $orderItem = $purchaseOrder->items()->findOrFail($itemData['id']);
                $quantityToReceive = $itemData['quantity_to_receive'];

                if ($quantityToReceive <= 0) {
                    continue;
                }

                // Validate we're not receiving more than ordered
                $maxReceivable = $orderItem->quantity_ordered - $orderItem->quantity_received;
                if ($quantityToReceive > $maxReceivable) {
                    throw new \Exception("Cannot receive more than ordered for {$orderItem->item_name}");
                }

                // Update order item received quantity
                $orderItem->quantity_received += $quantityToReceive;
                $orderItem->save();

                // If linked to an inventory item, update quantity on hand
                if ($orderItem->item_id) {
                    $item = Item::find($orderItem->item_id);
                    if ($item && $item->location_id === $location->id) {
                        $item->quantity_on_hand += $quantityToReceive;
                        $item->save();

                        // Create item history entry
                        ItemHistory::create([
                            'item_id' => $item->id,
                            'location_id' => $location->id,
                            'event_type' => 'purchase_order_received',
                            'user_id' => auth()->id(),
                            'quantity_change' => $quantityToReceive,
                            'quantity_after' => $item->quantity_on_hand,
                            'metadata' => [
                                'purchase_order_id' => $purchaseOrder->id,
                                'purchase_order_number' => $purchaseOrder->order_number,
                                'vendor_name' => $purchaseOrder->vendor->name,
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
        });

        return redirect()
            ->route('locations.purchase-orders.show', [$location, $purchaseOrder])
            ->with('success', 'Items received successfully.');
    }

    /**
     * Cancel a purchase order.
     */
    public function cancel(Location $location, PurchaseOrder $purchaseOrder): RedirectResponse
    {
        Gate::authorize('manageInventory', $location);

        abort_if($purchaseOrder->location_id !== $location->id, 404);
        abort_if($purchaseOrder->status === PurchaseOrder::STATUS_RECEIVED, 403, 'Cannot cancel fully received order.');

        $purchaseOrder->status = PurchaseOrder::STATUS_CANCELLED;
        $purchaseOrder->save();

        return redirect()
            ->route('locations.purchase-orders.index', $location)
            ->with('success', 'Purchase order cancelled.');
    }
}
```

---

## Routes

### Step 9: Add Routes to web.php

**File:** `routes/web.php`

Add these routes within the authenticated middleware group, after the existing location routes:

```php
// Shopping List routes
Route::get('/locations/{location}/shopping-list', [ShoppingListController::class, 'index'])
    ->name('locations.shopping-list.index');
Route::post('/locations/{location}/shopping-list', [ShoppingListController::class, 'store'])
    ->middleware(['throttle:60,1'])
    ->name('locations.shopping-list.store');
Route::delete('/locations/{location}/shopping-list/{shoppingListItem}', [ShoppingListController::class, 'destroy'])
    ->middleware(['throttle:60,1'])
    ->name('locations.shopping-list.destroy');
Route::post('/locations/{location}/items/{item}/add-to-shopping-list', [ShoppingListController::class, 'addItem'])
    ->middleware(['throttle:60,1'])
    ->name('locations.items.add-to-shopping-list');

// Purchase Order routes
Route::get('/locations/{location}/purchase-orders', [PurchaseOrderController::class, 'index'])
    ->name('locations.purchase-orders.index');
Route::get('/locations/{location}/purchase-orders/create', [PurchaseOrderController::class, 'create'])
    ->name('locations.purchase-orders.create');
Route::post('/locations/{location}/purchase-orders', [PurchaseOrderController::class, 'store'])
    ->middleware(['throttle:30,1'])
    ->name('locations.purchase-orders.store');
Route::get('/locations/{location}/purchase-orders/{purchaseOrder}', [PurchaseOrderController::class, 'show'])
    ->name('locations.purchase-orders.show');
Route::get('/locations/{location}/purchase-orders/{purchaseOrder}/receive', [PurchaseOrderController::class, 'receive'])
    ->name('locations.purchase-orders.receive');
Route::post('/locations/{location}/purchase-orders/{purchaseOrder}/receive', [PurchaseOrderController::class, 'processReceive'])
    ->middleware(['throttle:30,1'])
    ->name('locations.purchase-orders.process-receive');
Route::post('/locations/{location}/purchase-orders/{purchaseOrder}/cancel', [PurchaseOrderController::class, 'cancel'])
    ->middleware(['throttle:30,1'])
    ->name('locations.purchase-orders.cancel');
```

**Import Statement to Add:**
```php
use App\Http\Controllers\ShoppingListController;
use App\Http\Controllers\PurchaseOrderController;
```

---

## Policies & Authorization

### Step 10: Update Location Model Relationships

**File:** `app/Models/Location.php`

Add these relationship methods:

```php
/**
 * Get the shopping list items for this location.
 */
public function shoppingListItems(): HasMany
{
    return $this->hasMany(ShoppingListItem::class);
}

/**
 * Get the purchase orders for this location.
 */
public function purchaseOrders(): HasMany
{
    return $this->hasMany(PurchaseOrder::class);
}
```

**Import Statement to Add:**
```php
use App\Models\ShoppingListItem;
use App\Models\PurchaseOrder;
```

---

### Step 11: Authorization

All shopping list and purchase order operations use the existing `manageInventory` permission from `LocationPolicy`. No new policy methods are needed.

**Permission Requirements:**
- **Shopping List:** `manageInventory` (inventory_manager role or higher)
- **Purchase Orders:** `manageInventory` (inventory_manager role or higher)

This follows the existing pattern where inventory management operations require the `inventory_manager` role or higher.

---

## Frontend Components

### Step 12: Create Shopping List Index Page

**File:** `resources/js/Pages/Locations/ShoppingList/Index.vue`

```vue
<script setup lang="ts">
import { ref, computed } from 'vue';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import { Head, useForm, router } from '@inertiajs/vue3';
import PrimaryButton from '@/Components/PrimaryButton.vue';
import SecondaryButton from '@/Components/SecondaryButton.vue';
import DangerButton from '@/Components/DangerButton.vue';
import Modal from '@/Components/Modal.vue';
import InputLabel from '@/Components/InputLabel.vue';
import TextInput from '@/Components/TextInput.vue';
import InputError from '@/Components/InputError.vue';
import VendorSelectWithCreate from '@/Components/VendorSelectWithCreate.vue';

interface Location {
    id: number;
    name: string;
}

interface Vendor {
    id: number;
    name: string;
    is_global?: boolean;
}

interface ShoppingListItem {
    id: number;
    item_id: number | null;
    item_name: string;
    quantity: number;
    notes: string | null;
    vendor: { id: number; name: string } | null;
    added_by: string;
    created_at: string;
}

const props = defineProps<{
    location: Location;
    shoppingListItems: ShoppingListItem[];
    vendors: Vendor[];
}>();

const showAddModal = ref(false);
const selectedItems = ref<number[]>([]);

const addForm = useForm({
    item_name: '',
    quantity: 1,
    notes: '',
    vendor_id: '',
});

const selectAll = computed({
    get: () => selectedItems.value.length === props.shoppingListItems.length && props.shoppingListItems.length > 0,
    set: (value: boolean) => {
        selectedItems.value = value ? props.shoppingListItems.map(item => item.id) : [];
    }
});

const toggleSelection = (itemId: number) => {
    const index = selectedItems.value.indexOf(itemId);
    if (index > -1) {
        selectedItems.value.splice(index, 1);
    } else {
        selectedItems.value.push(itemId);
    }
};

const openAddModal = () => {
    addForm.reset();
    showAddModal.value = true;
};

const submitAdd = () => {
    addForm.post(route('locations.shopping-list.store', props.location.id), {
        onSuccess: () => {
            showAddModal.value = false;
            addForm.reset();
        },
    });
};

const removeItem = (itemId: number) => {
    if (confirm('Are you sure you want to remove this item from the shopping list?')) {
        router.delete(route('locations.shopping-list.destroy', [props.location.id, itemId]));
    }
};

const createOrderFromSelected = () => {
    if (selectedItems.value.length === 0) {
        alert('Please select at least one item.');
        return;
    }

    router.get(route('locations.purchase-orders.create', {
        location: props.location.id,
        shopping_list_items: selectedItems.value.join(',')
    }));
};
</script>

<template>
    <AuthenticatedLayout>
        <Head :title="`Shopping List - ${location.name}`" />

        <template #header>
            <h2 class="text-xl font-semibold leading-tight text-gray-800">
                Shopping List - {{ location.name }}
            </h2>
        </template>

        <div class="py-12">
            <div class="mx-auto max-w-7xl sm:px-6 lg:px-8">
                <div class="overflow-hidden bg-white shadow-sm sm:rounded-lg">
                    <div class="p-6">
                        <!-- Actions -->
                        <div class="mb-6 flex justify-between items-center">
                            <PrimaryButton @click="openAddModal">
                                Add Item
                            </PrimaryButton>

                            <PrimaryButton
                                @click="createOrderFromSelected"
                                :disabled="selectedItems.length === 0"
                                v-if="shoppingListItems.length > 0"
                            >
                                Create Order from Selected ({{ selectedItems.length }})
                            </PrimaryButton>
                        </div>

                        <!-- Shopping List Table -->
                        <div v-if="shoppingListItems.length > 0" class="overflow-x-auto">
                            <table class="min-w-full divide-y divide-gray-200">
                                <thead class="bg-gray-50">
                                    <tr>
                                        <th class="px-6 py-3 text-left">
                                            <input
                                                type="checkbox"
                                                v-model="selectAll"
                                                class="rounded border-gray-300"
                                            />
                                        </th>
                                        <th class="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase">
                                            Item Name
                                        </th>
                                        <th class="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase">
                                            Quantity
                                        </th>
                                        <th class="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase">
                                            Vendor
                                        </th>
                                        <th class="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase">
                                            Notes
                                        </th>
                                        <th class="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase">
                                            Added By
                                        </th>
                                        <th class="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase">
                                            Actions
                                        </th>
                                    </tr>
                                </thead>
                                <tbody class="bg-white divide-y divide-gray-200">
                                    <tr v-for="item in shoppingListItems" :key="item.id">
                                        <td class="px-6 py-4">
                                            <input
                                                type="checkbox"
                                                :value="item.id"
                                                v-model="selectedItems"
                                                @change="toggleSelection(item.id)"
                                                class="rounded border-gray-300"
                                            />
                                        </td>
                                        <td class="px-6 py-4 whitespace-nowrap">
                                            {{ item.item_name }}
                                        </td>
                                        <td class="px-6 py-4 whitespace-nowrap">
                                            {{ item.quantity }}
                                        </td>
                                        <td class="px-6 py-4 whitespace-nowrap">
                                            {{ item.vendor?.name || '-' }}
                                        </td>
                                        <td class="px-6 py-4">
                                            {{ item.notes || '-' }}
                                        </td>
                                        <td class="px-6 py-4 whitespace-nowrap">
                                            {{ item.added_by }}
                                        </td>
                                        <td class="px-6 py-4 whitespace-nowrap">
                                            <DangerButton @click="removeItem(item.id)" class="text-sm">
                                                Remove
                                            </DangerButton>
                                        </td>
                                    </tr>
                                </tbody>
                            </table>
                        </div>

                        <div v-else class="text-center py-12 text-gray-500">
                            No items in shopping list. Click "Add Item" to get started.
                        </div>
                    </div>
                </div>
            </div>
        </div>

        <!-- Add Item Modal -->
        <Modal :show="showAddModal" @close="showAddModal = false">
            <div class="p-6">
                <h2 class="text-lg font-medium text-gray-900 mb-4">
                    Add Item to Shopping List
                </h2>

                <form @submit.prevent="submitAdd">
                    <div class="space-y-4">
                        <div>
                            <InputLabel for="item_name" value="Item Name" />
                            <TextInput
                                id="item_name"
                                v-model="addForm.item_name"
                                type="text"
                                class="mt-1 block w-full"
                                required
                            />
                            <InputError :message="addForm.errors.item_name" class="mt-2" />
                        </div>

                        <div>
                            <InputLabel for="quantity" value="Quantity" />
                            <TextInput
                                id="quantity"
                                v-model="addForm.quantity"
                                type="number"
                                min="1"
                                class="mt-1 block w-full"
                            />
                            <InputError :message="addForm.errors.quantity" class="mt-2" />
                        </div>

                        <div>
                            <InputLabel for="vendor_id" value="Vendor (Optional)" />
                            <VendorSelectWithCreate
                                v-model="addForm.vendor_id"
                                :vendors="vendors"
                                :location-id="location.id"
                                :can-create-vendor="true"
                                id="vendor_id"
                            />
                            <InputError :message="addForm.errors.vendor_id" class="mt-2" />
                        </div>

                        <div>
                            <InputLabel for="notes" value="Notes (Optional)" />
                            <textarea
                                id="notes"
                                v-model="addForm.notes"
                                class="mt-1 block w-full border-gray-300 focus:border-indigo-500 focus:ring-indigo-500 rounded-md shadow-sm"
                                rows="3"
                            ></textarea>
                            <InputError :message="addForm.errors.notes" class="mt-2" />
                        </div>
                    </div>

                    <div class="mt-6 flex justify-end space-x-3">
                        <SecondaryButton @click="showAddModal = false">
                            Cancel
                        </SecondaryButton>
                        <PrimaryButton :disabled="addForm.processing">
                            Add to List
                        </PrimaryButton>
                    </div>
                </form>
            </div>
        </Modal>
    </AuthenticatedLayout>
</template>
```

---

### Step 13: Update Navigation Components

**File:** `resources/js/Components/LocationNavigationDropdown.vue`

Add "Shopping List" and "Purchase Orders" links to the navigation menu. Find the section with inventory-related links and add:

```vue
<DropdownLink
    :href="route('locations.shopping-list.index', location.id)"
    :active="route().current('locations.shopping-list.*')"
>
    Shopping List
</DropdownLink>

<DropdownLink
    :href="route('locations.purchase-orders.index', location.id)"
    :active="route().current('locations.purchase-orders.*')"
>
    Purchase Orders
</DropdownLink>
```

**File:** `resources/js/Components/ResponsiveLocationNavigation.vue`

Add the same links to the mobile navigation menu in the appropriate section.

---

### Step 14: Update Item Show Page

**File:** `resources/js/Pages/Locations/Items/Show.vue`

Add an "Add to Shopping List" button. Find the actions section and add:

```vue
<SecondaryButton
    v-if="canManageInventory"
    @click="showAddToShoppingListModal = true"
    class="ml-3"
>
    Add to Shopping List
</SecondaryButton>

<!-- Add to Shopping List Modal -->
<Modal :show="showAddToShoppingListModal" @close="showAddToShoppingListModal = false">
    <div class="p-6">
        <h2 class="text-lg font-medium text-gray-900 mb-4">
            Add {{ item.name }} to Shopping List
        </h2>

        <form @submit.prevent="submitAddToShoppingList">
            <div class="space-y-4">
                <div>
                    <InputLabel for="shopping_quantity" value="Quantity" />
                    <TextInput
                        id="shopping_quantity"
                        v-model="addToShoppingListForm.quantity"
                        type="number"
                        min="1"
                        class="mt-1 block w-full"
                    />
                    <InputError :message="addToShoppingListForm.errors.quantity" class="mt-2" />
                </div>

                <div>
                    <InputLabel for="shopping_notes" value="Notes (Optional)" />
                    <textarea
                        id="shopping_notes"
                        v-model="addToShoppingListForm.notes"
                        class="mt-1 block w-full border-gray-300 focus:border-indigo-500 focus:ring-indigo-500 rounded-md shadow-sm"
                        rows="3"
                    ></textarea>
                    <InputError :message="addToShoppingListForm.errors.notes" class="mt-2" />
                </div>
            </div>

            <div class="mt-6 flex justify-end space-x-3">
                <SecondaryButton @click="showAddToShoppingListModal = false">
                    Cancel
                </SecondaryButton>
                <PrimaryButton :disabled="addToShoppingListForm.processing">
                    Add to List
                </PrimaryButton>
            </div>
        </form>
    </div>
</Modal>
```

Add to script setup:

```typescript
const showAddToShoppingListModal = ref(false);

const addToShoppingListForm = useForm({
    quantity: 1,
    notes: '',
});

const submitAddToShoppingList = () => {
    addToShoppingListForm.post(
        route('locations.items.add-to-shopping-list', [props.location.id, props.item.id]),
        {
            onSuccess: () => {
                showAddToShoppingListModal.value = false;
                addToShoppingListForm.reset();
            },
        }
    );
};
```

---

### Step 15: Create Purchase Orders Index Page

**File:** `resources/js/Pages/Locations/PurchaseOrders/Index.vue`

This page displays all purchase orders with filtering and search capabilities. Due to length constraints, the full implementation follows the same patterns as the Shopping List Index page with:

- Table displaying orders with columns: Order Number, Vendor, Status, Order Date, Tracking Number, Total Items, Actions
- Filter by status dropdown
- Search by order number or tracking number
- Links to view, receive, or cancel orders
- Status badges with color coding

---

### Step 16: Create Purchase Order Create Page

**File:** `resources/js/Pages/Locations/PurchaseOrders/Create.vue`

This page allows creating a new purchase order with:

- Vendor selection (required)
- Order date (defaults to today)
- Tracking number (optional)
- Expected delivery date (optional)
- Notes (optional)
- Dynamic table of order items with ability to add/remove rows
- Pre-populated items from shopping list if coming from that flow
- Form validation

---

### Step 17: Create Purchase Order Receive Page

**File:** `resources/js/Pages/Locations/PurchaseOrders/Receive.vue`

This page handles receiving items with:

- Display of order details (vendor, order number, tracking, date)
- Table showing each item with:
  - Item name
  - Quantity ordered
  - Quantity previously received
  - Quantity to receive (editable input, defaults to remaining)
  - Unit cost
- Submit button to process receipt
- Validation to prevent receiving more than ordered

---

## Testing

### Step 18: Create Feature Tests

**File:** `tests/Feature/ShoppingListTest.php`

```php
<?php

namespace Tests\Feature;

use App\Models\Item;
use App\Models\Location;
use App\Models\ShoppingListItem;
use App\Models\User;
use App\Models\Vendor;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ShoppingListTest extends TestCase
{
    use RefreshDatabase;

    public function test_inventory_manager_can_view_shopping_list(): void
    {
        $user = User::factory()->create();
        $location = Location::factory()->create();
        $location->addUser($user, 'inventory_manager');

        $response = $this->actingAs($user)
            ->get(route('locations.shopping-list.index', $location));

        $response->assertOk();
        $response->assertInertia(fn ($page) => $page
            ->component('Locations/ShoppingList/Index')
            ->has('location')
            ->has('shoppingListItems')
            ->has('vendors')
        );
    }

    public function test_member_cannot_view_shopping_list(): void
    {
        $user = User::factory()->create();
        $location = Location::factory()->create();
        $location->addUser($user, 'member');

        $response = $this->actingAs($user)
            ->get(route('locations.shopping-list.index', $location));

        $response->assertForbidden();
    }

    public function test_can_add_item_to_shopping_list(): void
    {
        $user = User::factory()->create();
        $location = Location::factory()->create();
        $location->addUser($user, 'inventory_manager');
        $vendor = Vendor::factory()->create(['location_id' => $location->id]);

        $response = $this->actingAs($user)
            ->post(route('locations.shopping-list.store', $location), [
                'item_name' => 'Test Item',
                'quantity' => 5,
                'notes' => 'Test notes',
                'vendor_id' => $vendor->id,
            ]);

        $response->assertRedirect(route('locations.shopping-list.index', $location));
        $this->assertDatabaseHas('shopping_list_items', [
            'location_id' => $location->id,
            'item_name' => 'Test Item',
            'quantity' => 5,
            'vendor_id' => $vendor->id,
            'added_by' => $user->id,
        ]);
    }

    public function test_can_remove_item_from_shopping_list(): void
    {
        $user = User::factory()->create();
        $location = Location::factory()->create();
        $location->addUser($user, 'inventory_manager');

        $shoppingListItem = ShoppingListItem::factory()->create([
            'location_id' => $location->id,
            'added_by' => $user->id,
        ]);

        $response = $this->actingAs($user)
            ->delete(route('locations.shopping-list.destroy', [$location, $shoppingListItem]));

        $response->assertRedirect(route('locations.shopping-list.index', $location));
        $this->assertDatabaseMissing('shopping_list_items', [
            'id' => $shoppingListItem->id,
        ]);
    }

    public function test_can_add_existing_item_to_shopping_list(): void
    {
        $user = User::factory()->create();
        $location = Location::factory()->create();
        $location->addUser($user, 'inventory_manager');
        $item = Item::factory()->create(['location_id' => $location->id]);

        $response = $this->actingAs($user)
            ->post(route('locations.items.add-to-shopping-list', [$location, $item]), [
                'quantity' => 3,
                'notes' => 'Need more',
            ]);

        $response->assertRedirect();
        $this->assertDatabaseHas('shopping_list_items', [
            'location_id' => $location->id,
            'item_id' => $item->id,
            'item_name' => $item->name,
            'quantity' => 3,
        ]);
    }
}
```

---

**File:** `tests/Feature/PurchaseOrderTest.php`

```php
<?php

namespace Tests\Feature;

use App\Models\Item;
use App\Models\Location;
use App\Models\PurchaseOrder;
use App\Models\PurchaseOrderItem;
use App\Models\ShoppingListItem;
use App\Models\User;
use App\Models\Vendor;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class PurchaseOrderTest extends TestCase
{
    use RefreshDatabase;

    public function test_inventory_manager_can_view_purchase_orders(): void
    {
        $user = User::factory()->create();
        $location = Location::factory()->create();
        $location->addUser($user, 'inventory_manager');

        $response = $this->actingAs($user)
            ->get(route('locations.purchase-orders.index', $location));

        $response->assertOk();
        $response->assertInertia(fn ($page) => $page
            ->component('Locations/PurchaseOrders/Index')
            ->has('location')
            ->has('orders')
        );
    }

    public function test_can_create_purchase_order(): void
    {
        $user = User::factory()->create();
        $location = Location::factory()->create();
        $location->addUser($user, 'inventory_manager');
        $vendor = Vendor::factory()->create(['location_id' => $location->id]);

        $response = $this->actingAs($user)
            ->post(route('locations.purchase-orders.store', $location), [
                'vendor_id' => $vendor->id,
                'order_date' => now()->format('Y-m-d'),
                'items' => [
                    [
                        'item_name' => 'Test Item 1',
                        'quantity_ordered' => 10,
                        'unit_cost' => 5.99,
                    ],
                    [
                        'item_name' => 'Test Item 2',
                        'quantity_ordered' => 5,
                        'unit_cost' => 12.50,
                    ],
                ],
            ]);

        $response->assertRedirect(route('locations.purchase-orders.index', $location));

        $this->assertDatabaseHas('purchase_orders', [
            'location_id' => $location->id,
            'vendor_id' => $vendor->id,
            'status' => PurchaseOrder::STATUS_DRAFT,
            'ordered_by' => $user->id,
        ]);

        $order = PurchaseOrder::where('location_id', $location->id)->first();
        $this->assertCount(2, $order->items);
    }

    public function test_order_number_is_auto_generated(): void
    {
        $user = User::factory()->create();
        $location = Location::factory()->create();
        $location->addUser($user, 'inventory_manager');
        $vendor = Vendor::factory()->create(['location_id' => $location->id]);

        $this->actingAs($user)
            ->post(route('locations.purchase-orders.store', $location), [
                'vendor_id' => $vendor->id,
                'order_date' => now()->format('Y-m-d'),
                'items' => [
                    ['item_name' => 'Test', 'quantity_ordered' => 1],
                ],
            ]);

        $order = PurchaseOrder::where('location_id', $location->id)->first();
        $this->assertNotEmpty($order->order_number);
        $this->assertStringStartsWith('PO-' . $location->id . '-', $order->order_number);
    }

    public function test_can_receive_purchase_order_items(): void
    {
        $user = User::factory()->create();
        $location = Location::factory()->create();
        $location->addUser($user, 'inventory_manager');
        $vendor = Vendor::factory()->create(['location_id' => $location->id]);

        $item = Item::factory()->create([
            'location_id' => $location->id,
            'quantity_on_hand' => 10,
        ]);

        $order = PurchaseOrder::factory()->create([
            'location_id' => $location->id,
            'vendor_id' => $vendor->id,
            'status' => PurchaseOrder::STATUS_ORDERED,
            'ordered_by' => $user->id,
        ]);

        $orderItem = PurchaseOrderItem::factory()->create([
            'purchase_order_id' => $order->id,
            'item_id' => $item->id,
            'item_name' => $item->name,
            'quantity_ordered' => 20,
            'quantity_received' => 0,
        ]);

        $response = $this->actingAs($user)
            ->post(route('locations.purchase-orders.process-receive', [$location, $order]), [
                'items' => [
                    [
                        'id' => $orderItem->id,
                        'quantity_to_receive' => 20,
                    ],
                ],
            ]);

        $response->assertRedirect(route('locations.purchase-orders.show', [$location, $order]));

        // Check order item updated
        $orderItem->refresh();
        $this->assertEquals(20, $orderItem->quantity_received);

        // Check inventory updated
        $item->refresh();
        $this->assertEquals(30, $item->quantity_on_hand);

        // Check order status updated
        $order->refresh();
        $this->assertEquals(PurchaseOrder::STATUS_RECEIVED, $order->status);

        // Check item history created
        $this->assertDatabaseHas('item_history', [
            'item_id' => $item->id,
            'event_type' => 'purchase_order_received',
            'quantity_change' => 20,
            'user_id' => $user->id,
        ]);
    }

    public function test_partial_receive_updates_status_correctly(): void
    {
        $user = User::factory()->create();
        $location = Location::factory()->create();
        $location->addUser($user, 'inventory_manager');
        $vendor = Vendor::factory()->create(['location_id' => $location->id]);

        $order = PurchaseOrder::factory()->create([
            'location_id' => $location->id,
            'vendor_id' => $vendor->id,
            'status' => PurchaseOrder::STATUS_ORDERED,
            'ordered_by' => $user->id,
        ]);

        $orderItem = PurchaseOrderItem::factory()->create([
            'purchase_order_id' => $order->id,
            'item_name' => 'Test Item',
            'quantity_ordered' => 20,
            'quantity_received' => 0,
        ]);

        // Receive partial quantity
        $this->actingAs($user)
            ->post(route('locations.purchase-orders.process-receive', [$location, $order]), [
                'items' => [
                    [
                        'id' => $orderItem->id,
                        'quantity_to_receive' => 10,
                    ],
                ],
            ]);

        $order->refresh();
        $this->assertEquals(PurchaseOrder::STATUS_PARTIALLY_RECEIVED, $order->status);
    }

    public function test_shopping_list_items_deleted_after_order_creation(): void
    {
        $user = User::factory()->create();
        $location = Location::factory()->create();
        $location->addUser($user, 'inventory_manager');
        $vendor = Vendor::factory()->create(['location_id' => $location->id]);

        $shoppingListItem1 = ShoppingListItem::factory()->create([
            'location_id' => $location->id,
            'added_by' => $user->id,
        ]);
        $shoppingListItem2 = ShoppingListItem::factory()->create([
            'location_id' => $location->id,
            'added_by' => $user->id,
        ]);

        $this->actingAs($user)
            ->post(route('locations.purchase-orders.store', $location), [
                'vendor_id' => $vendor->id,
                'order_date' => now()->format('Y-m-d'),
                'items' => [
                    ['item_name' => 'Test', 'quantity_ordered' => 1],
                ],
                'shopping_list_item_ids' => [$shoppingListItem1->id, $shoppingListItem2->id],
            ]);

        $this->assertDatabaseMissing('shopping_list_items', ['id' => $shoppingListItem1->id]);
        $this->assertDatabaseMissing('shopping_list_items', ['id' => $shoppingListItem2->id]);
    }

    public function test_can_cancel_purchase_order(): void
    {
        $user = User::factory()->create();
        $location = Location::factory()->create();
        $location->addUser($user, 'inventory_manager');
        $vendor = Vendor::factory()->create(['location_id' => $location->id]);

        $order = PurchaseOrder::factory()->create([
            'location_id' => $location->id,
            'vendor_id' => $vendor->id,
            'status' => PurchaseOrder::STATUS_ORDERED,
            'ordered_by' => $user->id,
        ]);

        $response = $this->actingAs($user)
            ->post(route('locations.purchase-orders.cancel', [$location, $order]));

        $response->assertRedirect(route('locations.purchase-orders.index', $location));

        $order->refresh();
        $this->assertEquals(PurchaseOrder::STATUS_CANCELLED, $order->status);
    }

    public function test_cannot_receive_cancelled_order(): void
    {
        $user = User::factory()->create();
        $location = Location::factory()->create();
        $location->addUser($user, 'inventory_manager');
        $vendor = Vendor::factory()->create(['location_id' => $location->id]);

        $order = PurchaseOrder::factory()->create([
            'location_id' => $location->id,
            'vendor_id' => $vendor->id,
            'status' => PurchaseOrder::STATUS_CANCELLED,
            'ordered_by' => $user->id,
        ]);

        $response = $this->actingAs($user)
            ->get(route('locations.purchase-orders.receive', [$location, $order]));

        $response->assertForbidden();
    }
}
```

---

### Step 19: Create Model Factories

**File:** `database/factories/ShoppingListItemFactory.php`

```php
<?php

namespace Database\Factories;

use App\Models\Location;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

class ShoppingListItemFactory extends Factory
{
    public function definition(): array
    {
        return [
            'location_id' => Location::factory(),
            'item_name' => fake()->words(3, true),
            'quantity' => fake()->numberBetween(1, 10),
            'notes' => fake()->optional()->sentence(),
            'added_by' => User::factory(),
        ];
    }
}
```

**File:** `database/factories/PurchaseOrderFactory.php`

```php
<?php

namespace Database\Factories;

use App\Models\Location;
use App\Models\PurchaseOrder;
use App\Models\User;
use App\Models\Vendor;
use Illuminate\Database\Eloquent\Factories\Factory;

class PurchaseOrderFactory extends Factory
{
    public function definition(): array
    {
        return [
            'location_id' => Location::factory(),
            'vendor_id' => Vendor::factory(),
            'status' => PurchaseOrder::STATUS_DRAFT,
            'order_date' => now(),
            'ordered_by' => User::factory(),
        ];
    }
}
```

**File:** `database/factories/PurchaseOrderItemFactory.php`

```php
<?php

namespace Database\Factories;

use App\Models\PurchaseOrder;
use Illuminate\Database\Eloquent\Factories\Factory;

class PurchaseOrderItemFactory extends Factory
{
    public function definition(): array
    {
        return [
            'purchase_order_id' => PurchaseOrder::factory(),
            'item_name' => fake()->words(3, true),
            'quantity_ordered' => fake()->numberBetween(1, 100),
            'quantity_received' => 0,
            'unit_cost' => fake()->randomFloat(2, 1, 100),
        ];
    }
}
```

---

## Implementation Checklist

### Database & Models
- [ ] Create `shopping_list_items` migration
- [ ] Create `purchase_orders` migration
- [ ] Create `purchase_order_items` migration
- [ ] Run migrations
- [ ] Create `ShoppingListItem` model
- [ ] Create `PurchaseOrder` model
- [ ] Create `PurchaseOrderItem` model
- [ ] Add relationships to `Location` model
- [ ] Create model factories

### Controllers & Routes
- [ ] Create `ShoppingListController`
- [ ] Create `PurchaseOrderController`
- [ ] Add shopping list routes to `web.php`
- [ ] Add purchase order routes to `web.php`
- [ ] Add controller imports to `web.php`

### Frontend
- [ ] Create `ShoppingList/Index.vue` page
- [ ] Create `PurchaseOrders/Index.vue` page
- [ ] Create `PurchaseOrders/Create.vue` page
- [ ] Create `PurchaseOrders/Show.vue` page
- [ ] Create `PurchaseOrders/Receive.vue` page
- [ ] Update `LocationNavigationDropdown.vue`
- [ ] Update `ResponsiveLocationNavigation.vue`
- [ ] Update `Items/Show.vue` with "Add to Shopping List" button

### Testing
- [ ] Create `ShoppingListTest.php` feature tests
- [ ] Create `PurchaseOrderTest.php` feature tests
- [ ] Run all tests and verify they pass
- [ ] Test shopping list CRUD operations manually
- [ ] Test purchase order creation workflow
- [ ] Test purchase order receiving workflow
- [ ] Verify inventory updates correctly
- [ ] Verify item history is created

### Documentation
- [ ] Update user documentation with shopping list feature
- [ ] Update user documentation with purchase order feature
- [ ] Add screenshots/examples to docs

---

## Notes

### Order Number Format
Order numbers are auto-generated in the format: `PO-{location_id}-{YYYYMMDD}-{sequence}`

Example: `PO-5-20260127-0001`

### Status Flow
```
draft → ordered → partially_received → received
                      ↓
                  cancelled
```

### Permissions
All operations require `manageInventory` permission (inventory_manager role or higher).

### Item History Event Type
When items are received, the event type `purchase_order_received` is logged in the `item_history` table with metadata including:
- `purchase_order_id`
- `purchase_order_number`
- `vendor_name`

---

## Future Enhancements

Potential future improvements (not in scope for initial implementation):

1. **Email notifications** when orders are received
2. **PDF export** of purchase orders
3. **Recurring orders** for frequently purchased items
4. **Budget tracking** and spending reports
5. **Vendor performance** metrics
6. **Barcode scanning** for receiving
7. **Integration** with vendor APIs for automated ordering
8. **Approval workflow** for large orders
9. **Multi-currency** support
10. **Batch receiving** with CSV import

---

**End of Implementation Plan**


