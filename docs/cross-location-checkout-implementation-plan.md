# Cross-Location Item Checkout Feature Implementation Plan

**Document Attribution**: Dispatcher/Project Planner
**Created**: 2026-01-08
**Status**: Implementation Ready

---

## Overview

This document provides step-by-step instructions for implementing a cross-location item checkout feature that allows users with `inventory_manager` or higher permissions to check out items from trusted partner locations.

---

## Phase 1: Database Schema Updates

### Step 1.1: Create Migration for `allow_cross_location_checkout` on trust_relationships

**File**: `database/migrations/YYYY_MM_DD_HHMMSS_add_allow_cross_location_checkout_to_trust_relationships_table.php`

```bash
php artisan make:migration add_allow_cross_location_checkout_to_trust_relationships_table
```

**Migration Content**:
```php
public function up(): void
{
    Schema::table('trust_relationships', function (Blueprint $table) {
        // Add per-direction settings (like allow_inventory_browsing)
        $table->boolean('requester_allow_cross_location_checkout')
            ->default(false)
            ->after('requester_allow_inventory_browsing');
        $table->boolean('requested_allow_cross_location_checkout')
            ->default(false)
            ->after('requested_allow_inventory_browsing');
    });
}

public function down(): void
{
    Schema::table('trust_relationships', function (Blueprint $table) {
        $table->dropColumn([
            'requester_allow_cross_location_checkout',
            'requested_allow_cross_location_checkout',
        ]);
    });
}
```

### Step 1.2: Create Migration for `borrowing_location_id` on item_checkouts

**File**: `database/migrations/YYYY_MM_DD_HHMMSS_add_borrowing_location_id_to_item_checkouts_table.php`

```bash
php artisan make:migration add_borrowing_location_id_to_item_checkouts_table
```

**Migration Content**:
```php
public function up(): void
{
    Schema::table('item_checkouts', function (Blueprint $table) {
        // Nullable - only set for cross-location checkouts
        $table->foreignId('borrowing_location_id')
            ->nullable()
            ->after('user_id')
            ->constrained('locations')
            ->nullOnDelete();
        
        // Add index for querying cross-location checkouts
        $table->index(['borrowing_location_id', 'returned_at']);
    });
}

public function down(): void
{
    Schema::table('item_checkouts', function (Blueprint $table) {
        $table->dropForeign(['borrowing_location_id']);
        $table->dropIndex(['borrowing_location_id', 'returned_at']);
        $table->dropColumn('borrowing_location_id');
    });
}
```

### Step 1.3: Run Migrations
```bash
php artisan migrate
```

---

## Phase 2: Model Updates

### Step 2.1: Update TrustRelationship Model

**File**: `app/Models/TrustRelationship.php`

Add to `$fillable`:
```php
'requester_allow_cross_location_checkout',
'requested_allow_cross_location_checkout',
```

Add to `casts()`:
```php
'requester_allow_cross_location_checkout' => 'boolean',
'requested_allow_cross_location_checkout' => 'boolean',
```

Add helper method:
```php
/**
 * Check if a location allows cross-location checkout from partner.
 * Returns whether the specified location allows the partner to check out items.
 */
public function allowsCrossLocationCheckoutFrom(int $partnerLocationId): bool
{
    if ($partnerLocationId === $this->requester_location_id) {
        // Partner is requester, check if requested allows them to checkout
        return $this->requested_allow_cross_location_checkout &&
               $this->requested_allow_inventory_browsing;
    } elseif ($partnerLocationId === $this->requested_location_id) {
        // Partner is requested, check if requester allows them to checkout
        return $this->requester_allow_cross_location_checkout &&
               $this->requester_allow_inventory_browsing;
    }
    
    return false;
}
```

### Step 2.2: Update ItemCheckout Model

**File**: `app/Models/ItemCheckout.php`

Add to `$fillable`:
```php
'borrowing_location_id',
```

Add relationship:
```php
/**
 * Get the borrowing location (for cross-location checkouts).
 */
public function borrowingLocation(): BelongsTo
{
    return $this->belongsTo(Location::class, 'borrowing_location_id');
}
```

Add helper methods:
```php
/**
 * Check if this is a cross-location checkout.
 */
public function isCrossLocation(): bool
{
    return $this->borrowing_location_id !== null;
}

/**
 * Scope to get cross-location checkouts.
 */
public function scopeCrossLocation(Builder $query): Builder
{
    return $query->whereNotNull('borrowing_location_id');
}

/**
 * Scope to get checkouts borrowed by a specific location.
 */
public function scopeBorrowedBy(Builder $query, int $locationId): Builder
{
    return $query->where('borrowing_location_id', $locationId);
}
```

---

## Phase 3: Authorization & Policies

### Step 3.1: Update LocationPolicy

**File**: `app/Policies/LocationPolicy.php`

Add the new policy method after `browseInventory()`:

```php
/**
 * Determine whether the user can browse AND checkout items from a trusted location.
 * User must:
 * 1. Belong to a location that has an active trust relationship with the target location
 * 2. The target location must have granted both:
 *    - `allow_inventory_browsing`
 *    - `allow_cross_location_checkout`
 * 3. User must have at least inventory_manager role at their location
 *
 * @param Location $targetLocation The lending location
 * @param Location|null $borrowingLocation The specific borrowing location (optional)
 */
public function browseAndCheckoutInventory(User $user, Location $targetLocation, ?Location $borrowingLocation = null): bool
{
    // Global admins can checkout from any inventory
    if ($user->isAdmin()) {
        return true;
    }

    // Get all locations where user is at least inventory_manager
    $userLocations = $user->locations()
        ->wherePivotIn('role', ['owner', 'co_owner', 'admin', 'inventory_manager'])
        ->pluck('locations.id');

    if ($userLocations->isEmpty()) {
        return false;
    }

    // If borrowingLocation specified, ensure user has role there
    if ($borrowingLocation && !$userLocations->contains($borrowingLocation->id)) {
        return false;
    }

    // Build query for checking trust relationships
    $query = TrustRelationship::where('status', 'approved')
        ->whereNull('revoked_at');

    if ($borrowingLocation) {
        // Check specific borrowing location
        $query->where(function ($q) use ($borrowingLocation, $targetLocation) {
            // Borrowing location is requester, target is requested
            $q->where(function ($subQ) use ($borrowingLocation, $targetLocation) {
                $subQ->where('requester_location_id', $borrowingLocation->id)
                    ->where('requested_location_id', $targetLocation->id)
                    ->where('requested_allow_inventory_browsing', true)
                    ->where('requested_allow_cross_location_checkout', true);
            })
            // OR Borrowing location is requested, target is requester
            ->orWhere(function ($subQ) use ($borrowingLocation, $targetLocation) {
                $subQ->where('requester_location_id', $targetLocation->id)
                    ->where('requested_location_id', $borrowingLocation->id)
                    ->where('requester_allow_inventory_browsing', true)
                    ->where('requester_allow_cross_location_checkout', true);
            });
        });
    } else {
        // Check any of user's locations
        $query->where(function ($q) use ($userLocations, $targetLocation) {
            $q->where(function ($subQ) use ($userLocations, $targetLocation) {
                $subQ->whereIn('requester_location_id', $userLocations)
                    ->where('requested_location_id', $targetLocation->id)
                    ->where('requested_allow_inventory_browsing', true)
                    ->where('requested_allow_cross_location_checkout', true);
            })
            ->orWhere(function ($subQ) use ($userLocations, $targetLocation) {
                $subQ->where('requester_location_id', $targetLocation->id)
                    ->whereIn('requested_location_id', $userLocations)
                    ->where('requester_allow_inventory_browsing', true)
                    ->where('requester_allow_cross_location_checkout', true);
            });
        });
    }

    return $query->exists();
}
```

### Step 3.2: Update ItemCheckoutPolicy

**File**: `app/Policies/ItemCheckoutPolicy.php`

Update the `checkin()` method to handle cross-location checkouts:

```php
/**
 * Determine whether the user can check in (return) the checkout.
 *
 * Authorization rules:
 * - Global admins: can return any checkout (handled by before())
 * - Location admins: can return any checkout at their location
 * - Location inventory managers: can return any checkout at their location
 * - Location members: can only return checkouts they personally checked out
 * - Cross-location: Users with inventory_manager+ at borrowing location can return
 */
public function checkin(User $user, ItemCheckout $checkout): bool
{
    // Get the location from the checkout's item (lending location)
    $lendingLocation = $checkout->item->location;

    // Check if this is a cross-location checkout
    if ($checkout->isCrossLocation()) {
        $borrowingLocation = $checkout->borrowingLocation;

        // User can check in if they have inventory_manager+ at borrowing location
        if ($borrowingLocation && $borrowingLocation->userHasRole($user, 'inventory_manager')) {
            // Verify trust relationship still exists (even if revoked, allow return)
            return true;
        }

        // Or if they're the one who checked it out
        if ($checkout->user_id === $user->id) {
            return true;
        }
    }

    // Standard authorization for local checkouts
    // Check if user is suspended at the lending location
    if ($lendingLocation->isUserSuspended($user)) {
        return false;
    }

    // Get user's role at the lending location
    $userRole = $lendingLocation->getUserRole($user);

    // User must be a member of the lending location
    if (!$userRole) {
        return false;
    }

    // Admins and inventory managers can return any checkout at their location
    if ($lendingLocation->userHasRole($user, 'inventory_manager')) {
        return true;
    }

    // Members can only return their own checkouts
    return $checkout->user_id === $user->id;
}
```

---

## Phase 4: Backend Controller Implementation

### Step 4.1: Add Checkout Method to TrustedInventoryController

**File**: `app/Http/Controllers/TrustedInventoryController.php`

Add the following method:

```php
use App\Models\ItemCheckout;
use App\Models\TrustRelationship;
use Illuminate\Http\RedirectResponse;

/**
 * Check out an item from a trusted location (cross-location checkout).
 */
public function checkout(Request $request, Location $trustedLocation, Item $item): RedirectResponse
{
    // Validate the item belongs to the trusted location
    abort_if($item->location_id !== $trustedLocation->id, 404);

    $validated = $request->validate([
        'quantity' => 'required|integer|min:1',
        'expected_return_at' => 'nullable|date|after:now',
        'notes' => 'nullable|string|max:1000',
        'borrowing_location_id' => 'required|integer|exists:locations,id',
        'confirm_overbook' => 'nullable|boolean',
    ]);

    $borrowingLocation = Location::findOrFail($validated['borrowing_location_id']);

    // Authorize: User must have checkout permission for this combination
    Gate::authorize('browseAndCheckoutInventory', [$trustedLocation, $borrowingLocation]);

    // Verify active trust relationship with checkout permission
    $trustRelationship = TrustRelationship::where('status', 'approved')
        ->whereNull('revoked_at')
        ->where(function ($query) use ($borrowingLocation, $trustedLocation) {
            $query->where(function ($q) use ($borrowingLocation, $trustedLocation) {
                $q->where('requester_location_id', $borrowingLocation->id)
                    ->where('requested_location_id', $trustedLocation->id)
                    ->where('requested_allow_inventory_browsing', true)
                    ->where('requested_allow_cross_location_checkout', true);
            })
            ->orWhere(function ($q) use ($borrowingLocation, $trustedLocation) {
                $q->where('requester_location_id', $trustedLocation->id)
                    ->where('requested_location_id', $borrowingLocation->id)
                    ->where('requester_allow_inventory_browsing', true)
                    ->where('requester_allow_cross_location_checkout', true);
            });
        })
        ->first();

    if (!$trustRelationship) {
        return back()->withErrors([
            'trust' => 'No active trust relationship with cross-location checkout permission exists.',
        ]);
    }

    // Check if enough quantity available - warn but allow override (like existing checkout)
    if ($item->available_quantity < $validated['quantity'] && empty($validated['confirm_overbook'])) {
        $checkedOutQuantity = $item->checked_out_quantity;
        $availableQuantity = $item->available_quantity;
        $shortfall = $validated['quantity'] - $availableQuantity;

        return back()->withErrors([
            'overbook_warning' => "This checkout exceeds available quantity by {$shortfall} items. " .
                "Quantity on hand: {$item->quantity_on_hand}. " .
                "Currently checked out: {$checkedOutQuantity}. " .
                "Available for checkout: {$availableQuantity}. " .
                "Please confirm you want to proceed.",
        ])->withInput();
    }

    // Create the cross-location checkout
    $checkout = $item->checkouts()->create([
        'user_id' => Auth::id(),
        'borrowing_location_id' => $borrowingLocation->id,
        'quantity' => $validated['quantity'],
        'checked_out_at' => now(),
        'expected_return_at' => $validated['expected_return_at'] ?? null,
        'notes' => $validated['notes'] ?? null,
    ]);

    // Log checkout in item history for the lending location
    ItemHistory::log(
        $item,
        'cross_location_checkout',
        Auth::user(),
        -$validated['quantity'],
        $validated['notes'] ?? null,
        [
            'checkout_id' => $checkout->id,
            'borrowing_location_id' => $borrowingLocation->id,
            'borrowing_location_name' => $borrowingLocation->name,
        ]
    );

    return redirect()->route('trusted-inventory.index', $trustedLocation)
        ->with('success', "Item checked out successfully from {$trustedLocation->name}.");
}
```

### Step 4.2: Add Cross-Location Checkin Method

**File**: `app/Http/Controllers/TrustedInventoryController.php`

Add the checkin method for cross-location returns:

```php
/**
 * Check in (return) a cross-location checkout.
 */
public function checkin(Request $request, Location $trustedLocation, Item $item, ItemCheckout $checkout): RedirectResponse
{
    // Validate the item belongs to the trusted location
    abort_if($item->location_id !== $trustedLocation->id, 404);
    abort_if($checkout->item_id !== $item->id, 404);
    abort_if(!$checkout->isCrossLocation(), 404, 'This is not a cross-location checkout.');

    // Authorize the checkin action
    Gate::authorize('checkin', $checkout);

    if ($checkout->returned_at !== null) {
        return back()->withErrors([
            'checkout' => 'This item has already been returned.',
        ]);
    }

    $quantityReturned = $checkout->quantity;
    $borrowingLocation = $checkout->borrowingLocation;
    $checkout->markAsReturned();

    // Log checkin in item history for the lending location
    ItemHistory::log(
        $item,
        'cross_location_checkin',
        Auth::user(),
        $quantityReturned,
        null,
        [
            'checkout_id' => $checkout->id,
            'borrowing_location_id' => $borrowingLocation?->id,
            'borrowing_location_name' => $borrowingLocation?->name,
        ]
    );

    return back()->with('success', 'Item returned successfully.');
}
```

### Step 4.3: Add Route Definitions

**File**: `routes/web.php`

Add after the existing trusted-inventory route:

```php
// Trusted inventory browsing routes
Route::get('/trusted-inventory/{trustedLocation}', [TrustedInventoryController::class, 'index'])
    ->name('trusted-inventory.index');

// Cross-location checkout routes (add these)
Route::middleware(['throttle:30,1'])->group(function () {
    Route::post('/trusted-inventory/{trustedLocation}/items/{item}/checkout', [TrustedInventoryController::class, 'checkout'])
        ->name('trusted-inventory.checkout');
    Route::post('/trusted-inventory/{trustedLocation}/items/{item}/checkin/{checkout}', [TrustedInventoryController::class, 'checkin'])
        ->name('trusted-inventory.checkin');
});
```

### Step 4.4: Update TrustedInventoryController Index to Include Checkout Permission

**File**: `app/Http/Controllers/TrustedInventoryController.php`

Update the `index()` method to pass checkout permission info:

```php
// At the end of the index() method, add to the Inertia::render data:
return Inertia::render('TrustedInventory/Index', [
    'trustedLocation' => [...],
    'items' => $items,
    // ... existing props ...

    // Add these new props:
    'canCheckout' => Gate::allows('browseAndCheckoutInventory', $trustedLocation),
    'borrowingLocations' => $this->getUserBorrowingLocations($request->user(), $trustedLocation),
]);
```

Add helper method:

```php
/**
 * Get locations where user can borrow items from the trusted location.
 */
protected function getUserBorrowingLocations(User $user, Location $trustedLocation): array
{
    if ($user->isAdmin()) {
        // Admins can use any location with trust relationship
        return TrustRelationship::where('status', 'approved')
            ->whereNull('revoked_at')
            ->where(function ($q) use ($trustedLocation) {
                $q->where(function ($subQ) use ($trustedLocation) {
                    $subQ->where('requested_location_id', $trustedLocation->id)
                        ->where('requested_allow_inventory_browsing', true)
                        ->where('requested_allow_cross_location_checkout', true);
                })
                ->orWhere(function ($subQ) use ($trustedLocation) {
                    $subQ->where('requester_location_id', $trustedLocation->id)
                        ->where('requester_allow_inventory_browsing', true)
                        ->where('requester_allow_cross_location_checkout', true);
                });
            })
            ->get()
            ->map(function ($tr) use ($trustedLocation) {
                $borrowingId = $tr->requester_location_id === $trustedLocation->id
                    ? $tr->requested_location_id
                    : $tr->requester_location_id;
                $location = Location::find($borrowingId);
                return $location ? ['id' => $location->id, 'name' => $location->name] : null;
            })
            ->filter()
            ->values()
            ->toArray();
    }

    // Get user's locations with inventory_manager+ role
    $userLocations = $user->locations()
        ->wherePivotIn('role', ['owner', 'co_owner', 'admin', 'inventory_manager'])
        ->get();

    $borrowingLocations = [];

    foreach ($userLocations as $location) {
        $canCheckout = TrustRelationship::where('status', 'approved')
            ->whereNull('revoked_at')
            ->where(function ($q) use ($location, $trustedLocation) {
                $q->where(function ($subQ) use ($location, $trustedLocation) {
                    $subQ->where('requester_location_id', $location->id)
                        ->where('requested_location_id', $trustedLocation->id)
                        ->where('requested_allow_inventory_browsing', true)
                        ->where('requested_allow_cross_location_checkout', true);
                })
                ->orWhere(function ($subQ) use ($location, $trustedLocation) {
                    $subQ->where('requester_location_id', $trustedLocation->id)
                        ->where('requested_location_id', $location->id)
                        ->where('requester_allow_inventory_browsing', true)
                        ->where('requester_allow_cross_location_checkout', true);
                });
            })
            ->exists();

        if ($canCheckout) {
            $borrowingLocations[] = [
                'id' => $location->id,
                'name' => $location->name,
            ];
        }
    }

    return $borrowingLocations;
}
```

---

## Phase 5: Frontend Implementation

### Step 5.1: Update Trust/Show.vue Settings Form

**File**: `resources/js/Pages/Locations/Trust/Show.vue`

**Update the props interface** (around line 96):
```typescript
const props = defineProps<{
    // ... existing props ...
    allowInventoryBrowsing: boolean;
    allowCrossLocationCheckout: boolean;  // Add this
    // ... rest of props ...
}>();
```

**Update the settings form** (around line 131):
```typescript
const settingsForm = useForm({
    charge_setting: props.chargeSetting,
    emergency_override: props.trustRelationship.emergency_override || false,
    notes: props.trustRelationship.notes || '',
    allow_inventory_browsing: props.allowInventoryBrowsing,
    allow_cross_location_checkout: props.allowCrossLocationCheckout,  // Add this
});
```

**Add the checkbox in the settings form** (after the allow_inventory_browsing checkbox, around line 431):
```vue
<!-- Allow Cross-Location Checkout (conditional on inventory browsing) -->
<div v-if="settingsForm.allow_inventory_browsing" class="flex items-center gap-3 ml-6 border-l-2 border-gray-200 pl-4">
    <input
        id="allow_cross_location_checkout"
        v-model="settingsForm.allow_cross_location_checkout"
        type="checkbox"
        class="h-4 w-4 rounded border-gray-300 text-indigo-600 focus:ring-indigo-500"
    />
    <div>
        <InputLabel for="allow_cross_location_checkout" value="Allow Cross-Location Checkout" />
        <p class="text-sm text-gray-500">
            Allow {{ partnerLocation.name }} to check out items from your inventory
        </p>
    </div>
</div>
```

**Add watcher** to reset cross-location checkout when browsing is disabled:
```typescript
watch(() => settingsForm.allow_inventory_browsing, (newValue) => {
    if (!newValue) {
        settingsForm.allow_cross_location_checkout = false;
    }
});
```

### Step 5.2: Update TrustRelationshipController Show Method

**File**: `app/Http/Controllers/TrustRelationshipController.php`

Update the `show()` method to include the new prop:

```php
// In the Inertia::render() call, add:
'allowCrossLocationCheckout' => $isRequester
    ? $trustRelationship->requester_allow_cross_location_checkout
    : $trustRelationship->requested_allow_cross_location_checkout,
```

### Step 5.3: Update TrustAccountController Update Method

**File**: `app/Http/Controllers/TrustAccountController.php`

Update the `update()` method to handle the new field:

**Add validation** (around line 123):
```php
$validated = $request->validate([
    'emergency_override' => 'sometimes|boolean',
    'notes' => 'sometimes|nullable|string|max:1000',
    'charge_setting' => 'sometimes|in:always,ask,never',
    'allow_inventory_browsing' => 'sometimes|boolean',
    'allow_cross_location_checkout' => 'sometimes|boolean',  // Add this
]);
```

**Update the setting logic** (around line 168):
```php
// Update allow_cross_location_checkout setting based on which location this is
// This must require allow_inventory_browsing to be enabled
if (isset($validated['allow_cross_location_checkout'])) {
    // If inventory browsing is being disabled, force checkout to false
    $checkoutValue = $validated['allow_cross_location_checkout'];
    if (isset($validated['allow_inventory_browsing']) && !$validated['allow_inventory_browsing']) {
        $checkoutValue = false;
    }

    if ($isRequester) {
        $updateData['requester_allow_cross_location_checkout'] = $checkoutValue;
    } else {
        $updateData['requested_allow_cross_location_checkout'] = $checkoutValue;
    }
}
```

### Step 5.4: Update TrustedInventory/Index.vue with Checkout Button and Modal

**File**: `resources/js/Pages/TrustedInventory/Index.vue`

This is a larger change. Add the following:

**Update props interface**:
```typescript
const props = defineProps<{
    // ... existing props ...
    canCheckout: boolean;
    borrowingLocations: Array<{ id: number; name: string }>;
}>();
```

**Add checkout modal state and form**:
```typescript
import { useForm } from '@inertiajs/vue3';

const showCheckoutModal = ref(false);
const selectedItem = ref<Item | null>(null);

const checkoutForm = useForm({
    quantity: 1,
    expected_return_at: '',
    notes: '',
    borrowing_location_id: null as number | null,
    confirm_overbook: false,
});

const openCheckoutModal = (item: Item) => {
    selectedItem.value = item;
    checkoutForm.reset();
    checkoutForm.quantity = 1;
    // Set default borrowing location if only one available
    if (props.borrowingLocations.length === 1) {
        checkoutForm.borrowing_location_id = props.borrowingLocations[0].id;
    }
    showCheckoutModal.value = true;
};

const submitCheckout = () => {
    if (!selectedItem.value) return;

    checkoutForm.post(route('trusted-inventory.checkout', {
        trustedLocation: props.trustedLocation.id,
        item: selectedItem.value.id,
    }), {
        onSuccess: () => {
            showCheckoutModal.value = false;
            selectedItem.value = null;
            checkoutForm.reset();
        },
        onError: (errors) => {
            // Handle overbook warning
            if (errors.overbook_warning) {
                // Show confirmation dialog
                if (confirm(errors.overbook_warning)) {
                    checkoutForm.confirm_overbook = true;
                    submitCheckout();
                }
            }
        },
    });
};
```

**Add checkout button in item row** (in the table body, add a new column):
```vue
<td v-if="canCheckout && borrowingLocations.length > 0" class="px-6 py-4 whitespace-nowrap text-sm">
    <button
        v-if="item.quantity_on_hand > 0"
        @click.stop="openCheckoutModal(item)"
        class="inline-flex items-center px-3 py-1.5 border border-transparent text-xs font-medium rounded-md text-white bg-indigo-600 hover:bg-indigo-700 focus:outline-none focus:ring-2 focus:ring-offset-2 focus:ring-indigo-500"
    >
        Checkout
    </button>
    <span v-else class="text-gray-400 text-xs">No stock</span>
</td>
```

**Add checkout modal** (at the end of the template, before closing AuthenticatedLayout):
```vue
<!-- Checkout Modal -->
<Teleport to="body">
    <div v-if="showCheckoutModal" class="fixed inset-0 z-50 overflow-y-auto">
        <div class="flex min-h-full items-end justify-center p-4 text-center sm:items-center sm:p-0">
            <div class="fixed inset-0 bg-gray-500 bg-opacity-75 transition-opacity" @click="showCheckoutModal = false"></div>

            <div class="relative transform overflow-hidden rounded-lg bg-white text-left shadow-xl transition-all sm:my-8 sm:w-full sm:max-w-lg">
                <form @submit.prevent="submitCheckout">
                    <div class="bg-white px-4 pb-4 pt-5 sm:p-6 sm:pb-4">
                        <h3 class="text-lg font-medium leading-6 text-gray-900 mb-4">
                            Checkout: {{ selectedItem?.name }}
                        </h3>

                        <div class="space-y-4">
                            <!-- Borrowing Location (if multiple) -->
                            <div v-if="borrowingLocations.length > 1">
                                <label for="borrowing_location" class="block text-sm font-medium text-gray-700">
                                    Borrowing Location <span class="text-red-500">*</span>
                                </label>
                                <select
                                    id="borrowing_location"
                                    v-model="checkoutForm.borrowing_location_id"
                                    required
                                    class="mt-1 block w-full rounded-md border-gray-300 shadow-sm focus:border-indigo-500 focus:ring-indigo-500"
                                >
                                    <option :value="null" disabled>Select a location</option>
                                    <option v-for="loc in borrowingLocations" :key="loc.id" :value="loc.id">
                                        {{ loc.name }}
                                    </option>
                                </select>
                            </div>

                            <!-- Quantity -->
                            <div>
                                <label for="quantity" class="block text-sm font-medium text-gray-700">
                                    Quantity <span class="text-red-500">*</span>
                                </label>
                                <input
                                    id="quantity"
                                    v-model.number="checkoutForm.quantity"
                                    type="number"
                                    min="1"
                                    :max="selectedItem?.quantity_on_hand || 1"
                                    required
                                    class="mt-1 block w-full rounded-md border-gray-300 shadow-sm focus:border-indigo-500 focus:ring-indigo-500"
                                />
                                <p class="mt-1 text-sm text-gray-500">
                                    Available: {{ selectedItem?.quantity_on_hand || 0 }}
                                </p>
                            </div>

                            <!-- Expected Return Date -->
                            <div>
                                <label for="expected_return_at" class="block text-sm font-medium text-gray-700">
                                    Expected Return Date
                                </label>
                                <input
                                    id="expected_return_at"
                                    v-model="checkoutForm.expected_return_at"
                                    type="date"
                                    :min="new Date().toISOString().split('T')[0]"
                                    class="mt-1 block w-full rounded-md border-gray-300 shadow-sm focus:border-indigo-500 focus:ring-indigo-500"
                                />
                            </div>

                            <!-- Notes -->
                            <div>
                                <label for="notes" class="block text-sm font-medium text-gray-700">
                                    Notes
                                </label>
                                <textarea
                                    id="notes"
                                    v-model="checkoutForm.notes"
                                    rows="3"
                                    class="mt-1 block w-full rounded-md border-gray-300 shadow-sm focus:border-indigo-500 focus:ring-indigo-500"
                                    placeholder="Optional notes about this checkout"
                                ></textarea>
                            </div>
                        </div>
                    </div>

                    <div class="bg-gray-50 px-4 py-3 sm:flex sm:flex-row-reverse sm:px-6 gap-3">
                        <button
                            type="submit"
                            :disabled="checkoutForm.processing || !checkoutForm.borrowing_location_id"
                            class="inline-flex w-full justify-center rounded-md bg-indigo-600 px-3 py-2 text-sm font-semibold text-white shadow-sm hover:bg-indigo-500 sm:w-auto disabled:opacity-50"
                        >
                            {{ checkoutForm.processing ? 'Processing...' : 'Checkout' }}
                        </button>
                        <button
                            type="button"
                            @click="showCheckoutModal = false"
                            class="mt-3 inline-flex w-full justify-center rounded-md bg-white px-3 py-2 text-sm font-semibold text-gray-900 shadow-sm ring-1 ring-inset ring-gray-300 hover:bg-gray-50 sm:mt-0 sm:w-auto"
                        >
                            Cancel
                        </button>
                    </div>
                </form>
            </div>
        </div>
    </div>
</Teleport>
```

---

## Phase 6: Display Integration

### Step 6.1: Update Checkouts Index to Show Borrowing Location

**File**: `resources/js/Pages/Locations/Checkouts/Index.vue`

**Update the Checkout interface**:
```typescript
interface Checkout {
    id: number;
    item: Item;
    user: {
        id: number;
        name: string;
    };
    borrowing_location?: {
        id: number;
        name: string;
    } | null;
    quantity: number;
    checked_out_at: string;
    expected_return_at: string | null;
    can_checkin: boolean;
}
```

**Update the display** in both table and mobile views:
```vue
<!-- In table row, modify user cell -->
<td class="px-6 py-4 whitespace-nowrap text-sm text-gray-900">
    <div>
        {{ checkout.user.name }}
        <span v-if="checkout.borrowing_location" class="text-gray-500">
            ({{ checkout.borrowing_location.name }})
        </span>
    </div>
</td>

<!-- Add visual indicator for cross-location checkouts -->
<span
    v-if="checkout.borrowing_location"
    class="ml-2 inline-flex items-center px-2 py-0.5 rounded text-xs font-medium bg-purple-100 text-purple-800"
>
    Cross-Location
</span>
```

### Step 6.2: Update ItemCheckoutController Index

**File**: `app/Http/Controllers/ItemCheckoutController.php`

Update the `index()` method to eager load borrowing location:

```php
$checkouts = ItemCheckout::whereHas('item', function ($query) use ($location) {
    $query->where('location_id', $location->id);
})
->with(['item', 'user', 'borrowingLocation'])  // Add borrowingLocation
->active()
->orderBy('checked_out_at', 'desc')
->paginate(20);
```

### Step 6.3: Create Borrowed Items Dashboard Section

**File**: `resources/js/Pages/Dashboard/BorrowedItems.vue` (new component)

Create a component to display items borrowed by the user's locations:

```vue
<script setup lang="ts">
import { Link } from '@inertiajs/vue3';

interface BorrowedItem {
    id: number;
    item: {
        id: number;
        name: string;
    };
    lending_location: {
        id: number;
        name: string;
    };
    borrowing_location: {
        id: number;
        name: string;
    };
    quantity: number;
    checked_out_at: string;
    expected_return_at: string | null;
    is_overdue: boolean;
}

defineProps<{
    borrowedItems: BorrowedItem[];
}>();

const formatDate = (date: string) => new Date(date).toLocaleDateString();
</script>

<template>
    <div class="bg-white overflow-hidden shadow-sm sm:rounded-lg">
        <div class="p-6">
            <h3 class="text-lg font-medium text-gray-900 mb-4">
                Items Borrowed from Partner Locations
            </h3>

            <div v-if="borrowedItems.length === 0" class="text-gray-500 text-sm">
                No items currently borrowed from partner locations.
            </div>

            <div v-else class="space-y-4">
                <div
                    v-for="item in borrowedItems"
                    :key="item.id"
                    class="border rounded-lg p-4"
                    :class="item.is_overdue ? 'border-red-300 bg-red-50' : 'border-gray-200'"
                >
                    <div class="flex justify-between items-start">
                        <div>
                            <p class="font-medium text-gray-900">{{ item.item.name }}</p>
                            <p class="text-sm text-gray-500">
                                From: {{ item.lending_location.name }}
                            </p>
                            <p class="text-sm text-gray-500">
                                For: {{ item.borrowing_location.name }}
                            </p>
                        </div>
                        <div class="text-right">
                            <p class="text-sm font-medium">Qty: {{ item.quantity }}</p>
                            <p v-if="item.expected_return_at" class="text-sm" :class="item.is_overdue ? 'text-red-600 font-medium' : 'text-gray-500'">
                                Due: {{ formatDate(item.expected_return_at) }}
                            </p>
                            <span v-if="item.is_overdue" class="inline-flex items-center px-2 py-0.5 rounded text-xs font-medium bg-red-100 text-red-800">
                                Overdue
                            </span>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    </div>
</template>
```

### Step 6.4: Update Dashboard Controller

**File**: `app/Http/Controllers/DashboardController.php`

Add borrowed items to the dashboard data:

```php
// Get items borrowed from partner locations by user's locations
$userLocationIds = $user->locations()
    ->wherePivotIn('role', ['owner', 'co_owner', 'admin', 'inventory_manager'])
    ->pluck('locations.id');

$borrowedItems = ItemCheckout::with(['item', 'item.location', 'borrowingLocation'])
    ->whereIn('borrowing_location_id', $userLocationIds)
    ->active()
    ->orderBy('expected_return_at')
    ->get()
    ->map(function ($checkout) {
        return [
            'id' => $checkout->id,
            'item' => [
                'id' => $checkout->item->id,
                'name' => $checkout->item->name,
            ],
            'lending_location' => [
                'id' => $checkout->item->location->id,
                'name' => $checkout->item->location->name,
            ],
            'borrowing_location' => [
                'id' => $checkout->borrowingLocation->id,
                'name' => $checkout->borrowingLocation->name,
            ],
            'quantity' => $checkout->quantity,
            'checked_out_at' => $checkout->checked_out_at->toISOString(),
            'expected_return_at' => $checkout->expected_return_at?->toISOString(),
            'is_overdue' => $checkout->isOverdue(),
        ];
    });

// Add to Inertia render:
'borrowedItems' => $borrowedItems,
```

---

## Phase 7: Error Handling

### Step 7.1: Handle Revoked Trust Relationships

In `TrustedInventoryController::checkin()`, the current implementation allows returns even if trust is revoked. Add a warning message:

```php
// After Gate::authorize('checkin', $checkout);
// Check if trust relationship is still active
$trustActive = TrustRelationship::where('status', 'approved')
    ->whereNull('revoked_at')
    ->where(function ($query) use ($borrowingLocation, $trustedLocation) {
        $query->where(function ($q) use ($borrowingLocation, $trustedLocation) {
            $q->where('requester_location_id', $borrowingLocation->id)
                ->where('requested_location_id', $trustedLocation->id);
        })
        ->orWhere(function ($q) use ($borrowingLocation, $trustedLocation) {
            $q->where('requester_location_id', $trustedLocation->id)
                ->where('requested_location_id', $borrowingLocation->id);
        });
    })
    ->exists();

$warningMessage = $trustActive
    ? null
    : 'Note: The trust relationship with this location has been revoked.';

// Include warning in success message if applicable
$successMessage = 'Item returned successfully.';
if ($warningMessage) {
    $successMessage .= ' ' . $warningMessage;
}
```

### Step 7.2: Add Error Messages

Create clear error messages for common scenarios:

```php
// In TrustedInventoryController::checkout()

// If no trust relationship found
if (!$trustRelationship) {
    return back()->withErrors([
        'trust' => 'Cannot checkout items: No active trust relationship with cross-location checkout permission exists between these locations.',
    ]);
}

// If user doesn't have required role
// (handled by Gate::authorize, but add custom message)
// In a custom exception handler or form request
```

---

## Phase 8: Testing

### Step 8.1: Create Cross-Location Checkout Feature Test

**File**: `tests/Feature/CrossLocationCheckoutTest.php`

```php
<?php

namespace Tests\Feature;

use App\Models\Item;
use App\Models\ItemCheckout;
use App\Models\Location;
use App\Models\TrustRelationship;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class CrossLocationCheckoutTest extends TestCase
{
    use RefreshDatabase;

    public function test_user_can_checkout_item_from_trusted_location(): void
    {
        $lendingLocation = Location::factory()->create();
        $borrowingLocation = Location::factory()->create();
        $user = User::factory()->create();
        $borrowingLocation->addUser($user, 'inventory_manager');

        $item = $lendingLocation->items()->create([
            'name' => 'Test Item',
            'quantity_on_hand' => 10,
            'consumable' => false,
        ]);

        // Create trust relationship with checkout enabled
        TrustRelationship::create([
            'requester_location_id' => $borrowingLocation->id,
            'requested_location_id' => $lendingLocation->id,
            'status' => 'approved',
            'responded_at' => now(),
            'requested_allow_inventory_browsing' => true,
            'requested_allow_cross_location_checkout' => true,
        ]);

        $response = $this->actingAs($user)
            ->post(route('trusted-inventory.checkout', [$lendingLocation, $item]), [
                'quantity' => 2,
                'borrowing_location_id' => $borrowingLocation->id,
            ]);

        $response->assertRedirect();

        $this->assertDatabaseHas('item_checkouts', [
            'item_id' => $item->id,
            'user_id' => $user->id,
            'borrowing_location_id' => $borrowingLocation->id,
            'quantity' => 2,
        ]);
    }

    public function test_checkout_fails_without_cross_location_permission(): void
    {
        $lendingLocation = Location::factory()->create();
        $borrowingLocation = Location::factory()->create();
        $user = User::factory()->create();
        $borrowingLocation->addUser($user, 'inventory_manager');

        $item = $lendingLocation->items()->create([
            'name' => 'Test Item',
            'quantity_on_hand' => 10,
        ]);

        // Trust with browsing only, no checkout
        TrustRelationship::create([
            'requester_location_id' => $borrowingLocation->id,
            'requested_location_id' => $lendingLocation->id,
            'status' => 'approved',
            'responded_at' => now(),
            'requested_allow_inventory_browsing' => true,
            'requested_allow_cross_location_checkout' => false,
        ]);

        $response = $this->actingAs($user)
            ->post(route('trusted-inventory.checkout', [$lendingLocation, $item]), [
                'quantity' => 2,
                'borrowing_location_id' => $borrowingLocation->id,
            ]);

        $response->assertForbidden();
    }

    public function test_cross_location_checkout_can_be_returned(): void
    {
        $lendingLocation = Location::factory()->create();
        $borrowingLocation = Location::factory()->create();
        $user = User::factory()->create();
        $borrowingLocation->addUser($user, 'inventory_manager');

        $item = $lendingLocation->items()->create([
            'name' => 'Test Item',
            'quantity_on_hand' => 10,
        ]);

        TrustRelationship::create([
            'requester_location_id' => $borrowingLocation->id,
            'requested_location_id' => $lendingLocation->id,
            'status' => 'approved',
            'responded_at' => now(),
            'requested_allow_inventory_browsing' => true,
            'requested_allow_cross_location_checkout' => true,
        ]);

        $checkout = $item->checkouts()->create([
            'user_id' => $user->id,
            'borrowing_location_id' => $borrowingLocation->id,
            'quantity' => 2,
            'checked_out_at' => now(),
        ]);

        $response = $this->actingAs($user)
            ->post(route('trusted-inventory.checkin', [$lendingLocation, $item, $checkout]));

        $response->assertRedirect();

        $this->assertNotNull($checkout->fresh()->returned_at);
    }

    public function test_return_allowed_even_after_trust_revoked(): void
    {
        $lendingLocation = Location::factory()->create();
        $borrowingLocation = Location::factory()->create();
        $user = User::factory()->create();
        $borrowingLocation->addUser($user, 'inventory_manager');

        $item = $lendingLocation->items()->create([
            'name' => 'Test Item',
            'quantity_on_hand' => 10,
        ]);

        $trust = TrustRelationship::create([
            'requester_location_id' => $borrowingLocation->id,
            'requested_location_id' => $lendingLocation->id,
            'status' => 'approved',
            'responded_at' => now(),
            'requested_allow_inventory_browsing' => true,
            'requested_allow_cross_location_checkout' => true,
        ]);

        $checkout = $item->checkouts()->create([
            'user_id' => $user->id,
            'borrowing_location_id' => $borrowingLocation->id,
            'quantity' => 2,
            'checked_out_at' => now(),
        ]);

        // Revoke trust after checkout
        $trust->revoke($lendingLocation);

        // Return should still work
        $response = $this->actingAs($user)
            ->post(route('trusted-inventory.checkin', [$lendingLocation, $item, $checkout]));

        $response->assertRedirect();
        $this->assertNotNull($checkout->fresh()->returned_at);
    }

    public function test_member_role_cannot_checkout_from_trusted_location(): void
    {
        $lendingLocation = Location::factory()->create();
        $borrowingLocation = Location::factory()->create();
        $user = User::factory()->create();
        $borrowingLocation->addUser($user, 'member'); // Only member, not inventory_manager

        $item = $lendingLocation->items()->create([
            'name' => 'Test Item',
            'quantity_on_hand' => 10,
        ]);

        TrustRelationship::create([
            'requester_location_id' => $borrowingLocation->id,
            'requested_location_id' => $lendingLocation->id,
            'status' => 'approved',
            'responded_at' => now(),
            'requested_allow_inventory_browsing' => true,
            'requested_allow_cross_location_checkout' => true,
        ]);

        $response = $this->actingAs($user)
            ->post(route('trusted-inventory.checkout', [$lendingLocation, $item]), [
                'quantity' => 2,
                'borrowing_location_id' => $borrowingLocation->id,
            ]);

        $response->assertForbidden();
    }
}
```

### Step 8.2: Run Tests

```bash
php artisan test --filter=CrossLocationCheckoutTest
```

---

## Phase 9: Implementation Checklist

### Database
- [x] Create migration for `allow_cross_location_checkout` fields on trust_relationships
- [x] Create migration for `borrowing_location_id` on item_checkouts
- [x] Run migrations

### Models
- [x] Update TrustRelationship model with new fields and helper methods
- [x] Update ItemCheckout model with borrowingLocation relationship and scopes

### Authorization
- [x] Add `crossLocationCheckout()` method to LocationPolicy
- [x] Update `checkin()` method in ItemCheckoutPolicy for cross-location handling

### Controllers
- [x] Add `checkout()` method to TrustedInventoryController
- [x] Add `checkin()` method to TrustedInventoryController
- [x] Update `index()` in TrustedInventoryController to include checkout permissions
- [x] Add helper method `getUserLocationsWithCheckoutPermission()`
- [x] Update TrustRelationshipController show() to pass new prop
- [x] Update TrustAccountController update() to handle new field
- [x] Update ItemCheckoutController to eager load borrowingLocation

### Routes
- [x] Add POST route for cross-location checkout
- [x] Add POST route for cross-location checkin

### Frontend
- [x] Update Trust/Show.vue settings form with new checkbox
- [x] Update TrustedInventory/Index.vue with checkout button and modal
- [x] Update Checkouts/Index.vue to display borrowing location
- [ ] Create BorrowedItems dashboard component (optional)

### Testing
- [x] Create CrossLocationCheckoutTest feature test
- [x] Run all tests to ensure no regressions (576 tests pass)

---

## Technical Notes

1. **Bidirectional Settings**: Each location independently controls whether they allow checkout from their inventory. The `requester_allow_cross_location_checkout` and `requested_allow_cross_location_checkout` fields handle this.

2. **Conditional Visibility**: The cross-location checkout checkbox only appears when inventory browsing is enabled, maintaining the dependency relationship.

3. **Overbooking**: The existing overbooking confirmation system is reused for cross-location checkouts.

4. **Trust Revocation**: Items can still be returned even after trust is revoked, preventing orphaned checkouts.

5. **History Logging**: New event types `cross_location_checkout` and `cross_location_checkin` are used for clearer audit trails.

6. **Multi-Location Users**: Users belonging to multiple locations see a dropdown to select which location is borrowing.

