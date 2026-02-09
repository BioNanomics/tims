import { beforeEach, vi } from 'vitest';

/**
 * Setup localStorage mock for Vitest tests
 * This ensures localStorage is properly available in the test environment
 */

// Create a simple storage implementation
const createStorage = () => {
    let store: Record<string, string> = {};

    return {
        getItem: (key: string) => store[key] || null,
        setItem: (key: string, value: string) => {
            store[key] = value;
        },
        removeItem: (key: string) => {
            delete store[key];
        },
        clear: () => {
            store = {};
        },
        get length() {
            return Object.keys(store).length;
        },
        key: (index: number) => {
            const keys = Object.keys(store);
            return keys[index] || null;
        },
    };
};

// Mock localStorage globally
const localStorageMock = createStorage();
Object.defineProperty(global, 'localStorage', {
    value: localStorageMock,
    writable: true,
});

// Clear localStorage before each test
beforeEach(() => {
    localStorageMock.clear();
});

