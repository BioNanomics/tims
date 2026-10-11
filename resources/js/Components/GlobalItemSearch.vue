<script setup lang="ts">
import { ref, watch, onMounted, onUnmounted, nextTick, computed } from 'vue';
import { router } from '@inertiajs/vue3';
import axios from 'axios';
import BarcodeScanner from '@/Components/BarcodeScanner.vue';

/**
 * GlobalItemSearch Component
 *
 * This component provides a global search interface for items across all accessible locations.
 * The backend (GlobalItemSearchController) handles fuzzy search with special character normalization,
 * so the frontend simply sends the raw query and displays the results.
 *
 * Features:
 * - Fuzzy search with special character handling (quotes, degree symbols, etc.)
 * - Word-based matching (e.g., "120 gusset" matches "1" 120° Gusset")
 * - Searches across name, SKU, notes, and vendor item numbers
 * - Barcode scanning support on mobile devices
 * - Keyboard navigation (Cmd/Ctrl+K to open, arrow keys to navigate)
 */

interface SearchResult {
    id: number;
    name: string;
    sku: string | null;
    quantity_on_hand: number;
    consumable: boolean;
    location_id: number;
    location_name: string;
    is_trusted_item: boolean;
}

const isOpen = ref(false);
const searchQuery = ref('');
const results = ref<SearchResult[]>([]);
const isLoading = ref(false);
const selectedIndex = ref(0);
const searchInput = ref<HTMLInputElement | null>(null);

// Barcode scanner state
const showBarcodeScanner = ref(false);
const barcodeError = ref('');

// Detect mobile/touch devices - check immediately for SSR safety
const detectMobileDevice = () => {
    if (typeof window === 'undefined') return false;
    return 'ontouchstart' in window ||
        navigator.maxTouchPoints > 0 ||
        window.matchMedia('(pointer: coarse)').matches;
};
const isMobileDevice = ref(detectMobileDevice());

// Debounce timer
let debounceTimer: ReturnType<typeof setTimeout> | null = null;

// Handle keyboard shortcut (Cmd+K / Ctrl+K)
const handleKeydown = (event: KeyboardEvent) => {
    if ((event.metaKey || event.ctrlKey) && event.key === 'k') {
        event.preventDefault();
        openSearch();
    }
    
    if (isOpen.value && event.key === 'Escape') {
        closeSearch();
    }
};

const openSearch = () => {
    isOpen.value = true;
    // Re-check mobile device status each time modal opens (for dev tools emulation)
    isMobileDevice.value = detectMobileDevice();
    nextTick(() => {
        searchInput.value?.focus();
    });
};

const closeSearch = () => {
    isOpen.value = false;
    searchQuery.value = '';
    results.value = [];
    selectedIndex.value = 0;
};

// Perform search
const performSearch = async () => {
    if (!searchQuery.value.trim()) {
        results.value = [];
        return;
    }

    isLoading.value = true;
    try {
        const response = await axios.get(route('search.items'), {
            params: { query: searchQuery.value }
        });
        results.value = response.data.results;
        selectedIndex.value = 0;
    } catch (error) {
        console.error('Search failed:', error);
        results.value = [];
    } finally {
        isLoading.value = false;
    }
};

// Watch for search query changes with debounce
watch(searchQuery, () => {
    if (debounceTimer) clearTimeout(debounceTimer);
    debounceTimer = setTimeout(performSearch, 200);
});

// Navigate to selected item
const navigateToItem = (result: SearchResult) => {
    closeSearch();

    if (result.is_trusted_item) {
        // Navigate to trusted inventory page with search filter
        router.visit(route('trusted-inventory.index', result.location_id), {
            data: { search: result.sku || result.name }
        });
    } else {
        // Navigate to own item detail page
        router.visit(route('locations.items.show', [result.location_id, result.id]));
    }
};

// Handle Enter key - navigate to selected result or first result if only one
const handleEnterKey = async () => {
    const query = searchQuery.value.trim();
    if (!query) return;

    // Cancel any pending debounced search
    if (debounceTimer) clearTimeout(debounceTimer);

    isLoading.value = true;
    try {
        const response = await axios.get(route('search.items'), {
            params: { query }
        });
        results.value = response.data.results;
        selectedIndex.value = 0;

        // If exactly one result total, navigate to it
        // Otherwise, show all results (including multiple items with same SKU)
        if (results.value.length === 1) {
            navigateToItem(results.value[0]);
        }
    } catch (error) {
        console.error('Search failed:', error);
        results.value = [];
    } finally {
        isLoading.value = false;
    }
};

// Handle keyboard navigation in results
const handleResultKeydown = async (event: KeyboardEvent) => {
    if (event.key === 'ArrowDown') {
        event.preventDefault();
        if (selectedIndex.value < results.value.length - 1) {
            selectedIndex.value++;
        }
    } else if (event.key === 'ArrowUp') {
        event.preventDefault();
        if (selectedIndex.value > 0) {
            selectedIndex.value--;
        }
    } else if (event.key === 'Enter') {
        event.preventDefault();
        // If results exist and user has navigated with arrows, select that item
        if (results.value.length > 0 && selectedIndex.value > 0) {
            navigateToItem(results.value[selectedIndex.value]);
        } else {
            // Otherwise, try exact SKU match or single result
            await handleEnterKey();
        }
    }
};

// Is macOS?
const isMac = computed(() => {
    return navigator.platform.toUpperCase().indexOf('MAC') >= 0;
});

const shortcutKey = computed(() => isMac.value ? '⌘K' : 'Ctrl+K');

// Handle barcode scan result - show all matching items
const handleBarcodeScan = async (barcode: string) => {
    showBarcodeScanner.value = false;
    barcodeError.value = '';

    // Set the search query to the scanned barcode
    searchQuery.value = barcode;

    // Perform search - show all results even if multiple items share the same SKU
    isLoading.value = true;
    try {
        const response = await axios.get(route('search.items'), {
            params: { query: barcode }
        });
        results.value = response.data.results;
        selectedIndex.value = 0;

        // If exactly one item matches, navigate directly to it
        // Otherwise, show all results for user to choose from
        if (results.value.length === 1) {
            navigateToItem(results.value[0]);
        }
        // If multiple results, keep the search modal open to show all matches
    } catch (error) {
        console.error('Search failed:', error);
        results.value = [];
    } finally {
        isLoading.value = false;
    }
};

// Handle barcode scanner error
const handleBarcodeError = (message: string) => {
    barcodeError.value = message;
};

// Close barcode scanner
const closeBarcodeScanner = () => {
    showBarcodeScanner.value = false;
};

// Open barcode scanner
const openBarcodeScanner = () => {
    barcodeError.value = '';
    showBarcodeScanner.value = true;
};

onMounted(() => {
    window.addEventListener('keydown', handleKeydown);
    // Re-detect in case SSR value differs from client
    isMobileDevice.value = detectMobileDevice();
});

onUnmounted(() => {
    window.removeEventListener('keydown', handleKeydown);
    if (debounceTimer) clearTimeout(debounceTimer);
});
</script>

<template>
    <!-- Desktop Search Trigger Button -->
    <button
        v-if="!isMobileDevice"
        @click="openSearch"
        type="button"
        class="flex items-center gap-2 px-3 py-1.5 text-sm text-gray-500 bg-gray-100 rounded-md hover:bg-gray-200 hover:text-gray-700 focus:outline-none focus:ring-2 focus:ring-brand-500 transition-colors"
    >
        <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24">
            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M21 21l-6-6m2-5a7 7 0 11-14 0 7 7 0 0114 0z" />
        </svg>
        <span class="hidden md:inline">Search items...</span>
        <kbd class="hidden sm:inline-flex items-center px-1.5 py-0.5 text-xs font-medium text-gray-600 bg-gray-200 rounded">
            {{ shortcutKey }}
        </kbd>
    </button>

    <!-- Mobile Search Button (icon button for header) -->
    <button
        v-else
        @click="openSearch"
        type="button"
        class="inline-flex items-center justify-center rounded-md p-2 text-gray-500 transition duration-150 ease-in-out hover:bg-gray-100 hover:text-gray-700 focus:bg-gray-100 focus:text-gray-700 focus:outline-none"
        title="Search items"
    >
        <svg class="h-6 w-6" fill="none" stroke="currentColor" viewBox="0 0 24 24">
            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M21 21l-6-6m2-5a7 7 0 11-14 0 7 7 0 0114 0z" />
        </svg>
    </button>

    <!-- Search Modal -->
    <Teleport to="body">
        <Transition name="fade">
            <div
                v-if="isOpen"
                class="fixed inset-0 z-50 overflow-y-auto"
                @click.self="closeSearch"
            >
                <!-- Backdrop -->
                <div class="fixed inset-0 bg-black/50" @click="closeSearch"></div>

                <!-- Modal Content -->
                <div class="flex min-h-full items-start justify-center p-4 pt-16 sm:pt-24">
                    <div class="relative w-full max-w-xl bg-surface rounded-xl shadow-2xl overflow-hidden">
                        <!-- Barcode Error Banner -->
                        <div
                            v-if="barcodeError"
                            class="px-4 py-2 bg-red-50 border-b border-red-200 flex items-center justify-between"
                        >
                            <span class="text-sm text-red-700">{{ barcodeError }}</span>
                            <button aria-label="Dismiss error"
                                @click="barcodeError = ''"
                                class="text-red-700 hover:text-red-800"
                            >
                                <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M6 18L18 6M6 6l12 12" />
                                </svg>
                            </button>
                        </div>

                        <!-- Search Input -->
                        <div class="flex items-center px-4 border-b border-gray-200">
                            <svg class="w-5 h-5 text-gray-500 shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M21 21l-6-6m2-5a7 7 0 11-14 0 7 7 0 0114 0z" />
                            </svg>
                            <input
                                ref="searchInput"
                                v-model="searchQuery"
                                type="text"
                                placeholder="Search items by name, SKU, or description..."
                                class="w-full px-4 py-4 text-gray-900 placeholder-gray-500 bg-transparent border-0 focus:outline-none focus:ring-0"
                                @keydown="handleResultKeydown"
                            />
                            <button aria-label="Clear search"
                                v-if="searchQuery"
                                @click="searchQuery = ''"
                                class="p-1 text-gray-500 hover:text-gray-700"
                            >
                                <svg class="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M6 18L18 6M6 6l12 12" />
                                </svg>
                            </button>
                            <!-- Barcode Scanner Button (mobile only) -->
                            <button
                                v-if="isMobileDevice"
                                @click="openBarcodeScanner"
                                type="button"
                                class="ml-2 p-2 text-gray-500 hover:text-gray-700 hover:bg-gray-100 rounded-md"
                                title="Scan barcode"
                            >
                                <svg class="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 4v1m6 11h2m-6 0h-2v4m0-11v3m0 0h.01M12 12h4.01M16 20h4M4 12h4m12 0h.01M5 8h2a1 1 0 001-1V5a1 1 0 00-1-1H5a1 1 0 00-1 1v2a1 1 0 001 1zm12 0h2a1 1 0 001-1V5a1 1 0 00-1-1h-2a1 1 0 00-1 1v2a1 1 0 001 1zM5 20h2a1 1 0 001-1v-2a1 1 0 00-1-1H5a1 1 0 00-1 1v2a1 1 0 001 1z" />
                                </svg>
                            </button>
                        </div>

                        <!-- Results -->
                        <div class="max-h-96 overflow-y-auto">
                            <!-- Loading -->
                            <div v-if="isLoading" class="px-4 py-8 text-center text-gray-500">
                                <svg class="w-6 h-6 mx-auto animate-spin text-link" fill="none" viewBox="0 0 24 24">
                                    <circle class="opacity-25" cx="12" cy="12" r="10" stroke="currentColor" stroke-width="4"></circle>
                                    <path class="opacity-75" fill="currentColor" d="M4 12a8 8 0 018-8V0C5.373 0 0 5.373 0 12h4zm2 5.291A7.962 7.962 0 014 12H0c0 3.042 1.135 5.824 3 7.938l3-2.647z"></path>
                                </svg>
                                <p class="mt-2">Searching...</p>
                            </div>

                            <!-- No Results -->
                            <div v-else-if="searchQuery && !isLoading && results.length === 0" class="px-4 py-8 text-center text-gray-500">
                                <svg class="w-12 h-12 mx-auto text-gray-300" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9.172 16.172a4 4 0 015.656 0M9 10h.01M15 10h.01M21 12a9 9 0 11-18 0 9 9 0 0118 0z" />
                                </svg>
                                <p class="mt-2">No items found for "{{ searchQuery }}"</p>
                            </div>

                            <!-- Results List -->
                            <ul v-else-if="results.length > 0" class="py-2">
                                <li
                                    v-for="(result, index) in results"
                                    :key="`${result.location_id}-${result.id}`"
                                    @click="navigateToItem(result)"
                                    @mouseenter="selectedIndex = index"
                                    :class="[
                                        'flex items-center px-4 py-3 cursor-pointer',
                                        index === selectedIndex ? 'bg-brand-50' : 'hover:bg-gray-50'
                                    ]"
                                >
                                    <div class="flex-1 min-w-0">
                                        <div class="flex items-center gap-2">
                                            <span class="font-medium text-gray-900 truncate">{{ result.name }}</span>
                                            <span v-if="result.consumable" class="inline-flex items-center px-1.5 py-0.5 rounded text-xs font-medium bg-amber-100 text-amber-800">
                                                Consumable
                                            </span>
                                            <span v-if="result.is_trusted_item" class="inline-flex items-center px-1.5 py-0.5 rounded text-xs font-medium bg-blue-100 text-blue-800">
                                                <svg class="w-3 h-3 mr-0.5" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 12l2 2 4-4m5.618-4.016A11.955 11.955 0 0112 2.944a11.955 11.955 0 01-8.618 3.04A12.02 12.02 0 003 9c0 5.591 3.824 10.29 9 11.622 5.176-1.332 9-6.03 9-11.622 0-1.042-.133-2.052-.382-3.016z" />
                                                </svg>
                                                Trusted
                                            </span>
                                        </div>
                                        <div class="flex items-center gap-3 mt-0.5 text-sm text-gray-500">
                                            <span v-if="result.sku" class="truncate">SKU: {{ result.sku }}</span>
                                            <span class="flex items-center gap-1">
                                                <svg class="w-3.5 h-3.5" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M17.657 16.657L13.414 20.9a1.998 1.998 0 01-2.827 0l-4.244-4.243a8 8 0 1111.314 0z" />
                                                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M15 11a3 3 0 11-6 0 3 3 0 016 0z" />
                                                </svg>
                                                {{ result.location_name }}
                                            </span>
                                            <span>Qty: {{ result.quantity_on_hand }}</span>
                                        </div>
                                    </div>
                                    <svg class="w-5 h-5 text-gray-500 shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 5l7 7-7 7" />
                                    </svg>
                                </li>
                            </ul>

                            <!-- Empty State -->
                            <div v-else class="px-4 py-8 text-center text-gray-500">
                                <svg class="w-12 h-12 mx-auto text-gray-300" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M21 21l-6-6m2-5a7 7 0 11-14 0 7 7 0 0114 0z" />
                                </svg>
                                <p class="mt-2">Start typing to search items across all locations</p>
                            </div>
                        </div>

                        <!-- Footer -->
                        <div class="flex items-center justify-between px-4 py-2 text-xs text-gray-500 border-t border-gray-200 bg-gray-50">
                            <div class="flex items-center gap-3">
                                <span class="flex items-center gap-1">
                                    <kbd class="px-1.5 py-0.5 bg-surface rounded border border-gray-300">↑</kbd>
                                    <kbd class="px-1.5 py-0.5 bg-surface rounded border border-gray-300">↓</kbd>
                                    to navigate
                                </span>
                                <span class="flex items-center gap-1">
                                    <kbd class="px-1.5 py-0.5 bg-surface rounded border border-gray-300">Enter</kbd>
                                    to select
                                </span>
                            </div>
                            <span class="flex items-center gap-1">
                                <kbd class="px-1.5 py-0.5 bg-surface rounded border border-gray-300">Esc</kbd>
                                to close
                            </span>
                        </div>
                    </div>
                </div>
            </div>
        </Transition>

        <!-- Barcode Scanner -->
        <BarcodeScanner
            v-if="showBarcodeScanner"
            @scanned="handleBarcodeScan"
            @error="handleBarcodeError"
            @close="closeBarcodeScanner"
        />
    </Teleport>
</template>

<style scoped>
.fade-enter-active,
.fade-leave-active {
    transition: opacity 0.15s ease;
}

.fade-enter-from,
.fade-leave-to {
    opacity: 0;
}
</style>

