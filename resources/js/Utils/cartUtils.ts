/**
 * Shopping Cart Utilities
 * Handles localStorage operations for the trusted inventory shopping cart
 */

export interface CartItem {
    item_id: number;
    quantity: number;
    item_name: string;
    available_quantity: number;
}

export interface CartData {
    items: CartItem[];
    timestamp: number;
}

const CART_TTL = 24 * 60 * 60 * 1000; // 24 hours in milliseconds

/**
 * Get the cart storage key for a specific location and user
 */
export function getCartStorageKey(locationId: number, userId: number): string {
    return `trusted_inventory_cart_${locationId}_${userId}`;
}

/**
 * Load cart from localStorage
 */
export function loadCart(locationId: number, userId: number): CartItem[] {
    const key = getCartStorageKey(locationId, userId);
    
    try {
        const stored = localStorage.getItem(key);
        if (!stored) return [];

        const cartData: CartData = JSON.parse(stored);
        
        // Check if cart has expired (older than 24 hours)
        const age = Date.now() - cartData.timestamp;
        if (age > CART_TTL) {
            localStorage.removeItem(key);
            return [];
        }

        return cartData.items || [];
    } catch (error) {
        console.error('Failed to load cart:', error);
        return [];
    }
}

/**
 * Save cart to localStorage
 */
export function saveCart(locationId: number, userId: number, items: CartItem[]): boolean {
    const key = getCartStorageKey(locationId, userId);
    
    try {
        const cartData: CartData = {
            items,
            timestamp: Date.now(),
        };
        localStorage.setItem(key, JSON.stringify(cartData));
        return true;
    } catch (error) {
        console.error('Failed to save cart:', error);
        return false;
    }
}

/**
 * Clear cart from localStorage
 */
export function clearCart(locationId: number, userId: number): boolean {
    const key = getCartStorageKey(locationId, userId);
    
    try {
        localStorage.removeItem(key);
        return true;
    } catch (error) {
        console.error('Failed to clear cart:', error);
        return false;
    }
}

/**
 * Add item to cart or update quantity if already exists
 */
export function addToCart(
    currentCart: CartItem[],
    item: CartItem
): CartItem[] {
    const existingIndex = currentCart.findIndex(i => i.item_id === item.item_id);
    
    if (existingIndex >= 0) {
        // Update existing item quantity
        const updated = [...currentCart];
        updated[existingIndex] = {
            ...updated[existingIndex],
            quantity: updated[existingIndex].quantity + item.quantity,
        };
        return updated;
    } else {
        // Add new item
        return [...currentCart, item];
    }
}

/**
 * Remove item from cart
 */
export function removeFromCart(
    currentCart: CartItem[],
    itemId: number
): CartItem[] {
    return currentCart.filter(i => i.item_id !== itemId);
}

/**
 * Update item quantity in cart
 */
export function updateCartItemQuantity(
    currentCart: CartItem[],
    itemId: number,
    quantity: number
): CartItem[] {
    if (quantity <= 0) {
        return removeFromCart(currentCart, itemId);
    }
    
    return currentCart.map(item =>
        item.item_id === itemId
            ? { ...item, quantity }
            : item
    );
}

/**
 * Check if cart has expired
 */
export function isCartExpired(timestamp: number): boolean {
    const age = Date.now() - timestamp;
    return age > CART_TTL;
}

/**
 * Get total item count in cart
 */
export function getCartItemCount(cart: CartItem[]): number {
    return cart.reduce((total, item) => total + item.quantity, 0);
}

