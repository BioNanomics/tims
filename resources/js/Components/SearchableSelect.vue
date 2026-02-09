<script setup lang="ts">
import { ref, computed, watch, nextTick, onMounted, onUnmounted } from 'vue';
import BarcodeScanner from '@/Components/BarcodeScanner.vue';
import { normalizeAndSplitSearchQuery, fuzzyMatchAny } from '@/Utils/searchUtils';

export interface SearchableOption {
    id: number | string;
    name: string;
    sku?: string | null;
    vendor_item_numbers?: string[]; // Array of vendor-specific item numbers
    quantity_on_hand?: number;
    available_quantity?: number;
    [key: string]: any;
}

interface Props {
    modelValue: number | string | null;
    options: SearchableOption[];
    placeholder?: string;
    disabled?: boolean;
    emptyMessage?: string;
}

const props = withDefaults(defineProps<Props>(), {
    placeholder: 'Select an option',
    disabled: false,
    emptyMessage: 'No options available'
});

const emit = defineEmits<{
    (e: 'update:modelValue', value: number | string | null): void;
}>();

const searchQuery = ref('');
const isOpen = ref(false);
const selectedIndex = ref(0);
const dropdownRef = ref<HTMLDivElement | null>(null);
const searchInputRef = ref<HTMLInputElement | null>(null);

// Barcode scanner state
const showBarcodeScanner = ref(false);
const barcodeError = ref('');

// Detect mobile/touch devices
const detectMobileDevice = () => {
    if (typeof window === 'undefined') return false;
    return 'ontouchstart' in window ||
        navigator.maxTouchPoints > 0 ||
        window.matchMedia('(pointer: coarse)').matches;
};
const isMobileDevice = ref(detectMobileDevice());

// Format price as currency
const formatPrice = (price: number): string => {
    return new Intl.NumberFormat('en-US', { style: 'currency', currency: 'USD' }).format(price);
};

// Filter options based on search query with fuzzy matching
const filteredOptions = computed(() => {
    if (!searchQuery.value.trim()) {
        return props.options;
    }

    // Normalize and split the search query into words
    const searchWords = normalizeAndSplitSearchQuery(searchQuery.value);

    if (searchWords.length === 0) {
        return props.options;
    }

    return props.options.filter(option => {
        // Collect all searchable text fields
        const searchableTexts = [
            option.name,
            option.sku,
            ...(option.vendor_item_numbers || [])
        ];

        // Use fuzzy matching with space-insensitive support - all words must match at least one field
        return fuzzyMatchAny(searchableTexts, searchWords, searchQuery.value);
    });
});

// Get selected option
const selectedOption = computed(() => {
    if (!props.modelValue) return null;
    return props.options.find(opt => opt.id === props.modelValue) || null;
});

// Display text for the select button
const displayText = computed(() => {
    if (!selectedOption.value) return props.placeholder;
    let text = selectedOption.value.name;
    if (selectedOption.value.sku) {
        text += ` (${selectedOption.value.sku})`;
    }
    return text;
});

const openDropdown = () => {
    if (props.disabled) return;
    isOpen.value = true;
    selectedIndex.value = 0;
    nextTick(() => {
        searchInputRef.value?.focus();
    });
};

const closeDropdown = () => {
    isOpen.value = false;
    searchQuery.value = '';
    selectedIndex.value = 0;
};

const selectOption = (option: SearchableOption) => {
    emit('update:modelValue', option.id);
    closeDropdown();
};

// Handle barcode scan result
const handleBarcodeScan = (barcode: string) => {
    showBarcodeScanner.value = false;
    barcodeError.value = '';
    searchQuery.value = barcode;
    // Keep dropdown open to show filtered results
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

const handleKeydown = (event: KeyboardEvent) => {
    if (!isOpen.value) return;

    if (event.key === 'ArrowDown') {
        event.preventDefault();
        if (selectedIndex.value < filteredOptions.value.length - 1) {
            selectedIndex.value++;
        }
    } else if (event.key === 'ArrowUp') {
        event.preventDefault();
        if (selectedIndex.value > 0) {
            selectedIndex.value--;
        }
    } else if (event.key === 'Enter') {
        event.preventDefault();
        if (filteredOptions.value.length > 0) {
            selectOption(filteredOptions.value[selectedIndex.value]);
        }
    } else if (event.key === 'Escape') {
        event.preventDefault();
        closeDropdown();
    }
};

// Close dropdown when clicking outside
const handleClickOutside = (event: MouseEvent) => {
    if (dropdownRef.value && !dropdownRef.value.contains(event.target as Node)) {
        closeDropdown();
    }
};

onMounted(() => {
    document.addEventListener('click', handleClickOutside);
});

onUnmounted(() => {
    document.removeEventListener('click', handleClickOutside);
});

// Reset selected index when filtered options change
watch(filteredOptions, () => {
    selectedIndex.value = 0;
});
</script>

<template>
    <div ref="dropdownRef" class="relative">
        <!-- Select Button -->
        <button
            type="button"
            @click="openDropdown"
            :disabled="disabled || options.length === 0"
            class="relative w-full cursor-pointer rounded-md border border-gray-300 bg-white py-2 pl-3 pr-10 text-left shadow-sm focus:border-indigo-500 focus:outline-none focus:ring-1 focus:ring-indigo-500 disabled:cursor-not-allowed disabled:bg-gray-100 disabled:text-gray-500"
        >
            <span class="block truncate">{{ displayText }}</span>
            <span class="pointer-events-none absolute inset-y-0 right-0 flex items-center pr-2">
                <svg class="h-5 w-5 text-gray-400" viewBox="0 0 20 20" fill="currentColor">
                    <path fill-rule="evenodd" d="M10 3a1 1 0 01.707.293l3 3a1 1 0 01-1.414 1.414L10 5.414 7.707 7.707a1 1 0 01-1.414-1.414l3-3A1 1 0 0110 3zm-3.707 9.293a1 1 0 011.414 0L10 14.586l2.293-2.293a1 1 0 011.414 1.414l-3 3a1 1 0 01-1.414 0l-3-3a1 1 0 010-1.414z" clip-rule="evenodd" />
                </svg>
            </span>
        </button>

        <!-- Dropdown Panel -->
        <Transition
            enter-active-class="transition ease-out duration-100"
            enter-from-class="opacity-0 scale-95"
            enter-to-class="opacity-100 scale-100"
            leave-active-class="transition ease-in duration-75"
            leave-from-class="opacity-100 scale-100"
            leave-to-class="opacity-0 scale-95"
        >
            <div
                v-show="isOpen"
                class="absolute z-50 mt-1 w-full rounded-md bg-white shadow-lg ring-1 ring-black ring-opacity-5"
            >
                <!-- Barcode Error Banner -->
                <div
                    v-if="barcodeError"
                    class="px-3 py-2 bg-red-50 border-b border-red-200 flex items-center justify-between"
                >
                    <span class="text-xs text-red-600">{{ barcodeError }}</span>
                    <button
                        @click.stop="barcodeError = ''"
                        class="text-red-400 hover:text-red-600"
                    >
                        <svg class="w-3 h-3" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M6 18L18 6M6 6l12 12" />
                        </svg>
                    </button>
                </div>

                <!-- Search Input -->
                <div class="p-2 border-b border-gray-200">
                    <div class="relative">
                        <div class="pointer-events-none absolute inset-y-0 left-0 flex items-center pl-3">
                            <svg class="h-4 w-4 text-gray-400" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M21 21l-6-6m2-5a7 7 0 11-14 0 7 7 0 0114 0z" />
                            </svg>
                        </div>
                        <input
                            ref="searchInputRef"
                            v-model="searchQuery"
                            type="text"
                            placeholder="Search by name, SKU, or vendor item #..."
                            class="block w-full rounded-md border-gray-300 pl-9 text-sm focus:border-indigo-500 focus:ring-indigo-500"
                            :class="{ 'pr-20': isMobileDevice && searchQuery, 'pr-12': isMobileDevice && !searchQuery, 'pr-8': !isMobileDevice }"
                            @keydown="handleKeydown"
                        />
                        <!-- Clear button -->
                        <button
                            v-if="searchQuery"
                            @click.stop="searchQuery = ''"
                            class="absolute inset-y-0 flex items-center text-gray-400 hover:text-gray-600"
                            :class="isMobileDevice ? 'right-10' : 'right-2'"
                        >
                            <svg class="h-4 w-4" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M6 18L18 6M6 6l12 12" />
                            </svg>
                        </button>
                        <!-- Barcode Scanner Button (mobile only) -->
                        <button
                            v-if="isMobileDevice"
                            @click.stop="openBarcodeScanner"
                            type="button"
                            class="absolute inset-y-0 right-0 flex items-center pr-2 text-gray-400 hover:text-gray-600 min-h-[44px] min-w-[44px] justify-center"
                            title="Scan barcode"
                        >
                            <svg class="h-4 w-4" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 4v1m6 11h2m-6 0h-2v4m0-11v3m0 0h.01M12 12h4.01M16 20h4M4 12h4m12 0h.01M5 8h2a1 1 0 001-1V5a1 1 0 00-1-1H5a1 1 0 00-1 1v2a1 1 0 001 1zm12 0h2a1 1 0 001-1V5a1 1 0 00-1-1h-2a1 1 0 00-1 1v2a1 1 0 001 1zM5 20h2a1 1 0 001-1v-2a1 1 0 00-1-1H5a1 1 0 00-1 1v2a1 1 0 001 1z" />
                            </svg>
                        </button>
                    </div>
                </div>

                <!-- Options List -->
                <div class="max-h-60 overflow-y-auto py-1">
                    <div v-if="filteredOptions.length === 0" class="px-4 py-3 text-sm text-gray-500 text-center">
                        {{ searchQuery ? 'No items match your search' : emptyMessage }}
                    </div>
                    <div
                        v-for="(option, index) in filteredOptions"
                        :key="option.id"
                        @click="selectOption(option)"
                        @mouseenter="selectedIndex = index"
                        :class="[
                            'cursor-pointer select-none px-4 py-2 text-sm',
                            index === selectedIndex ? 'bg-indigo-50 text-indigo-900' : 'text-gray-900 hover:bg-gray-50',
                            option.id === modelValue ? 'font-semibold' : ''
                        ]"
                    >
                        <div class="flex items-center justify-between">
                            <div class="flex-1 min-w-0">
                                <div class="font-medium truncate">{{ option.name }}</div>
                                <div class="flex items-center gap-2 mt-0.5 text-xs text-gray-500">
                                    <span v-if="option.sku">SKU: {{ option.sku }}</span>
                                    <span v-if="option.vendor_item_numbers && option.vendor_item_numbers.length > 0">
                                        Vendor #: {{ option.vendor_item_numbers.join(', ') }}
                                    </span>
                                    <span v-if="option.price !== undefined && option.price !== null">
                                        Price: {{ formatPrice(option.price) }}
                                    </span>
                                    <span v-else-if="option.price === null || option.price === undefined">
                                        Price: N/A
                                    </span>
                                </div>
                            </div>
                            <div v-if="option.available_quantity !== undefined || option.quantity_on_hand !== undefined" class="ml-3 text-xs text-gray-500 whitespace-nowrap">
                                Available: {{ option.available_quantity ?? option.quantity_on_hand }}
                            </div>
                        </div>
                    </div>
                </div>
            </div>
        </Transition>
    </div>

    <!-- Barcode Scanner -->
    <BarcodeScanner
        v-if="showBarcodeScanner"
        @scanned="handleBarcodeScan"
        @error="handleBarcodeError"
        @close="closeBarcodeScanner"
    />
</template>

