import { describe, it, expect, beforeEach, vi } from 'vitest';
import {
    getCartStorageKey,
    loadCart,
    saveCart,
    clearCart,
    addToCart,
    removeFromCart,
    updateCartItemQuantity,
    isCartExpired,
    getCartItemCount,
    type CartItem,
    type CartData,
} from './cartUtils';

describe('cartUtils', () => {
    const locationId = 1;
    const userId = 100;
    const storageKey = 'trusted_inventory_cart_1_100';

    beforeEach(() => {
        // Clear localStorage before each test
        localStorage.clear();
        vi.clearAllMocks();
    });

    describe('getCartStorageKey', () => {
        it('should generate correct storage key', () => {
            expect(getCartStorageKey(1, 100)).toBe('trusted_inventory_cart_1_100');
            expect(getCartStorageKey(5, 42)).toBe('trusted_inventory_cart_5_42');
        });
    });

    describe('loadCart', () => {
        it('should return empty array when no cart exists', () => {
            const cart = loadCart(locationId, userId);
            expect(cart).toEqual([]);
        });

        it('should load valid cart from localStorage', () => {
            const items: CartItem[] = [
                { item_id: 1, quantity: 5, item_name: 'Item A', available_quantity: 10 },
                { item_id: 2, quantity: 3, item_name: 'Item B', available_quantity: 20 },
            ];
            const cartData: CartData = {
                items,
                timestamp: Date.now(),
            };
            localStorage.setItem(storageKey, JSON.stringify(cartData));

            const cart = loadCart(locationId, userId);
            expect(cart).toEqual(items);
        });

        it('should return empty array and clear storage for expired cart', () => {
            const items: CartItem[] = [
                { item_id: 1, quantity: 5, item_name: 'Item A', available_quantity: 10 },
            ];
            const expiredTimestamp = Date.now() - (25 * 60 * 60 * 1000); // 25 hours ago
            const cartData: CartData = {
                items,
                timestamp: expiredTimestamp,
            };
            localStorage.setItem(storageKey, JSON.stringify(cartData));

            const cart = loadCart(locationId, userId);
            expect(cart).toEqual([]);
            expect(localStorage.getItem(storageKey)).toBeNull();
        });

        it('should handle corrupted data gracefully', () => {
            localStorage.setItem(storageKey, 'invalid json');
            const cart = loadCart(locationId, userId);
            expect(cart).toEqual([]);
        });

        it('should handle missing items array', () => {
            const cartData = {
                timestamp: Date.now(),
            };
            localStorage.setItem(storageKey, JSON.stringify(cartData));
            const cart = loadCart(locationId, userId);
            expect(cart).toEqual([]);
        });
    });

    describe('saveCart', () => {
        it('should save cart to localStorage', () => {
            const items: CartItem[] = [
                { item_id: 1, quantity: 5, item_name: 'Item A', available_quantity: 10 },
            ];

            const result = saveCart(locationId, userId, items);
            expect(result).toBe(true);

            const stored = localStorage.getItem(storageKey);
            expect(stored).not.toBeNull();
            
            const cartData: CartData = JSON.parse(stored!);
            expect(cartData.items).toEqual(items);
            expect(cartData.timestamp).toBeGreaterThan(0);
        });

        it('should save empty cart', () => {
            const result = saveCart(locationId, userId, []);
            expect(result).toBe(true);

            const stored = localStorage.getItem(storageKey);
            const cartData: CartData = JSON.parse(stored!);
            expect(cartData.items).toEqual([]);
        });
    });

    describe('clearCart', () => {
        it('should remove cart from localStorage', () => {
            const items: CartItem[] = [
                { item_id: 1, quantity: 5, item_name: 'Item A', available_quantity: 10 },
            ];
            saveCart(locationId, userId, items);
            expect(localStorage.getItem(storageKey)).not.toBeNull();

            const result = clearCart(locationId, userId);
            expect(result).toBe(true);
            expect(localStorage.getItem(storageKey)).toBeNull();
        });

        it('should succeed even if cart does not exist', () => {
            const result = clearCart(locationId, userId);
            expect(result).toBe(true);
        });
    });

    describe('addToCart', () => {
        it('should add new item to empty cart', () => {
            const cart: CartItem[] = [];
            const newItem: CartItem = {
                item_id: 1,
                quantity: 5,
                item_name: 'Item A',
                available_quantity: 10,
            };

            const updated = addToCart(cart, newItem);
            expect(updated).toHaveLength(1);
            expect(updated[0]).toEqual(newItem);
        });

        it('should add new item to existing cart', () => {
            const cart: CartItem[] = [
                { item_id: 1, quantity: 5, item_name: 'Item A', available_quantity: 10 },
            ];
            const newItem: CartItem = {
                item_id: 2,
                quantity: 3,
                item_name: 'Item B',
                available_quantity: 20,
            };

            const updated = addToCart(cart, newItem);
            expect(updated).toHaveLength(2);
            expect(updated[1]).toEqual(newItem);
        });

        it('should update quantity when adding existing item', () => {
            const cart: CartItem[] = [
                { item_id: 1, quantity: 5, item_name: 'Item A', available_quantity: 10 },
            ];
            const additionalItem: CartItem = {
                item_id: 1,
                quantity: 3,
                item_name: 'Item A',
                available_quantity: 10,
            };

            const updated = addToCart(cart, additionalItem);
            expect(updated).toHaveLength(1);
            expect(updated[0].quantity).toBe(8); // 5 + 3
        });

        it('should not mutate original cart', () => {
            const cart: CartItem[] = [
                { item_id: 1, quantity: 5, item_name: 'Item A', available_quantity: 10 },
            ];
            const newItem: CartItem = {
                item_id: 2,
                quantity: 3,
                item_name: 'Item B',
                available_quantity: 20,
            };

            const updated = addToCart(cart, newItem);
            expect(cart).toHaveLength(1); // Original unchanged
            expect(updated).toHaveLength(2); // New array has both
        });
    });

    describe('removeFromCart', () => {
        it('should remove item from cart', () => {
            const cart: CartItem[] = [
                { item_id: 1, quantity: 5, item_name: 'Item A', available_quantity: 10 },
                { item_id: 2, quantity: 3, item_name: 'Item B', available_quantity: 20 },
            ];

            const updated = removeFromCart(cart, 1);
            expect(updated).toHaveLength(1);
            expect(updated[0].item_id).toBe(2);
        });

        it('should return empty array when removing last item', () => {
            const cart: CartItem[] = [
                { item_id: 1, quantity: 5, item_name: 'Item A', available_quantity: 10 },
            ];

            const updated = removeFromCart(cart, 1);
            expect(updated).toEqual([]);
        });

        it('should return unchanged cart when item not found', () => {
            const cart: CartItem[] = [
                { item_id: 1, quantity: 5, item_name: 'Item A', available_quantity: 10 },
            ];

            const updated = removeFromCart(cart, 999);
            expect(updated).toHaveLength(1);
            expect(updated[0].item_id).toBe(1);
        });

        it('should not mutate original cart', () => {
            const cart: CartItem[] = [
                { item_id: 1, quantity: 5, item_name: 'Item A', available_quantity: 10 },
                { item_id: 2, quantity: 3, item_name: 'Item B', available_quantity: 20 },
            ];

            const updated = removeFromCart(cart, 1);
            expect(cart).toHaveLength(2); // Original unchanged
            expect(updated).toHaveLength(1); // New array has one less
        });
    });

    describe('updateCartItemQuantity', () => {
        it('should update item quantity', () => {
            const cart: CartItem[] = [
                { item_id: 1, quantity: 5, item_name: 'Item A', available_quantity: 10 },
            ];

            const updated = updateCartItemQuantity(cart, 1, 8);
            expect(updated[0].quantity).toBe(8);
        });

        it('should remove item when quantity is 0', () => {
            const cart: CartItem[] = [
                { item_id: 1, quantity: 5, item_name: 'Item A', available_quantity: 10 },
                { item_id: 2, quantity: 3, item_name: 'Item B', available_quantity: 20 },
            ];

            const updated = updateCartItemQuantity(cart, 1, 0);
            expect(updated).toHaveLength(1);
            expect(updated[0].item_id).toBe(2);
        });

        it('should remove item when quantity is negative', () => {
            const cart: CartItem[] = [
                { item_id: 1, quantity: 5, item_name: 'Item A', available_quantity: 10 },
            ];

            const updated = updateCartItemQuantity(cart, 1, -1);
            expect(updated).toEqual([]);
        });

        it('should not affect other items', () => {
            const cart: CartItem[] = [
                { item_id: 1, quantity: 5, item_name: 'Item A', available_quantity: 10 },
                { item_id: 2, quantity: 3, item_name: 'Item B', available_quantity: 20 },
            ];

            const updated = updateCartItemQuantity(cart, 1, 10);
            expect(updated[0].quantity).toBe(10);
            expect(updated[1].quantity).toBe(3); // Unchanged
        });
    });

    describe('isCartExpired', () => {
        it('should return false for recent timestamp', () => {
            const timestamp = Date.now();
            expect(isCartExpired(timestamp)).toBe(false);
        });

        it('should return false for timestamp within 24 hours', () => {
            const timestamp = Date.now() - (23 * 60 * 60 * 1000); // 23 hours ago
            expect(isCartExpired(timestamp)).toBe(false);
        });

        it('should return true for timestamp older than 24 hours', () => {
            const timestamp = Date.now() - (25 * 60 * 60 * 1000); // 25 hours ago
            expect(isCartExpired(timestamp)).toBe(true);
        });

        it('should return true for very old timestamp', () => {
            const timestamp = Date.now() - (7 * 24 * 60 * 60 * 1000); // 7 days ago
            expect(isCartExpired(timestamp)).toBe(true);
        });
    });

    describe('getCartItemCount', () => {
        it('should return 0 for empty cart', () => {
            expect(getCartItemCount([])).toBe(0);
        });

        it('should return total quantity for single item', () => {
            const cart: CartItem[] = [
                { item_id: 1, quantity: 5, item_name: 'Item A', available_quantity: 10 },
            ];
            expect(getCartItemCount(cart)).toBe(5);
        });

        it('should return sum of quantities for multiple items', () => {
            const cart: CartItem[] = [
                { item_id: 1, quantity: 5, item_name: 'Item A', available_quantity: 10 },
                { item_id: 2, quantity: 3, item_name: 'Item B', available_quantity: 20 },
                { item_id: 3, quantity: 7, item_name: 'Item C', available_quantity: 15 },
            ];
            expect(getCartItemCount(cart)).toBe(15); // 5 + 3 + 7
        });
    });
});

