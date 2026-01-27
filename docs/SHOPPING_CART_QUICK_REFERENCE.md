# Shopping Cart Feature - Quick Reference Guide

## Overview
This document provides a quick reference for implementing the shopping cart feature on the Trusted Inventory browsing page.

---

## Key Concepts

### Cart Data Structure
```typescript
interface CartItem {
    item_id: number;
    quantity: number;
}
```

### localStorage Key Pattern
```
cart_{trustedLocationId}
```
Example: `cart_42` for trusted location with ID 42

### URL Parameter Format
```
/locations/{locationId}/transfers/create?direction=incoming&other_location_id={trustedLocationId}&cart_items={encodedJSON}
```

---

## Core Functions Reference

### Cart Management (TrustedInventory/Index.vue)

```typescript
// Load cart from localStorage
const loadCartFromStorage = () => {
    const stored = localStorage.getItem(cartStorageKey.value);
    cart.value = stored ? JSON.parse(stored) : [];
};

// Save cart to localStorage
const saveCartToStorage = () => {
    localStorage.setItem(cartStorageKey.value, JSON.stringify(cart.value));
};

// Add item to cart
const addToCart = (itemId: number, quantity: number = 1) => {
    const existing = cart.value.find(item => item.item_id === itemId);
    if (existing) {
        existing.quantity += quantity;
    } else {
        cart.value.push({ item_id: itemId, quantity });
    }
    saveCartToStorage();
};

// Remove item from cart
const removeFromCart = (itemId: number) => {
    cart.value = cart.value.filter(item => item.item_id !== itemId);
    saveCartToStorage();
};

// Update item quantity
const updateCartItemQuantity = (itemId: number, quantity: number) => {
    const item = cart.value.find(item => item.item_id === itemId);
    if (item) {
        item.quantity = Math.max(1, quantity);
        saveCartToStorage();
    }
};

// Clear entire cart
const clearCart = () => {
    cart.value = [];
    localStorage.removeItem(cartStorageKey.value);
};

// Navigate to transfer with cart
const navigateToTransferWithCart = () => {
    const userLocation = currentUserLocations[0];
    const cartData = encodeURIComponent(JSON.stringify(cart.value));
    window.location.href = route('locations.transfers.create', userLocation.id) +
        `?direction=incoming&other_location_id=${trustedLocation.id}&cart_items=${cartData}`;
};
```

---

## UI Component Snippets

### Cart Icon with Badge
```vue
<button
    @click="showCartModal = true"
    class="relative inline-flex items-center px-3 py-2 min-h-[44px] min-w-[44px] border border-gray-300 rounded-md"
>
    <svg class="h-5 w-5" fill="none" stroke="currentColor" viewBox="0 0 24 24">
        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" 
              d="M3 3h2l.4 2M7 13h10l4-8H5.4M7 13L5.4 5M7 13l-2.293 2.293c-.63.63-.184 1.707.707 1.707H17m0 0a2 2 0 100 4 2 2 0 000-4zm-8 2a2 2 0 11-4 0 2 2 0 014 0z" />
    </svg>
    <span v-if="cartItemCount > 0" 
          class="absolute -top-1 -right-1 inline-flex items-center justify-center px-2 py-1 text-xs font-bold leading-none text-white bg-red-600 rounded-full min-w-[20px]">
        {{ cartItemCount }}
    </span>
</button>
```

### Add to Cart Button
```vue
<button
    @click="addToCart(item.id, 1)"
    :disabled="item.available_quantity === 0"
    class="inline-flex items-center justify-center min-h-[44px] min-w-[44px] p-2 text-indigo-600 hover:text-indigo-800 disabled:opacity-50"
    title="Add to cart"
>
    <svg class="h-5 w-5" fill="none" stroke="currentColor" viewBox="0 0 24 24">
        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 4v16m8-8H4" />
    </svg>
</button>
```

### Mobile FAB (Floating Action Button)
```vue
<button
    @click="showCartModal = true"
    class="md:hidden fixed bottom-4 right-4 z-40 inline-flex items-center justify-center w-14 h-14 rounded-full bg-indigo-600 text-white shadow-lg"
>
    <svg class="h-6 w-6" fill="none" stroke="currentColor" viewBox="0 0 24 24">
        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" 
              d="M3 3h2l.4 2M7 13h10l4-8H5.4M7 13L5.4 5M7 13l-2.293 2.293c-.63.63-.184 1.707.707 1.707H17m0 0a2 2 0 100 4 2 2 0 000-4zm-8 2a2 2 0 11-4 0 2 2 0 014 0z" />
    </svg>
    <span v-if="cartItemCount > 0" 
          class="absolute -top-1 -right-1 inline-flex items-center justify-center px-2 py-1 text-xs font-bold text-white bg-red-600 rounded-full min-w-[20px]">
        {{ cartItemCount }}
    </span>
</button>
```

### Cart Item Row in Modal
```vue
<div class="flex items-center justify-between p-3 bg-gray-50 rounded-lg">
    <div class="flex-1">
        <p class="font-medium text-gray-900">{{ item.name }}</p>
        <p class="text-sm text-gray-500">SKU: {{ item.sku || 'N/A' }}</p>
    </div>
    <div class="flex items-center gap-3">
        <input
            v-model.number="item.quantity"
            @change="updateCartItemQuantity(item.item_id, item.quantity)"
            type="number"
            min="1"
            :max="getItemMaxQuantity(item.item_id)"
            class="w-20 rounded-md border-gray-300 min-h-[44px]"
        />
        <button
            @click="removeFromCart(item.item_id)"
            class="inline-flex items-center justify-center min-h-[44px] min-w-[44px] p-2 text-red-600 hover:text-red-800"
            title="Remove from cart"
        >
            <svg class="h-5 w-5" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M19 7l-.867 12.142A2 2 0 0116.138 21H7.862a2 2 0 01-1.995-1.858L5 7m5 4v6m4-6v6m1-10V4a1 1 0 00-1-1h-4a1 1 0 00-1 1v3M4 7h16" />
            </svg>
        </button>
    </div>
</div>
```

---

## Integration Points

### Backend Controller (TransferController.php)
```php
public function create(Request $request, Location $location)
{
    // ... existing code ...
    
    return Inertia::render('Locations/Transfers/Create', [
        // ... existing props ...
        'preselectedCartItems' => $request->query('cart_items'),
    ]);
}
```

### Transfer Create Page (Transfers/Create.vue)
```typescript
// Add to props
const props = defineProps<{
    // ... existing props ...
    preselectedCartItems?: string | null;
}>();

// Parse cart items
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

// Clear cart after successful submission
form.post(route('locations.transfers.store', props.location.id), {
    onSuccess: () => {
        if (props.preselectedCartItems && props.preselectedOtherLocationId) {
            const cartKey = `cart_${props.preselectedOtherLocationId}`;
            localStorage.removeItem(cartKey);
        }
    },
});
```

---

## Mobile Accessibility Checklist

✅ All buttons: `min-h-[44px] min-w-[44px]`  
✅ Cart icon: 44x44px minimum  
✅ Add to cart buttons: 44x44px minimum  
✅ FAB: 56x56px (14x14 Tailwind units)  
✅ Quantity inputs: `min-h-[44px]`  
✅ Remove buttons: 44x44px minimum  
✅ Modal action buttons: Use PrimaryButton/SecondaryButton (already 44px)  

---

## Common Pitfalls to Avoid

1. **Don't forget to encode/decode cart JSON** when passing via URL
2. **Always validate item availability** before adding to cart
3. **Handle localStorage quota exceeded** gracefully
4. **Clear cart only after successful transfer**, not on navigation
5. **Isolate carts by trusted location ID** to prevent cross-contamination
6. **Check for null/undefined** when parsing cart items
7. **Validate quantities** against available stock in Transfer Create page

---

## Testing Commands

```bash
# Clear all carts from browser console
Object.keys(localStorage).filter(k => k.startsWith('cart_')).forEach(k => localStorage.removeItem(k));

# Inspect cart for location ID 42
JSON.parse(localStorage.getItem('cart_42'));

# Manually set cart for testing
localStorage.setItem('cart_42', JSON.stringify([{item_id: 1, quantity: 2}, {item_id: 5, quantity: 1}]));
```
