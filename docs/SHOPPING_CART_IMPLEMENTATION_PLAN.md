# Shopping Cart Feature - Implementation Plan

## Overview
Add a shopping cart feature to the Trusted Inventory browsing page that allows users to add multiple items to a cart and initiate a single multi-item transfer.

## Architecture

### Data Flow
1. **User browses** Trusted Inventory → Adds items to cart
2. **Cart stored** in localStorage (keyed by `trustedLocation.id`)
3. **User clicks cart** → Navigate to Transfer Create page with cart data
4. **Transfer Create** page pre-populates from cart
5. **After successful transfer** → Clear cart from localStorage

### Cart Data Structure
```typescript
interface CartItem {
    item_id: number;
    quantity: number;
}

// localStorage key: `cart_${trustedLocationId}`
// localStorage value: JSON.stringify(CartItem[])
```

---

## Implementation Steps

### Phase 1: Cart State Management (TrustedInventory/Index.vue)

#### 1.1 Add Cart State & localStorage Integration
**Location:** `resources/js/Pages/TrustedInventory/Index.vue` (script section)

```typescript
// Add after existing refs (around line 185)
const cart = ref<CartItem[]>([]);
const showCartModal = ref(false);
const cartItemToAdd = ref<{ itemId: number; quantity: number } | null>(null);

// Cart localStorage key
const cartStorageKey = computed(() => `cart_${props.trustedLocation.id}`);

// Load cart from localStorage on mount
onMounted(() => {
    loadCartFromStorage();
    // ... existing onMounted code
});

// Cart management functions
const loadCartFromStorage = () => {
    try {
        const stored = localStorage.getItem(cartStorageKey.value);
        if (stored) {
            cart.value = JSON.parse(stored);
        }
    } catch (error) {
        console.error('Failed to load cart:', error);
        cart.value = [];
    }
};

const saveCartToStorage = () => {
    try {
        localStorage.setItem(cartStorageKey.value, JSON.stringify(cart.value));
    } catch (error) {
        console.error('Failed to save cart:', error);
    }
};

const addToCart = (itemId: number, quantity: number = 1) => {
    const existingItem = cart.value.find(item => item.item_id === itemId);
    if (existingItem) {
        existingItem.quantity += quantity;
    } else {
        cart.value.push({ item_id: itemId, quantity });
    }
    saveCartToStorage();
    // Show toast notification (we'll add this component)
};

const removeFromCart = (itemId: number) => {
    cart.value = cart.value.filter(item => item.item_id !== itemId);
    saveCartToStorage();
};

const updateCartItemQuantity = (itemId: number, quantity: number) => {
    const item = cart.value.find(item => item.item_id === itemId);
    if (item) {
        item.quantity = Math.max(1, quantity);
        saveCartToStorage();
    }
};

const clearCart = () => {
    cart.value = [];
    localStorage.removeItem(cartStorageKey.value);
};

const cartItemCount = computed(() => {
    return cart.value.reduce((sum, item) => sum + item.quantity, 0);
});

const getCartItemForItem = (itemId: number) => {
    return cart.value.find(item => item.item_id === itemId);
};

const navigateToTransferWithCart = () => {
    if (!props.canInitiateTransfer || !props.currentUserLocations?.length) {
        return;
    }
    const userLocation = props.currentUserLocations[0];
    const cartData = encodeURIComponent(JSON.stringify(cart.value));
    
    window.location.href = route('locations.transfers.create', userLocation.id) +
        `?direction=incoming&other_location_id=${props.trustedLocation.id}&cart_items=${cartData}`;
};
```

#### 1.2 Add Cart UI Components
**Location:** `resources/js/Pages/TrustedInventory/Index.vue` (template section)

**Cart Icon in Header** (add after line 690):
```vue
<!-- Cart Icon (if user can initiate transfers) -->
<button
    v-if="canInitiateTransfer && currentUserLocations?.length"
    @click="showCartModal = true"
    class="relative inline-flex items-center px-3 py-2 min-h-[44px] min-w-[44px] border border-gray-300 rounded-md text-sm font-medium text-gray-700 bg-white hover:bg-gray-50 active:bg-gray-100"
    title="View cart"
>
    <svg class="h-5 w-5" fill="none" stroke="currentColor" viewBox="0 0 24 24">
        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M3 3h2l.4 2M7 13h10l4-8H5.4M7 13L5.4 5M7 13l-2.293 2.293c-.63.63-.184 1.707.707 1.707H17m0 0a2 2 0 100 4 2 2 0 000-4zm-8 2a2 2 0 11-4 0 2 2 0 014 0z" />
    </svg>
    <span
        v-if="cartItemCount > 0"
        class="absolute -top-1 -right-1 inline-flex items-center justify-center px-2 py-1 text-xs font-bold leading-none text-white bg-red-600 rounded-full min-w-[20px]"
    >
        {{ cartItemCount }}
    </span>
</button>
```

**Add to Cart Buttons** (in item rows/cards):
- Desktop table: Add column with "+" button
- Mobile cards: Add "+" button in action area

**Cart Modal** (add before closing template tag):
```vue
<!-- Cart Modal -->
<Modal :show="showCartModal" @close="showCartModal = false" max-width="lg">
    <div class="p-6">
        <h3 class="text-lg font-medium text-gray-900 mb-4">Shopping Cart</h3>
        
        <!-- Empty cart state -->
        <div v-if="cart.length === 0" class="text-center py-8">
            <svg class="mx-auto h-12 w-12 text-gray-400" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M3 3h2l.4 2M7 13h10l4-8H5.4M7 13L5.4 5M7 13l-2.293 2.293c-.63.63-.184 1.707.707 1.707H17m0 0a2 2 0 100 4 2 2 0 000-4zm-8 2a2 2 0 11-4 0 2 2 0 014 0z" />
            </svg>
            <p class="mt-2 text-sm text-gray-500">Your cart is empty</p>
        </div>
        
        <!-- Cart items list -->
        <div v-else class="space-y-3 max-h-96 overflow-y-auto">
            <!-- Cart item rows here -->
        </div>
        
        <!-- Cart actions -->
        <div v-if="cart.length > 0" class="mt-6 flex flex-col sm:flex-row gap-3">
            <SecondaryButton @click="clearCart" class="flex-1">
                Clear Cart
            </SecondaryButton>
            <PrimaryButton @click="navigateToTransferWithCart" class="flex-1">
                Initiate Transfer ({{ cartItemCount }} items)
            </PrimaryButton>
        </div>
    </div>
</Modal>
```

---

### Phase 2: Transfer Create Page Integration

#### 2.1 Detect and Parse Cart Query Parameter
**Location:** `resources/js/Pages/Locations/Transfers/Create.vue`

Add after existing props (around line 82):
```typescript
preselectedCartItems?: string | null;
```

Add cart parsing logic (around line 140):
```typescript
// Parse cart items from query parameter
const parseCartItems = (): SelectedItem[] => {
    if (!props.preselectedCartItems) return [];
    
    try {
        const cartData = JSON.parse(decodeURIComponent(props.preselectedCartItems));
        return cartData.map((cartItem: { item_id: number; quantity: number }) => {
            const item = availableItems.value.find(i => i.id === cartItem.item_id);
            if (!item) return null;
            
            return {
                item_id: item.id,
                quantity: Math.min(cartItem.quantity, item.available_quantity ?? item.quantity_on_hand),
                item: item,
                transfer_type: item.consumable === false ? 'loan' : 'permanent',
                expected_return_at: '',
            };
        }).filter(Boolean);
    } catch (error) {
        console.error('Failed to parse cart items:', error);
        return [];
    }
};

// Apply cart items after items are loaded
watch(availableItems, (items) => {
    if (items.length > 0 && props.preselectedCartItems && selectedItems.value.length === 0) {
        selectedItems.value = parseCartItems();
    }
}, { immediate: true });
```

#### 2.2 Clear Cart After Successful Transfer
Add to the `submitForm` success handler:
```typescript
form.post(route('locations.transfers.store', props.location.id), {
    onSuccess: () => {
        console.log('Form submitted successfully');
        // Clear cart from localStorage
        if (props.preselectedCartItems && props.preselectedOtherLocationId) {
            const cartKey = `cart_${props.preselectedOtherLocationId}`;
            localStorage.removeItem(cartKey);
        }
    },
});
```

---

### Phase 3: Backend Controller Updates

#### 3.1 Add Cart Items Parameter to TransferController
**Location:** `app/Http/Controllers/TransferController.php`

Update the `create` method to accept and pass cart_items:
```php
public function create(Request $request, Location $location)
{
    // ... existing code ...

    return Inertia::render('Locations/Transfers/Create', [
        'location' => $location,
        'items' => $items,
        'trustedPartnersForTransfer' => $trustedPartnersForTransfer,
        'eligibleLocations' => $eligibleLocations,
        'preselectedItemId' => $request->query('item_id'),
        'preselectedDirection' => $request->query('direction'),
        'preselectedOtherLocationId' => $request->query('other_location_id'),
        'preselectedSourceItemId' => $request->query('source_item_id'),
        'preselectedSourceLocation' => $preselectedSourceLocation,
        'preselectedCartItems' => $request->query('cart_items'), // NEW
    ]);
}
```

---

### Phase 4: UI/UX Enhancements

#### 4.1 Toast Notification Component
**Create:** `resources/js/Components/Toast.vue`

```vue
<script setup lang="ts">
import { ref, watch } from 'vue';

const props = defineProps<{
    show: boolean;
    message: string;
    type?: 'success' | 'error' | 'info';
}>();

const emit = defineEmits(['close']);

const visible = ref(props.show);

watch(() => props.show, (newVal) => {
    visible.value = newVal;
    if (newVal) {
        setTimeout(() => {
            emit('close');
        }, 3000);
    }
});
</script>

<template>
    <Transition
        enter-active-class="transition ease-out duration-300"
        enter-from-class="translate-y-2 opacity-0"
        enter-to-class="translate-y-0 opacity-100"
        leave-active-class="transition ease-in duration-200"
        leave-from-class="translate-y-0 opacity-100"
        leave-to-class="translate-y-2 opacity-0"
    >
        <div
            v-if="visible"
            class="fixed bottom-4 right-4 z-50 max-w-sm w-full bg-white shadow-lg rounded-lg pointer-events-auto ring-1 ring-black ring-opacity-5"
        >
            <div class="p-4">
                <div class="flex items-start">
                    <div class="flex-shrink-0">
                        <svg v-if="type === 'success'" class="h-6 w-6 text-green-400" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 12l2 2 4-4m6 2a9 9 0 11-18 0 9 9 0 0118 0z" />
                        </svg>
                        <svg v-else-if="type === 'error'" class="h-6 w-6 text-red-400" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M10 14l2-2m0 0l2-2m-2 2l-2-2m2 2l2 2m7-2a9 9 0 11-18 0 9 9 0 0118 0z" />
                        </svg>
                        <svg v-else class="h-6 w-6 text-blue-400" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M13 16h-1v-4h-1m1-4h.01M21 12a9 9 0 11-18 0 9 9 0 0118 0z" />
                        </svg>
                    </div>
                    <div class="ml-3 w-0 flex-1">
                        <p class="text-sm font-medium text-gray-900">{{ message }}</p>
                    </div>
                    <div class="ml-4 flex flex-shrink-0">
                        <button
                            @click="emit('close')"
                            class="inline-flex rounded-md bg-white text-gray-400 hover:text-gray-500 focus:outline-none focus:ring-2 focus:ring-indigo-500 focus:ring-offset-2"
                        >
                            <span class="sr-only">Close</span>
                            <svg class="h-5 w-5" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M6 18L18 6M6 6l12 12" />
                            </svg>
                        </button>
                    </div>
                </div>
            </div>
        </div>
    </Transition>
</template>
```

#### 4.2 Add Toast to TrustedInventory/Index.vue
```typescript
// Add state
const showToast = ref(false);
const toastMessage = ref('');
const toastType = ref<'success' | 'error' | 'info'>('success');

// Update addToCart function
const addToCart = (itemId: number, quantity: number = 1) => {
    const item = props.items.data.find(i => i.id === itemId);
    const existingItem = cart.value.find(item => item.item_id === itemId);

    if (existingItem) {
        existingItem.quantity += quantity;
        toastMessage.value = `Updated ${item?.name || 'item'} quantity in cart`;
    } else {
        cart.value.push({ item_id: itemId, quantity });
        toastMessage.value = `Added ${item?.name || 'item'} to cart`;
    }

    saveCartToStorage();
    toastType.value = 'success';
    showToast.value = true;
};
```

---

### Phase 5: Mobile Optimization

#### 5.1 Responsive Cart Button Placement
- **Desktop:** Cart icon in header next to badges
- **Mobile:** Fixed bottom-right floating action button (FAB)

```vue
<!-- Mobile FAB Cart Button -->
<button
    v-if="canInitiateTransfer && currentUserLocations?.length"
    @click="showCartModal = true"
    class="md:hidden fixed bottom-4 right-4 z-40 inline-flex items-center justify-center w-14 h-14 rounded-full bg-indigo-600 text-white shadow-lg hover:bg-indigo-700 active:bg-indigo-800"
    title="View cart"
>
    <svg class="h-6 w-6" fill="none" stroke="currentColor" viewBox="0 0 24 24">
        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M3 3h2l.4 2M7 13h10l4-8H5.4M7 13L5.4 5M7 13l-2.293 2.293c-.63.63-.184 1.707.707 1.707H17m0 0a2 2 0 100 4 2 2 0 000-4zm-8 2a2 2 0 11-4 0 2 2 0 014 0z" />
    </svg>
    <span
        v-if="cartItemCount > 0"
        class="absolute -top-1 -right-1 inline-flex items-center justify-center px-2 py-1 text-xs font-bold leading-none text-white bg-red-600 rounded-full min-w-[20px]"
    >
        {{ cartItemCount }}
    </span>
</button>
```

#### 5.2 Touch-Friendly Add to Cart Buttons
All "Add to Cart" buttons must meet 44x44px minimum:
```vue
<button
    @click="addToCart(item.id, 1)"
    :disabled="item.available_quantity === 0"
    class="inline-flex items-center justify-center min-h-[44px] min-w-[44px] p-2 text-indigo-600 hover:text-indigo-800 disabled:opacity-50 disabled:cursor-not-allowed"
    title="Add to cart"
>
    <svg class="h-5 w-5" fill="none" stroke="currentColor" viewBox="0 0 24 24">
        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 4v16m8-8H4" />
    </svg>
</button>
```

---

### Phase 6: Testing Checklist

#### 6.1 Functional Testing
- [ ] Cart persists across page refreshes
- [ ] Cart is isolated per trusted location
- [ ] Adding items updates cart count badge
- [ ] Removing items updates cart count badge
- [ ] Clearing cart empties localStorage
- [ ] Cart modal displays correct items
- [ ] Quantity adjustments work in cart modal
- [ ] Navigate to transfer with cart pre-populates items
- [ ] Transfer submission clears cart
- [ ] Items with 0 available quantity cannot be added

#### 6.2 Edge Cases
- [ ] Cart handles items that are no longer available
- [ ] Cart handles quantity exceeding available stock
- [ ] Cart handles localStorage quota exceeded
- [ ] Cart handles malformed localStorage data
- [ ] Cart handles concurrent tabs (same location)
- [ ] Cart handles user switching locations

#### 6.3 Mobile Testing
- [ ] All buttons meet 44x44px minimum
- [ ] FAB doesn't overlap content
- [ ] Cart modal is scrollable on small screens
- [ ] Touch targets are easily tappable
- [ ] No horizontal scrolling

#### 6.4 Browser Compatibility
- [ ] Chrome/Edge (latest)
- [ ] Firefox (latest)
- [ ] Safari (latest)
- [ ] Mobile Safari (iOS)
- [ ] Chrome Mobile (Android)

---

### Phase 7: Optional Enhancements (Future)

#### 7.1 Cart Expiration
Add timestamp to cart items and clear after 24 hours:
```typescript
interface CartItemWithTimestamp extends CartItem {
    added_at: number; // Unix timestamp
}

const isCartExpired = (timestamp: number): boolean => {
    const TWENTY_FOUR_HOURS = 24 * 60 * 60 * 1000;
    return Date.now() - timestamp > TWENTY_FOUR_HOURS;
};
```

#### 7.2 Cart Sync Across Tabs
Use `storage` event listener to sync cart across tabs:
```typescript
window.addEventListener('storage', (e) => {
    if (e.key === cartStorageKey.value) {
        loadCartFromStorage();
    }
});
```

#### 7.3 Quick Add Quantity Selector
Add quantity input before adding to cart:
```vue
<div class="flex items-center gap-2">
    <input
        v-model.number="quickAddQuantity[item.id]"
        type="number"
        min="1"
        :max="item.available_quantity"
        class="w-16 rounded-md border-gray-300"
    />
    <button @click="addToCart(item.id, quickAddQuantity[item.id] || 1)">
        Add to Cart
    </button>
</div>
```

---

## Implementation Order

1. **Phase 1:** Cart state management and localStorage (1-2 hours)
2. **Phase 4.1:** Toast notification component (30 min)
3. **Phase 1.2:** Cart UI components (2-3 hours)
4. **Phase 2:** Transfer Create integration (1-2 hours)
5. **Phase 3:** Backend controller updates (30 min)
6. **Phase 5:** Mobile optimization (1-2 hours)
7. **Phase 6:** Testing and bug fixes (2-3 hours)

**Total Estimated Time:** 8-13 hours

---

## Files to Create/Modify Summary

### New Files
- `resources/js/Components/Toast.vue`

### Modified Files
1. `resources/js/Pages/TrustedInventory/Index.vue` (major changes)
2. `resources/js/Pages/Locations/Transfers/Create.vue` (moderate changes)
3. `app/Http/Controllers/TransferController.php` (minor changes)

### No Changes Required
- Database schema (uses existing multi-item transfer infrastructure)
- Routes (uses existing transfer creation route)
- Backend validation (already supports multi-item transfers)

---

## Success Criteria

✅ Users can add multiple items to cart from Trusted Inventory page
✅ Cart persists across page refreshes and filter changes
✅ Cart is isolated per trusted location
✅ Cart displays item count badge
✅ Users can view, edit, and clear cart via modal
✅ Clicking cart navigates to Transfer Create with pre-populated items
✅ Transfer submission clears cart from localStorage
✅ All UI elements meet mobile accessibility standards (44x44px)
✅ Visual feedback (toast) when items are added to cart
✅ Existing "Initiate Transfer" single-item button remains functional

---

## Notes

- This implementation leverages the existing multi-item transfer infrastructure
- No database changes required
- Cart is client-side only (localStorage)
- Cart data is passed via URL query parameter (encoded JSON)
- Follows existing UI patterns (Tailwind, Modal, buttons)
- Maintains backward compatibility with single-item transfers

