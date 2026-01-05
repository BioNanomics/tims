# Browse Inventory Permission - Implementation Plan

## Overview

This feature enables locations to grant trusted partners read-only access to browse their inventory. The permission is configurable independently for each direction of a trust relationship.

## Architecture Summary

### Existing Patterns to Follow
- **Authorization**: Uses Laravel's Gate system with `LocationPolicy` (e.g., `manageTrustRelationshipSettings`)
- **Navigation**: `LocationNavigationDropdown.vue` and `ResponsiveLocationNavigation.vue` share data from `HandleInertiaRequests` middleware
- **Trust Relationship Settings**: Handled via `TrustAccountController::update()` with per-direction fields (e.g., `requester_*` / `requested_*`)
- **Items Display**: `ItemController::index()` and `Pages/Locations/Items/Index.vue`

---

## Phase 1: Database Changes

### 1.1 Create Migration

**File**: `database/migrations/YYYY_MM_DD_HHMMSS_add_allow_inventory_browsing_to_trust_relationships_table.php`

```php
Schema::table('trust_relationships', function (Blueprint $table) {
    // Each location can independently grant inventory browsing to their partner
    $table->boolean('requester_allow_inventory_browsing')
        ->default(false)
        ->after('requested_auto_approve_incoming')
        ->comment('Whether requester allows requested to browse their inventory');

    $table->boolean('requested_allow_inventory_browsing')
        ->default(false)
        ->after('requester_allow_inventory_browsing')
        ->comment('Whether requested allows requester to browse their inventory');
});
```

**Note**: Like other trust settings, each direction is independent:
- `requester_allow_inventory_browsing`: Requester location grants inventory access TO the requested location
- `requested_allow_inventory_browsing`: Requested location grants inventory access TO the requester location

### 1.2 Update TrustRelationship Model

**File**: `app/Models/TrustRelationship.php`

Add to `$fillable`:
```php
'requester_allow_inventory_browsing',
'requested_allow_inventory_browsing',
```

Add to `casts()`:
```php
'requester_allow_inventory_browsing' => 'boolean',
'requested_allow_inventory_browsing' => 'boolean',
```

Add helper method:
```php
/**
 * Check if a location has granted inventory browsing to their partner.
 */
public function allowsInventoryBrowsingBy(int $viewerLocationId): bool
{
    if ($viewerLocationId === $this->requester_location_id) {
        // Viewer is the requester, check if requested has granted access
        return $this->requested_allow_inventory_browsing;
    } elseif ($viewerLocationId === $this->requested_location_id) {
        // Viewer is the requested, check if requester has granted access
        return $this->requester_allow_inventory_browsing;
    }
    return false;
}

/**
 * Get the value of allow_inventory_browsing for a specific location (grantor's setting).
 */
public function getAllowInventoryBrowsingForLocation(int $locationId): bool
{
    if ($locationId === $this->requester_location_id) {
        return $this->requester_allow_inventory_browsing;
    } elseif ($locationId === $this->requested_location_id) {
        return $this->requested_allow_inventory_browsing;
    }
    return false;
}
```

---

## Phase 2: Backend Controller Updates

### 2.1 Update TrustAccountController::update()

**File**: `app/Http/Controllers/TrustAccountController.php`

Update validation rules:
```php
$validated = $request->validate([
    'emergency_override' => 'sometimes|boolean',
    'notes' => 'sometimes|nullable|string|max:1000',
    'charge_setting' => 'sometimes|in:always,ask,never',
    'allow_inventory_browsing' => 'sometimes|boolean',  // NEW
]);
```

Update the update logic (similar to charge_setting):
```php
if (isset($validated['allow_inventory_browsing'])) {
    if ($trustRelationship->requester_location_id === $location->id) {
        $updateData['requester_allow_inventory_browsing'] = $validated['allow_inventory_browsing'];
    } else {
        $updateData['requested_allow_inventory_browsing'] = $validated['allow_inventory_browsing'];
    }
}
```

### 2.2 Update TrustRelationshipController::show()

**File**: `app/Http/Controllers/TrustRelationshipController.php`

Pass the setting to the view:
```php
// Get the allow_inventory_browsing setting for this location (what they grant to partner)
$allowInventoryBrowsing = $trustRelationship->getAllowInventoryBrowsingForLocation($location->id);
```

Add to response:
```php
'allowInventoryBrowsing' => $allowInventoryBrowsing,
```

---

## Phase 3: New Browse Inventory Controller

### 3.1 Create TrustedInventoryController

**File**: `app/Http/Controllers/TrustedInventoryController.php`

```php
<?php

namespace App\Http\Controllers;

use App\Models\Location;
use App\Models\TrustRelationship;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;

class TrustedInventoryController extends Controller
{
    /**
     * Display the inventory of a trusted location (read-only).
     */
    public function index(Request $request, Location $trustedLocation): Response
    {
        Gate::authorize('browseInventory', $trustedLocation);

        // Reuse ItemController index query logic but for read-only display
        // ... (similar to ItemController::index but simplified)

        return Inertia::render('TrustedInventory/Index', [
            'trustedLocation' => $trustedLocation,
            'items' => $items,
            'filters' => $request->only(['search', 'category_ids', ...]),
            'categories' => $categories,
            // NO canManageInventory - read-only by design
        ]);
    }
}
```

---

## Phase 4: Authorization Gate

### 4.1 Add Gate to LocationPolicy

**File**: `app/Policies/LocationPolicy.php`

```php
/**
 * Determine whether the user can browse a location's inventory via trust relationship.
 * User must:
 * 1. Belong to a location that has an active trust relationship with the target location
 * 2. The target location must have granted `allow_inventory_browsing` to the user's location
 * 3. User must have at least inventory_manager role at their location
 */
public function browseInventory(User $user, Location $targetLocation): bool
{
    // Global admins can browse any inventory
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

    // Check for an active trust relationship where target has granted browsing
    return TrustRelationship::where('status', 'approved')
        ->whereNull('revoked_at')
        ->where(function ($query) use ($userLocations, $targetLocation) {
            // User's location is the requester, target is the requested
            $query->where(function ($q) use ($userLocations, $targetLocation) {
                $q->whereIn('requester_location_id', $userLocations)
                  ->where('requested_location_id', $targetLocation->id)
                  ->where('requested_allow_inventory_browsing', true);
            })
            // OR User's location is the requested, target is the requester
            ->orWhere(function ($q) use ($userLocations, $targetLocation) {
                $q->where('requester_location_id', $targetLocation->id)
                  ->whereIn('requested_location_id', $userLocations)
                  ->where('requester_allow_inventory_browsing', true);
            });
        })
        ->exists();
}
```

---

## Phase 5: Routes

### 5.1 Add Routes

**File**: `routes/web.php`

```php
// Trusted inventory browsing routes
Route::get('/trusted-inventory/{trustedLocation}', [TrustedInventoryController::class, 'index'])
    ->name('trusted-inventory.index');
```

---

## Phase 6: Frontend - Trust Settings Form

### 6.1 Update Trust/Show.vue

**File**: `resources/js/Pages/Locations/Trust/Show.vue`

#### Update Props Interface:
```typescript
const props = defineProps<{
    // ... existing props
    allowInventoryBrowsing: boolean;  // NEW
}>();
```

#### Update settingsForm:
```typescript
const settingsForm = useForm({
    charge_setting: props.chargeSetting,
    emergency_override: props.trustRelationship.emergency_override || false,
    notes: props.trustRelationship.notes || '',
    allow_inventory_browsing: props.allowInventoryBrowsing,  // NEW
});
```

#### Add Toggle in Settings Form (after Notes field):
```vue
<div class="flex items-center gap-3">
    <input
        id="allow_inventory_browsing"
        v-model="settingsForm.allow_inventory_browsing"
        type="checkbox"
        class="h-4 w-4 rounded border-gray-300 text-indigo-600 focus:ring-indigo-500"
    />
    <div>
        <InputLabel for="allow_inventory_browsing" value="Allow Inventory Browsing" />
        <p class="text-sm text-gray-500">
            Allow {{ partnerLocation.name }} to browse your inventory (read-only access)
        </p>
    </div>
</div>
```

#### Display in Read-only View:
```vue
<div>
    <dt class="text-sm font-medium text-gray-500">Inventory Browsing</dt>
    <dd class="mt-1 text-sm text-gray-900">
        {{ allowInventoryBrowsing ? 'Partner can browse your inventory' : 'Partner cannot browse your inventory' }}
    </dd>
</div>
```

---

## Phase 7: Navigation Integration

### 7.1 Update HandleInertiaRequests Middleware

**File**: `app/Http/Middleware/HandleInertiaRequests.php`

Add new shared prop for trusted locations that grant inventory browsing:

```php
'trustedLocationsForBrowsing' => fn () => $this->getTrustedLocationsForBrowsing($request),
```

Add new method:
```php
/**
 * Get trusted locations that have granted inventory browsing to the current user's locations.
 */
private function getTrustedLocationsForBrowsing(Request $request): array
{
    $user = $request->user();
    if (!$user) {
        return [];
    }

    // Get locations where user is at least inventory_manager
    $userLocationIds = $user->locations()
        ->wherePivotIn('role', ['owner', 'co_owner', 'admin', 'inventory_manager'])
        ->pluck('locations.id');

    if ($userLocationIds->isEmpty()) {
        return [];
    }

    // Find all approved, non-revoked trust relationships where the partner has granted browsing
    $trustedLocations = collect();

    // User's locations as requester (look for requested_allow_inventory_browsing = true)
    $asRequester = TrustRelationship::where('status', 'approved')
        ->whereNull('revoked_at')
        ->whereIn('requester_location_id', $userLocationIds)
        ->where('requested_allow_inventory_browsing', true)
        ->with('requestedLocation:id,name')
        ->get()
        ->map(fn ($rel) => [
            'id' => $rel->requestedLocation->id,
            'name' => $rel->requestedLocation->name,
        ]);

    // User's locations as requested (look for requester_allow_inventory_browsing = true)
    $asRequested = TrustRelationship::where('status', 'approved')
        ->whereNull('revoked_at')
        ->whereIn('requested_location_id', $userLocationIds)
        ->where('requester_allow_inventory_browsing', true)
        ->with('requesterLocation:id,name')
        ->get()
        ->map(fn ($rel) => [
            'id' => $rel->requesterLocation->id,
            'name' => $rel->requesterLocation->name,
        ]);

    return $asRequester->concat($asRequested)
        ->unique('id')
        ->sortBy('name')
        ->values()
        ->toArray();
}
```

### 7.2 Update LocationNavigationDropdown.vue

**File**: `resources/js/Components/LocationNavigationDropdown.vue`

Add access to the shared prop:
```typescript
interface TrustedLocationForBrowsing {
    id: number;
    name: string;
}

const trustedLocationsForBrowsing = computed<TrustedLocationForBrowsing[]>(() => {
    return (page.props.trustedLocationsForBrowsing as TrustedLocationForBrowsing[]) || [];
});
```

Add new section in the dropdown (after locations list, before "View All Locations"):
```vue
<!-- Trusted Locations for Inventory Browsing -->
<div v-if="trustedLocationsForBrowsing.length > 0" class="border-t border-gray-100 mt-1 pt-1">
    <div class="px-4 py-2 text-xs font-semibold text-gray-400 uppercase tracking-wider">
        Browse Partner Inventory
    </div>
    <Link
        v-for="loc in trustedLocationsForBrowsing"
        :key="`browse-${loc.id}`"
        :href="route('trusted-inventory.index', loc.id)"
        @click="closeDropdown"
        class="flex items-center px-4 py-2 text-sm text-gray-600 hover:bg-gray-100 hover:text-gray-900"
    >
        <svg class="h-4 w-4 mr-2 text-gray-400" fill="none" stroke="currentColor" viewBox="0 0 24 24">
            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2"
                  d="M15 12a3 3 0 11-6 0 3 3 0 016 0z" />
            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2"
                  d="M2.458 12C3.732 7.943 7.523 5 12 5c4.478 0 8.268 2.943 9.542 7-1.274 4.057-5.064 7-9.542 7-4.477 0-8.268-2.943-9.542-7z" />
        </svg>
        <span class="truncate">Browse {{ loc.name }}</span>
    </Link>
</div>
```

### 7.3 Update ResponsiveLocationNavigation.vue

**File**: `resources/js/Components/ResponsiveLocationNavigation.vue`

Apply similar changes as above for mobile navigation.

---

## Phase 8: Trusted Inventory Page

### 8.1 Create TrustedInventory/Index.vue

**File**: `resources/js/Pages/TrustedInventory/Index.vue`

Create a simplified, read-only version of the Items/Index.vue:

Key differences from Items/Index.vue:
1. **No "Add Item" / "Import" buttons** - Remove all create functionality
2. **No row click navigation** - Items are not clickable to go to detail page
3. **No edit/delete actions** - Remove all action buttons
4. **Display only essential info**: name, SKU, quantity, categories, type (consumable/durable)
5. **Keep search and filtering** - For easy browsing

```vue
<script setup lang="ts">
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import { Head, Link, router } from '@inertiajs/vue3';
import CategoryTreeSelect from '@/Components/CategoryTreeSelect.vue';
import { ref, watch, computed } from 'vue';

// Props - similar to Items/Index but without canManageInventory
const props = defineProps<{
    trustedLocation: { id: number; name: string };
    items: PaginatedItems;
    filters: { search?: string; category_ids?: number[]; /* ... */ };
    categories: Category[];
    vendors: Vendor[];
    totalCount: number;
    filteredCount: number;
}>();

// Filter state (reuse from Items/Index)
// ...

// NO navigateToItem function - items not clickable
</script>

<template>
    <Head :title="`Browse Inventory - ${trustedLocation.name}`" />

    <AuthenticatedLayout>
        <template #header>
            <div class="flex items-center gap-4">
                <Link href="/" class="text-gray-500 hover:text-gray-700">
                    <svg class="h-5 w-5" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M15 19l-7-7 7-7" />
                    </svg>
                </Link>
                <h2 class="text-xl font-semibold leading-tight text-gray-800">
                    Browse Inventory - {{ trustedLocation.name }}
                </h2>
            </div>
        </template>

        <!-- Read-only notice banner -->
        <div class="bg-blue-50 border-l-4 border-blue-400 p-4 mb-4">
            <div class="flex">
                <svg class="h-5 w-5 text-blue-400" fill="currentColor" viewBox="0 0 20 20">
                    <path fill-rule="evenodd" d="M18 10a8 8 0 11-16 0 8 8 0 0116 0zm-7-4a1 1 0 11-2 0 1 1 0 012 0zM9 9a1 1 0 000 2v3a1 1 0 001 1h1a1 1 0 100-2v-3a1 1 0 00-1-1H9z" clip-rule="evenodd" />
                </svg>
                <p class="ml-3 text-sm text-blue-700">
                    You are browsing {{ trustedLocation.name }}'s inventory. This is a read-only view.
                </p>
            </div>
        </div>

        <!-- Filters (reuse from Items/Index) -->
        <!-- ... -->

        <!-- Items table/list (read-only, no click handlers) -->
        <!-- Remove: @click="navigateToItem(item)" -->
        <!-- Remove: cursor-pointer class -->
        <!-- Remove: hover states that suggest clickability -->
        <!-- ... -->
    </AuthenticatedLayout>
</template>
```

---

## Phase 9: Testing

### 9.1 Feature Tests

**File**: `tests/Feature/TrustedInventoryBrowsingTest.php`

```php
// Test cases:
1. testUserCanBrowseInventoryOfTrustedLocationWithPermission()
2. testUserCannotBrowseInventoryOfTrustedLocationWithoutPermission()
3. testUserCannotBrowseInventoryOfNonTrustedLocation()
4. testUserCannotBrowseInventoryWithRevokedTrustRelationship()
5. testUserWithMemberRoleCannotBrowseTrustedInventory()
6. testUserWithInventoryManagerRoleCanBrowseTrustedInventory()
7. testAllowInventoryBrowsingSettingCanBeUpdated()
8. testNavigationShowsTrustedLocationsForBrowsing()
9. testTrustedInventoryPageIsReadOnly()
```

### 9.2 Playwright E2E Tests

**File**: `tests/playwright/trusted-inventory-browsing.spec.ts`

```typescript
// Test scenarios:
1. Toggle allow_inventory_browsing in trust settings
2. Verify navigation shows/hides browse links based on permission
3. Browse trusted inventory page displays correctly
4. Verify read-only (no edit buttons, items not clickable)
5. Search and filter functionality works
```

---

## Implementation Order

1. **Database migration** - Foundation for all other changes
2. **Model updates** - Add fillable, casts, helper methods
3. **TrustAccountController update** - Handle the new setting
4. **LocationPolicy gate** - Authorization logic
5. **TrustRelationshipController update** - Pass setting to view
6. **Trust/Show.vue update** - UI for toggling the setting
7. **TrustedInventoryController** - New controller for browse page
8. **Routes** - Add new route
9. **HandleInertiaRequests update** - Provide navigation data
10. **Navigation components update** - Show browse links
11. **TrustedInventory/Index.vue** - New read-only browse page
12. **Tests** - Feature and E2E tests

---

## Security Considerations

1. **Authorization is enforced at controller level** via `Gate::authorize('browseInventory', $trustedLocation)`
2. **Active trust relationship is verified** - status must be 'approved' and revoked_at must be null
3. **Role requirement** - User must have inventory_manager or higher role at their location
4. **Read-only by design** - The browse page provides no mutation capabilities
5. **No item detail pages** - Items cannot be clicked through to detail views
6. **Explicit opt-in** - Permission defaults to false; locations must explicitly grant access

---

## Files to Create/Modify

### New Files
| File | Description |
|------|-------------|
| `database/migrations/*_add_allow_inventory_browsing_to_trust_relationships_table.php` | Add new columns |
| `app/Http/Controllers/TrustedInventoryController.php` | Browse inventory controller |
| `resources/js/Pages/TrustedInventory/Index.vue` | Read-only browse page |
| `tests/Feature/TrustedInventoryBrowsingTest.php` | Feature tests |
| `tests/playwright/trusted-inventory-browsing.spec.ts` | E2E tests |

### Modified Files
| File | Changes |
|------|---------|
| `app/Models/TrustRelationship.php` | Add fillable, casts, helper methods |
| `app/Http/Controllers/TrustAccountController.php` | Handle new setting in update() |
| `app/Http/Controllers/TrustRelationshipController.php` | Pass setting to show() view |
| `app/Policies/LocationPolicy.php` | Add browseInventory gate |
| `app/Http/Middleware/HandleInertiaRequests.php` | Add shared prop for browsable locations |
| `resources/js/Pages/Locations/Trust/Show.vue` | Add toggle for setting |
| `resources/js/Components/LocationNavigationDropdown.vue` | Add browse links |
| `resources/js/Components/ResponsiveLocationNavigation.vue` | Add browse links (mobile) |
| `routes/web.php` | Add new route |

---

## Estimated Effort

| Phase | Estimated Time |
|-------|----------------|
| Phase 1: Database | 30 min |
| Phase 2: Backend Controllers | 1 hr |
| Phase 3: New Controller | 2 hr |
| Phase 4: Authorization | 30 min |
| Phase 5: Routes | 15 min |
| Phase 6: Trust Settings UI | 1 hr |
| Phase 7: Navigation | 1.5 hr |
| Phase 8: Browse Page | 3 hr |
| Phase 9: Testing | 2 hr |
| **Total** | **~12 hours** |

