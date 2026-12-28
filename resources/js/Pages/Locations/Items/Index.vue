<script setup lang="ts">
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import { Head, Link, router } from '@inertiajs/vue3';
import BackButton from '@/Components/BackButton.vue';
import PrimaryButton from '@/Components/PrimaryButton.vue';
import SecondaryButton from '@/Components/SecondaryButton.vue';
import CategoryTreeSelect, { type CategoryWithHierarchy } from '@/Components/CategoryTreeSelect.vue';
import PullToRefresh from '@/Components/PullToRefresh.vue';
import BarcodeScanner from '@/Components/BarcodeScanner.vue';
import AutocompleteInput from '@/Components/AutocompleteInput.vue';
import { ref, watch, computed, onMounted, nextTick } from 'vue';
import { decimalToFraction } from '@/Utils/fractionUtils';
import { formatUnitPrice } from '@/Utils/currencyUtils';
import { buildItemsIndexFilterQuery } from '@/composables/itemsIndexFilterQuery';
import { useItemsIndexApplyFilters } from '@/composables/useItemsIndexApplyFilters';

interface ItemCategory {
    id: number;
    name: string;
}

interface Item {
    id: number;
    name: string;
    sku: string | null;
    quantity_on_hand: number;
    available_quantity: number;
    restock_threshold: number | null;
    price: number | null;
    cost: number | null;
    consumable: boolean;
    categories: ItemCategory[];
    needs_review: boolean;
    review_note: string | null;
}

interface Location {
    id: number;
    name: string;
}

interface Category extends CategoryWithHierarchy {
    custom_fields: CustomFieldDefinition[];
}

interface Vendor {
    id: number;
    name: string;
}

interface StorageLocationNode {
    id: number;
    name: string;
    path: string;
    depth: number;
    children?: StorageLocationNode[];
}

interface NumberValueInfo {
    decimal: number;
    display: string;
    representations: string[];
}

interface CustomFieldDefinition {
    name: string;
    type: 'text' | 'number' | 'date' | 'boolean' | 'select' | 'multiselect';
    required: boolean;
    options?: string[];
    filtered_options?: string[]; // Dynamically filtered options based on current results
    filtered_text_values?: string[]; // Dynamically filtered text values for autocomplete
    sort_order?: number;
    unique_values?: NumberValueInfo[]; // For number fields with few distinct values
}

interface CustomFieldFilters {
    [key: string]: string | boolean | { min?: string; max?: string; values?: string[] };
}

interface PaginatedItems {
    data: Item[];
    links: { url: string | null; label: string; active: boolean }[];
    current_page: number;
    last_page: number;
    total: number;
}

const props = defineProps<{
    location: Location;
    items: PaginatedItems;
    filters: {
        search?: string;
        category_ids?: number[];
        vendor_ids?: number[];
        storage_location_ids?: number[];
        no_storage_location?: boolean | string;
        consumable?: string;
        low_stock?: boolean;
        low_available_stock?: boolean;
        needs_review?: boolean | string;
        hide_no_available?: boolean;
        inventory_age?: string;
        custom_fields?: CustomFieldFilters;
    };
    canManageInventory: boolean;
    categories: Category[];
    vendors: Vendor[];
    storageLocations?: StorageLocationNode[];
    storageLocationMode?: 'freeform' | 'hierarchy' | 'both';
    customFieldDefinitions: CustomFieldDefinition[];
    totalCount: number;
    filteredCount: number;
}>();

const inventoryAgeOptions = [
    { value: '30', label: 'Longer than 30 days' },
    { value: '90', label: 'Longer than 90 days' },
    { value: '180', label: 'Longer than 6 months' },
    { value: '365', label: 'Longer than 1 year' },
];

// Initialize filter values from props
const searchQuery = ref(props.filters.search || '');
const lowStockOnly = ref(props.filters.low_stock || false);
const lowAvailableStockOnly = ref(props.filters.low_available_stock || false);
const needsReviewOnly = ref(props.filters.needs_review === true || props.filters.needs_review === 'true' || props.filters.needs_review === '1');
const hideNoAvailable = ref(props.filters.hide_no_available ?? true);
const inventoryAgeFilter = ref(props.filters.inventory_age ?? '');
const consumableFilter = ref(props.filters.consumable ?? 'all');
const selectedCategoryIds = ref<number[]>(
    Array.isArray(props.filters.category_ids)
        ? props.filters.category_ids.map(Number)
        : props.filters.category_ids
            ? [Number(props.filters.category_ids)]
            : []
);
const selectedVendorIds = ref<number[]>(
    Array.isArray(props.filters.vendor_ids)
        ? props.filters.vendor_ids.map(Number)
        : props.filters.vendor_ids
            ? [Number(props.filters.vendor_ids)]
            : []
);
const selectedStorageLocationIds = ref<number[]>(
    Array.isArray(props.filters.storage_location_ids)
        ? props.filters.storage_location_ids.map(Number)
        : props.filters.storage_location_ids
            ? [Number(props.filters.storage_location_ids)]
            : []
);
const noStorageLocation = ref(props.filters.no_storage_location === true || props.filters.no_storage_location === 'true' || props.filters.no_storage_location === '1');
const customFieldFilters = ref<CustomFieldFilters>(props.filters.custom_fields || {});
const showFilters = ref(false);

// Storage location accordion state
const expandedStorageLocationIds = ref<Set<number>>(new Set());

// Search input ref for focusing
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

const buildFilterParams = () =>
    buildItemsIndexFilterQuery({
        searchQuery: searchQuery.value,
        lowStockOnly: lowStockOnly.value,
        lowAvailableStockOnly: lowAvailableStockOnly.value,
        needsReviewOnly: needsReviewOnly.value,
        hideNoAvailable: hideNoAvailable.value,
        inventoryAgeFilter: inventoryAgeFilter.value,
        consumableFilter: consumableFilter.value,
        selectedCategoryIds: selectedCategoryIds.value,
        selectedVendorIds: selectedVendorIds.value,
        selectedStorageLocationIds: selectedStorageLocationIds.value,
        noStorageLocation: noStorageLocation.value,
        customFieldFilters: customFieldFilters.value,
    });

const { applyFilters } = useItemsIndexApplyFilters({
    searchInputRef,
    getRequest: () => ({
        url: route('locations.items.index', props.location.id),
        params: buildFilterParams(),
    }),
});

// Watch search with debouncing
watch(searchQuery, () => {
    applyFilters(false);
});

// Watch filters - apply immediately
watch([lowStockOnly, lowAvailableStockOnly, needsReviewOnly, hideNoAvailable, inventoryAgeFilter, consumableFilter, selectedCategoryIds, selectedVendorIds, selectedStorageLocationIds, noStorageLocation], () => {
    applyFilters(true);
}, { deep: true });

// Watch custom field filters with debouncing for text, immediate for others
watch(customFieldFilters, () => {
    applyFilters(false);
}, { deep: true });

// Handle barcode scan result
const handleBarcodeScan = (barcode: string) => {
    showBarcodeScanner.value = false;
    barcodeError.value = '';
    searchQuery.value = barcode;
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

// On mount, if search query is present, scroll to and highlight the search input
onMounted(() => {
    if (searchQuery.value) {
        nextTick(() => {
            searchInputRef.value?.scrollIntoView({ behavior: 'smooth', block: 'center' });
            searchInputRef.value?.focus();
        });
    }
});

// Check if any filters are active
const hasActiveFilters = computed(() => {
    return searchQuery.value ||
        lowStockOnly.value ||
        lowAvailableStockOnly.value ||
        needsReviewOnly.value ||
        inventoryAgeFilter.value ||
        consumableFilter.value !== 'all' ||
        selectedCategoryIds.value.length > 0 ||
        selectedVendorIds.value.length > 0 ||
        selectedStorageLocationIds.value.length > 0 ||
        noStorageLocation.value ||
        Object.keys(customFieldFilters.value).some(key => {
            const val = customFieldFilters.value[key];
            if (typeof val === 'object' && !Array.isArray(val)) {
                return Object.values(val).some(v =>
                    v !== '' && v !== null && v !== undefined &&
                    (!Array.isArray(v) || v.length > 0)
                );
            }
            return val !== '' && val !== null && val !== undefined;
        });
});

// Build export URL with current filters
const exportUrl = computed(() => {
    const params = buildFilterParams();
    const queryString = new URLSearchParams();

    for (const [key, value] of Object.entries(params)) {
        if (Array.isArray(value)) {
            value.forEach(v => queryString.append(`${key}[]`, String(v)));
        } else if (typeof value === 'object' && value !== null) {
            queryString.append(key, JSON.stringify(value));
        } else {
            queryString.append(key, String(value));
        }
    }

    const baseUrl = route('locations.items.export', props.location.id);
    return queryString.toString() ? `${baseUrl}?${queryString.toString()}` : baseUrl;
});

// Clear all filters
const clearAllFilters = () => {
    searchQuery.value = '';
    lowStockOnly.value = false;
    lowAvailableStockOnly.value = false;
    needsReviewOnly.value = false;
    hideNoAvailable.value = true;
    inventoryAgeFilter.value = '';
    consumableFilter.value = 'all';
    selectedCategoryIds.value = [];
    selectedVendorIds.value = [];
    selectedStorageLocationIds.value = [];
    noStorageLocation.value = false;
    customFieldFilters.value = {};
    applyFilters(true);
};

// Handle pull-to-refresh
const handleRefresh = () => {
    router.reload({ only: ['items'] });
};

// Remove individual filter
const removeFilter = (type: string, value?: any) => {
    switch (type) {
        case 'search':
            searchQuery.value = '';
            break;
        case 'low_stock':
            lowStockOnly.value = false;
            break;
        case 'low_available_stock':
            lowAvailableStockOnly.value = false;
            break;
        case 'needs_review':
            needsReviewOnly.value = false;
            break;
        case 'hide_no_available':
            hideNoAvailable.value = false;
            break;
        case 'inventory_age':
            inventoryAgeFilter.value = '';
            break;
        case 'consumable':
            consumableFilter.value = 'all';
            break;
        case 'category':
            selectedCategoryIds.value = selectedCategoryIds.value.filter(id => id !== value);
            break;
        case 'vendor':
            selectedVendorIds.value = selectedVendorIds.value.filter(id => id !== value);
            break;
        case 'no_storage_location':
            noStorageLocation.value = false;
            break;
        case 'storage_location':
            selectedStorageLocationIds.value = selectedStorageLocationIds.value.filter(id => id !== value);
            break;
        case 'custom_field':
            delete customFieldFilters.value[value];
            break;
    }
    applyFilters(true);
};

// Get category full path by ID (for display in active filters and tooltips)
const getCategoryFullPath = (id: number) => {
    const cat = props.categories.find(c => c.id === id);
    return cat?.full_path || 'Unknown';
};

// Alias for getCategoryFullPath (used in active filter chips)
const getCategoryName = getCategoryFullPath;

// Get vendor name by ID
const getVendorName = (id: number) => {
    const vendor = props.vendors.find(v => v.id === id);
    return vendor?.name || 'Unknown';
};

const getInventoryAgeLabel = (value: string): string => {
    return inventoryAgeOptions.find(option => option.value === value)?.label || 'Inventory freshness';
};

// Toggle vendor selection
const toggleVendor = (vendorId: number) => {
    const index = selectedVendorIds.value.indexOf(vendorId);
    if (index === -1) {
        selectedVendorIds.value.push(vendorId);
    } else {
        selectedVendorIds.value.splice(index, 1);
    }
};

// Storage location helper functions
const flattenStorageLocations = (nodes: StorageLocationNode[]): StorageLocationNode[] => {
    const result: StorageLocationNode[] = [];
    const flatten = (items: StorageLocationNode[]) => {
        for (const item of items) {
            result.push(item);
            if (item.children && item.children.length > 0) {
                flatten(item.children);
            }
        }
    };
    flatten(nodes);
    return result;
};

const getStorageLocationPath = (id: number): string => {
    const locations = props.storageLocations ?? [];
    const flattened = flattenStorageLocations(locations);
    const loc = flattened.find(l => l.id === id);
    return loc?.path || 'Unknown';
};

const hasStorageLocationChildren = (node: StorageLocationNode): boolean => {
    return !!(node.children && node.children.length > 0);
};

const isStorageLocationExpanded = (locationId: number): boolean => {
    return expandedStorageLocationIds.value.has(locationId);
};

const toggleStorageLocationExpand = (locationId: number) => {
    const newSet = new Set(expandedStorageLocationIds.value);
    if (newSet.has(locationId)) {
        newSet.delete(locationId);
    } else {
        newSet.add(locationId);
    }
    expandedStorageLocationIds.value = newSet;
};

// Build parent map for storage locations
const buildStorageLocationParentMap = (nodes: StorageLocationNode[], parentId: number | null = null): Map<number, number> => {
    const map = new Map<number, number>();
    for (const node of nodes) {
        if (parentId !== null) {
            map.set(node.id, parentId);
        }
        if (node.children && node.children.length > 0) {
            const childMap = buildStorageLocationParentMap(node.children, node.id);
            childMap.forEach((value, key) => map.set(key, value));
        }
    }
    return map;
};

// Get ancestor IDs for a storage location
const getStorageLocationAncestorIds = (locationId: number): number[] => {
    const parentMap = buildStorageLocationParentMap(props.storageLocations ?? []);
    const ancestors: number[] = [];
    let currentId: number | undefined = parentMap.get(locationId);
    while (currentId !== undefined) {
        ancestors.push(currentId);
        currentId = parentMap.get(currentId);
    }
    return ancestors;
};

const toggleStorageLocation = (locationId: number) => {
    const index = selectedStorageLocationIds.value.indexOf(locationId);
    if (index === -1) {
        // Checking: add only the selected node (no cascading for filtering)
        selectedStorageLocationIds.value.push(locationId);

        // Auto-expand if the selected node has children
        const flattened = flattenStorageLocations(props.storageLocations ?? []);
        const node = flattened.find(l => l.id === locationId);
        if (node && hasStorageLocationChildren(node) && !isStorageLocationExpanded(locationId)) {
            toggleStorageLocationExpand(locationId);
        }
    } else {
        // Unchecking: only remove the selected node
        selectedStorageLocationIds.value.splice(index, 1);
    }
};

const isStorageLocationSelected = (locationId: number): boolean => {
    return selectedStorageLocationIds.value.includes(locationId);
};

// Initialize custom field filter value
const getCustomFieldValue = (fieldName: string) => {
    return customFieldFilters.value[fieldName] ?? '';
};

// Set custom field filter value
const setCustomFieldValue = (fieldName: string, value: any) => {
    customFieldFilters.value[fieldName] = value;
};

// Get range filter value
const getRangeValue = (fieldName: string, key: 'min' | 'max') => {
    const val = customFieldFilters.value[fieldName];
    if (typeof val === 'object' && !Array.isArray(val)) {
        return (val as { min?: string; max?: string })[key] || '';
    }
    return '';
};

// Set range filter value
const setRangeValue = (fieldName: string, key: 'min' | 'max', value: string) => {
    const current = customFieldFilters.value[fieldName];
    if (typeof current === 'object' && !Array.isArray(current)) {
        customFieldFilters.value[fieldName] = { ...current, [key]: value };
    } else {
        customFieldFilters.value[fieldName] = { [key]: value };
    }
};

// Get multiselect values
const getMultiselectValues = (fieldName: string): string[] => {
    const val = customFieldFilters.value[fieldName];
    if (typeof val === 'object' && val !== null && 'values' in val) {
        return (val as { values?: string[] }).values || [];
    }
    return [];
};

// Toggle multiselect option
const toggleMultiselectOption = (fieldName: string, option: string) => {
    const current = getMultiselectValues(fieldName);
    const newValues = current.includes(option)
        ? current.filter(v => v !== option)
        : [...current, option];
    customFieldFilters.value[fieldName] = { values: newValues };
};

// Get selected number values for value list filter
const getNumberValues = (fieldName: string): string[] => {
    const val = customFieldFilters.value[fieldName];
    if (typeof val === 'object' && val !== null && 'values' in val) {
        return (val as { values?: string[] }).values || [];
    }
    return [];
};

// Toggle number value selection - use the decimal value for filtering
const toggleNumberValue = (fieldName: string, valueInfo: NumberValueInfo) => {
    const current = getNumberValues(fieldName);
    const decimalStr = String(valueInfo.decimal);
    const newValues = current.includes(decimalStr)
        ? current.filter(v => v !== decimalStr)
        : [...current, decimalStr];
    customFieldFilters.value[fieldName] = { values: newValues };
};

// Check if a number value is selected
const isNumberValueSelected = (fieldName: string, valueInfo: NumberValueInfo): boolean => {
    const selected = getNumberValues(fieldName);
    return selected.includes(String(valueInfo.decimal));
};

// Check if number field should show value list (has unique_values)
const hasNumberValueList = (field: CustomFieldDefinition): boolean => {
    return field.type === 'number' && Array.isArray(field.unique_values) && field.unique_values.length > 0;
};

// Format a number for display in active filters (convert decimal to fraction if applicable)
const formatNumberForDisplay = (value: number | string): string => {
    const num = typeof value === 'string' ? parseFloat(value) : value;
    if (isNaN(num)) return String(value);
    const fraction = decimalToFraction(num);
    const decimalStr = String(num);
    if (fraction !== decimalStr && fraction !== '') {
        return fraction;
    }
    return decimalStr;
};

// Format custom field filter value for display in active filters
const formatCustomFieldDisplay = (fieldName: string, value: any): string => {
    if (typeof value === 'object' && value !== null) {
        // Check for values array (multiselect or number values)
        if ('values' in value && Array.isArray(value.values) && value.values.length > 0) {
            const values = value.values.map((v: string) => {
                const num = parseFloat(v);
                return !isNaN(num) ? formatNumberForDisplay(num) : v;
            });
            if (values.length <= 3) {
                return `${fieldName}: ${values.join(', ')}`;
            }
            return `${fieldName}: ${values.slice(0, 2).join(', ')} +${values.length - 2} more`;
        }
        // Check for range filter
        const min = value.min;
        const max = value.max;
        const minDisplay = min ? formatNumberForDisplay(parseFloat(min)) : min;
        const maxDisplay = max ? formatNumberForDisplay(parseFloat(max)) : max;
        if (min && max) {
            return `${fieldName}: ${minDisplay} - ${maxDisplay}`;
        } else if (min) {
            return `${fieldName}: ≥ ${minDisplay}`;
        } else if (max) {
            return `${fieldName}: ≤ ${maxDisplay}`;
        }
    } else if (value === 'true' || value === true) {
        return `${fieldName}: Yes`;
    } else if (value === 'false' || value === false) {
        return `${fieldName}: No`;
    } else if (value) {
        return `${fieldName}: ${value}`;
    }
    return fieldName;
};

// Check if custom field filter has an actual value to display
const hasCustomFieldValue = (value: any): boolean => {
    if (value === '' || value === null || value === undefined) return false;
    if (typeof value === 'object' && !Array.isArray(value)) {
        return Object.values(value).some(v =>
            v !== '' && v !== null && v !== undefined &&
            (!Array.isArray(v) || v.length > 0)
        );
    }
    return true;
};

// Navigate to item details
// Pass the current URL (with all filter query parameters) so the Show page can use it for the back button
const navigateToItem = (item: Item): void => {
    const currentUrl = window.location.pathname + window.location.search;
    router.visit(route('locations.items.show', [props.location.id, item.id]), {
        data: { returnUrl: currentUrl },
    });
};

// Navigate to create item page
// Pass the current URL (with all filter query parameters) so the user returns to the filtered index after creating
const navigateToCreate = (): void => {
    const currentUrl = window.location.pathname + window.location.search;
    router.visit(route('locations.items.create', props.location.id), {
        data: { returnUrl: currentUrl },
    });
};
</script>

<template>
    <Head :title="`Items - ${location.name}`" />

    <AuthenticatedLayout>
        <template #header>
            <div class="flex items-center justify-between">
                <div class="flex items-center gap-4">
                    <BackButton :href="route('locations.show', location.id)" aria-label="Back to location" />
                    <h2 class="text-xl font-semibold leading-tight text-gray-800">
                        Items - {{ location.name }}
                    </h2>
                </div>
                <!-- Desktop buttons (hidden on mobile) -->
                <div v-if="canManageInventory" class="hidden md:flex gap-2">
                    <a :href="exportUrl" class="inline-flex">
                        <SecondaryButton>
                            <svg class="h-4 w-4 mr-1" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M4 16v1a3 3 0 003 3h10a3 3 0 003-3v-1m-4-4l-4 4m0 0l-4-4m4 4V4" />
                            </svg>
                            Export
                        </SecondaryButton>
                    </a>
                    <Link :href="route('locations.items.import.index', location.id)">
                        <SecondaryButton>
                            <svg class="h-4 w-4 mr-1" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M4 16v1a3 3 0 003 3h10a3 3 0 003-3v-1m-4-8l-4-4m0 0L8 8m4-4v12" />
                            </svg>
                            Import
                        </SecondaryButton>
                    </Link>
                    <Link :href="route('locations.items.inventory.index', location.id)">
                        <SecondaryButton>
                            <svg class="h-4 w-4 mr-1" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 17v-6m4 6V7m4 10v-4M5 19h14a2 2 0 002-2V5a2 2 0 00-2-2H5a2 2 0 00-2 2v12a2 2 0 002 2z" />
                            </svg>
                            Perform Inventory
                        </SecondaryButton>
                    </Link>
                    <PrimaryButton @click="navigateToCreate">Create Item</PrimaryButton>
                </div>
            </div>
        </template>

        <PullToRefresh @refresh="handleRefresh">
            <div class="py-8">
                <div class="mx-auto max-w-7xl sm:px-6 lg:px-8">
                <!-- Mobile Action Buttons (visible only on mobile) -->
                <div v-if="canManageInventory" class="md:hidden mb-4 px-4 space-y-2">
                    <Link :href="route('locations.items.inventory.index', location.id)" class="block">
                        <SecondaryButton class="w-full justify-center min-h-[44px]">Perform Inventory</SecondaryButton>
                    </Link>
                    <PrimaryButton @click="navigateToCreate" class="w-full justify-center min-h-[44px]">Create Item</PrimaryButton>
                </div>

                <!-- Search and Filter Controls -->
                <div class="mb-4 px-4 sm:px-0">
                    <div class="flex flex-col sm:flex-row gap-3">
                        <!-- Search Input -->
                        <div class="flex-1 relative">
                            <div class="absolute inset-y-0 left-0 pl-3 flex items-center pointer-events-none">
                                <svg class="h-5 w-5 text-gray-500" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M21 21l-6-6m2-5a7 7 0 11-14 0 7 7 0 0114 0z" />
                                </svg>
                            </div>
                            <input
                                ref="searchInputRef"
                                v-model="searchQuery"
                                type="text"
                                placeholder="Search by name, SKU, notes, or vendor item number..."
                                class="block w-full pl-10 pr-3 py-2 border border-gray-500 rounded-md leading-5 bg-surface placeholder-gray-500 focus:outline-none focus:ring-1 focus:ring-brand-500 focus:border-brand-500 sm:text-sm"
                                :class="{ 'pr-20': isMobileDevice && searchQuery }"
                            />
                            <!-- Clear button -->
                            <button
                                v-if="searchQuery"
                                @click="searchQuery = ''"
                                type="button"
                                class="absolute inset-y-0 flex items-center text-gray-500 hover:text-gray-600"
                                :class="isMobileDevice ? 'right-12' : 'right-3'"
                                title="Clear search"
                            >
                                <svg class="h-5 w-5" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M6 18L18 6M6 6l12 12" />
                                </svg>
                            </button>
                            <!-- Barcode Scanner Button (mobile only) -->
                            <button
                                v-if="isMobileDevice"
                                @click="openBarcodeScanner"
                                type="button"
                                class="absolute inset-y-0 right-0 flex items-center pr-3 text-gray-500 hover:text-gray-600 min-h-[44px] min-w-[44px] justify-center"
                                title="Scan barcode"
                            >
                                <svg class="h-5 w-5" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 4v1m6 11h2m-6 0h-2v4m0-11v3m0 0h.01M12 12h4.01M16 20h4M4 12h4m12 0h.01M5 8h2a1 1 0 001-1V5a1 1 0 00-1-1H5a1 1 0 00-1 1v2a1 1 0 001 1zm12 0h2a1 1 0 001-1V5a1 1 0 00-1-1h-2a1 1 0 00-1 1v2a1 1 0 001 1zM5 20h2a1 1 0 001-1v-2a1 1 0 00-1-1H5a1 1 0 00-1 1v2a1 1 0 001 1z" />
                                </svg>
                            </button>
                        </div>

                        <!-- Filter Button -->
                        <button
                            @click="showFilters = !showFilters"
                            class="inline-flex items-center justify-center gap-2 px-4 py-2 min-h-[44px] border border-gray-300 rounded-md text-sm font-medium text-gray-700 bg-surface hover:bg-gray-50 active:bg-gray-100 whitespace-nowrap"
                        >
                            <svg class="h-5 w-5" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M3 4a1 1 0 011-1h16a1 1 0 011 1v2.586a1 1 0 01-.293.707l-6.414 6.414a1 1 0 00-.293.707V17l-4 4v-6.586a1 1 0 00-.293-.707L3.293 7.293A1 1 0 013 6.586V4z" />
                            </svg>
                            Filters
                            <span v-if="hasActiveFilters" class="bg-brand-100 text-brand-800 text-xs font-medium px-2 py-0.5 rounded-full">
                                Active
                            </span>
                        </button>
                    </div>

                    <!-- Barcode Error Banner -->
                    <div
                        v-if="barcodeError"
                        class="mt-3 px-4 py-2 bg-red-50 border border-red-200 rounded-md flex items-center justify-between"
                    >
                        <span class="text-sm text-red-fg">{{ barcodeError }}</span>
                        <button aria-label="Dismiss error"
                            @click="barcodeError = ''"
                            class="text-red-fg hover:text-red-800"
                        >
                            <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M6 18L18 6M6 6l12 12" />
                            </svg>
                        </button>
                    </div>
                </div>

                <!-- Item Count -->
                <div class="mb-3 px-4 sm:px-0 text-sm text-gray-600">
                    <span v-if="filteredCount !== totalCount">
                        Showing {{ filteredCount }} of {{ totalCount }} items
                    </span>
                    <span v-else>
                        {{ totalCount }} item{{ totalCount !== 1 ? 's' : '' }}
                    </span>
                </div>

                <!-- Filter Panel -->
                <div v-if="showFilters" class="mb-6 bg-surface rounded-lg shadow-sm border border-gray-200 p-4">
                    <div class="grid grid-cols-1 md:grid-cols-2 lg:grid-cols-3 gap-4">
                        <!-- Item Type Filter -->
                        <div>
                            <label class="block text-sm font-medium text-gray-700 mb-1">Item Type</label>
                            <select
                                v-model="consumableFilter"
                                class="w-full rounded-md border-gray-500 shadow-sm focus:border-brand-500 focus:ring-brand-500"
                            >
                                <option value="all">All Items</option>
                                <option value="true">Consumable</option>
                                <option value="false">Non-Consumable (Durable)</option>
                            </select>
                        </div>

                        <!-- Stock Status Filter -->
                        <div>
                            <label class="block text-sm font-medium text-gray-700 mb-1">Stock Status</label>
                            <label class="flex items-center gap-2 mt-2 cursor-pointer">
                                <input
                                    v-model="lowStockOnly"
                                    type="checkbox"
                                    class="rounded text-brand-600 shadow-sm focus:ring-brand-500"
                                />
                                <span class="text-sm text-gray-700">Low Stock Only</span>
                            </label>
                            <label class="flex items-center gap-2 mt-2 cursor-pointer">
                                <input
                                    v-model="lowAvailableStockOnly"
                                    type="checkbox"
                                    class="rounded text-brand-600 shadow-sm focus:ring-brand-500"
                                />
                                <span class="text-sm text-gray-700">Low Available Stock Only</span>
                            </label>
                            <label class="flex items-center gap-2 mt-2 cursor-pointer">
                                <input
                                    v-model="needsReviewOnly"
                                    type="checkbox"
                                    class="rounded text-brand-600 shadow-sm focus:ring-brand-500"
                                />
                                <span class="text-sm text-gray-700">Needs Review Only</span>
                            </label>
                            <label class="flex items-center gap-2 mt-2 cursor-pointer">
                                <input
                                    v-model="hideNoAvailable"
                                    type="checkbox"
                                    class="rounded text-brand-600 shadow-sm focus:ring-brand-500"
                                />
                                <span class="text-sm text-gray-700">Hide items with no available quantity</span>
                            </label>
                        </div>

                        <div>
                            <label for="inventory_age_filter" class="block text-sm font-medium text-gray-700 mb-1">Inventory Freshness</label>
                            <select
                                id="inventory_age_filter"
                                v-model="inventoryAgeFilter"
                                class="w-full rounded-md border-gray-500 shadow-sm focus:border-brand-500 focus:ring-brand-500"
                            >
                                <option value="">Any</option>
                                <option v-for="option in inventoryAgeOptions" :key="option.value" :value="option.value">
                                    {{ option.label }}
                                </option>
                            </select>
                        </div>

                        <!-- Categories Filter -->
                        <CategoryTreeSelect
                            :categories="categories"
                            v-model="selectedCategoryIds"
                            label="Categories"
                            :cascade-selection="false"
                        />

                        <!-- Vendors Filter -->
                        <div v-if="vendors.length > 0">
                            <label class="block text-sm font-medium text-gray-700 mb-1">Vendors</label>
                            <div class="max-h-40 overflow-y-auto border border-gray-300 rounded-md p-2 bg-surface">
                                <label
                                    v-for="vendor in vendors"
                                    :key="vendor.id"
                                    class="flex items-center gap-2 py-1 hover:bg-gray-50 cursor-pointer"
                                >
                                    <input
                                        type="checkbox"
                                        :checked="selectedVendorIds.includes(vendor.id)"
                                        @change="toggleVendor(vendor.id)"
                                        class="rounded text-brand-600 focus:ring-brand-500"
                                    />
                                    <span class="text-sm text-gray-700">{{ vendor.name }}</span>
                                </label>
                            </div>
                        </div>

                        <!-- Storage Locations Filter -->
                        <div>
                            <label class="block text-sm font-medium text-gray-700 mb-1">Storage Locations</label>
                            <label class="flex items-center gap-2 mb-2 cursor-pointer">
                                <input v-model="noStorageLocation" type="checkbox" class="rounded text-brand-600 shadow-sm focus:ring-brand-500" />
                                <span class="text-sm text-gray-700">No storage location</span>
                            </label>
                            <div v-if="storageLocations && storageLocations.length > 0 && storageLocationMode !== 'freeform'" class="max-h-48 overflow-y-auto border border-gray-300 rounded-md p-2 bg-surface">
                                <!-- Level 1: Root storage locations -->
                                <div v-for="loc in storageLocations" :key="loc.id">
                                    <div class="flex items-center py-1 hover:bg-gray-50 rounded px-1">
                                        <button
                                            v-if="hasStorageLocationChildren(loc)"
                                            type="button"
                                            @click="toggleStorageLocationExpand(loc.id)"
                                            :aria-label="`${isStorageLocationExpanded(loc.id) ? 'Collapse' : 'Expand'} ${loc.name}`"
                                            :aria-expanded="isStorageLocationExpanded(loc.id)"
                                            class="mr-1 p-1 rounded text-gray-500 hover:text-gray-600 focus:outline-none focus-visible:ring-2 focus-visible:ring-brand-500"
                                        >
                                            <svg class="w-4 h-4 transition-transform" :class="{ 'rotate-90': isStorageLocationExpanded(loc.id) }" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 5l7 7-7 7" />
                                            </svg>
                                        </button>
                                        <span v-else class="w-6 mr-1"></span>
                                        <label class="flex items-center cursor-pointer flex-1">
                                            <input
                                                type="checkbox"
                                                :checked="isStorageLocationSelected(loc.id)"
                                                @change="toggleStorageLocation(loc.id)"
                                                class="rounded text-brand-600 focus:ring-brand-500"
                                            />
                                            <span class="ml-2 text-sm text-gray-700">{{ loc.name }}</span>
                                            <span v-if="hasStorageLocationChildren(loc)" class="ml-1 text-xs text-gray-500">({{ loc.children?.length }})</span>
                                        </label>
                                    </div>
                                    <!-- Level 2: Children -->
                                    <div v-if="hasStorageLocationChildren(loc) && isStorageLocationExpanded(loc.id)" class="ml-5 border-l border-gray-200 pl-3">
                                        <div v-for="child in loc.children" :key="child.id">
                                            <div class="flex items-center py-1 hover:bg-gray-50 rounded px-1">
                                                <button
                                                    v-if="hasStorageLocationChildren(child)"
                                                    type="button"
                                                    @click="toggleStorageLocationExpand(child.id)"
                                                    :aria-label="`${isStorageLocationExpanded(child.id) ? 'Collapse' : 'Expand'} ${child.name}`"
                                                    :aria-expanded="isStorageLocationExpanded(child.id)"
                                                    class="mr-1 p-1 rounded text-gray-500 hover:text-gray-600 focus:outline-none focus-visible:ring-2 focus-visible:ring-brand-500"
                                                >
                                                    <svg class="w-4 h-4 transition-transform" :class="{ 'rotate-90': isStorageLocationExpanded(child.id) }" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 5l7 7-7 7" />
                                                    </svg>
                                                </button>
                                                <span v-else class="w-6 mr-1"></span>
                                                <label class="flex items-center cursor-pointer flex-1">
                                                    <input
                                                        type="checkbox"
                                                        :checked="isStorageLocationSelected(child.id)"
                                                        @change="toggleStorageLocation(child.id)"
                                                        class="rounded text-brand-600 focus:ring-brand-500"
                                                    />
                                                    <span class="ml-2 text-sm text-gray-600">{{ child.name }}</span>
                                                    <span v-if="hasStorageLocationChildren(child)" class="ml-1 text-xs text-gray-500">({{ child.children?.length }})</span>
                                                </label>
                                            </div>
                                            <!-- Level 3: Grandchildren -->
                                            <div v-if="hasStorageLocationChildren(child) && isStorageLocationExpanded(child.id)" class="ml-5 border-l border-gray-200 pl-3">
                                                <div v-for="grandchild in child.children" :key="grandchild.id">
                                                    <div class="flex items-center py-1 hover:bg-gray-50 rounded px-1">
                                                        <button
                                                            v-if="hasStorageLocationChildren(grandchild)"
                                                            type="button"
                                                            @click="toggleStorageLocationExpand(grandchild.id)"
                                                            :aria-label="`${isStorageLocationExpanded(grandchild.id) ? 'Collapse' : 'Expand'} ${grandchild.name}`"
                                                            :aria-expanded="isStorageLocationExpanded(grandchild.id)"
                                                            class="mr-1 p-1 rounded text-gray-500 hover:text-gray-600 focus:outline-none focus-visible:ring-2 focus-visible:ring-brand-500"
                                                        >
                                                            <svg class="w-4 h-4 transition-transform" :class="{ 'rotate-90': isStorageLocationExpanded(grandchild.id) }" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 5l7 7-7 7" />
                                                            </svg>
                                                        </button>
                                                        <span v-else class="w-6 mr-1"></span>
                                                        <label class="flex items-center cursor-pointer flex-1">
                                                            <input
                                                                type="checkbox"
                                                                :checked="isStorageLocationSelected(grandchild.id)"
                                                                @change="toggleStorageLocation(grandchild.id)"
                                                                class="rounded text-brand-600 focus:ring-brand-500"
                                                            />
                                                            <span class="ml-2 text-sm text-gray-500">{{ grandchild.name }}</span>
                                                            <span v-if="hasStorageLocationChildren(grandchild)" class="ml-1 text-xs text-gray-500">({{ grandchild.children?.length }})</span>
                                                        </label>
                                                    </div>
                                                    <!-- Level 4: Great-grandchildren -->
                                                    <div v-if="hasStorageLocationChildren(grandchild) && isStorageLocationExpanded(grandchild.id)" class="ml-5 border-l border-gray-200 pl-3">
                                                        <div v-for="greatgrandchild in grandchild.children" :key="greatgrandchild.id">
                                                            <div class="flex items-center py-1 hover:bg-gray-50 rounded px-1">
                                                                <button
                                                                    v-if="hasStorageLocationChildren(greatgrandchild)"
                                                                    type="button"
                                                                    @click="toggleStorageLocationExpand(greatgrandchild.id)"
                                                                    :aria-label="`${isStorageLocationExpanded(greatgrandchild.id) ? 'Collapse' : 'Expand'} ${greatgrandchild.name}`"
                                                                    :aria-expanded="isStorageLocationExpanded(greatgrandchild.id)"
                                                                    class="mr-1 p-1 rounded text-gray-500 hover:text-gray-600 focus:outline-none focus-visible:ring-2 focus-visible:ring-brand-500"
                                                                >
                                                                    <svg class="w-4 h-4 transition-transform" :class="{ 'rotate-90': isStorageLocationExpanded(greatgrandchild.id) }" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                                                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 5l7 7-7 7" />
                                                                    </svg>
                                                                </button>
                                                                <span v-else class="w-6 mr-1"></span>
                                                                <label class="flex items-center cursor-pointer flex-1">
                                                                    <input
                                                                        type="checkbox"
                                                                        :checked="isStorageLocationSelected(greatgrandchild.id)"
                                                                        @change="toggleStorageLocation(greatgrandchild.id)"
                                                                        class="rounded text-brand-600 focus:ring-brand-500"
                                                                    />
                                                                    <span class="ml-2 text-sm text-gray-500">{{ greatgrandchild.name }}</span>
                                                                    <span v-if="hasStorageLocationChildren(greatgrandchild)" class="ml-1 text-xs text-gray-500">({{ greatgrandchild.children?.length }})</span>
                                                                </label>
                                                            </div>
                                                            <!-- Level 5: Great-great-grandchildren -->
                                                            <div v-if="hasStorageLocationChildren(greatgrandchild) && isStorageLocationExpanded(greatgrandchild.id)" class="ml-5 border-l border-gray-200 pl-3">
                                                                <div v-for="ggrandchild in greatgrandchild.children" :key="ggrandchild.id">
                                                                    <div class="flex items-center py-1 hover:bg-gray-50 rounded px-1">
                                                                        <span class="w-6 mr-1"></span>
                                                                        <label class="flex items-center cursor-pointer flex-1">
                                                                            <input
                                                                                type="checkbox"
                                                                                :checked="isStorageLocationSelected(ggrandchild.id)"
                                                                                @change="toggleStorageLocation(ggrandchild.id)"
                                                                                class="rounded text-brand-600 focus:ring-brand-500"
                                                                            />
                                                                            <span class="ml-2 text-sm text-gray-500">{{ ggrandchild.name }}</span>
                                                                        </label>
                                                                    </div>
                                                                </div>
                                                            </div>
                                                        </div>
                                                    </div>
                                                </div>
                                            </div>
                                        </div>
                                    </div>
                                </div>
                            </div>
                        </div>

                        <!-- Custom Field Filters -->
                        <template v-for="field in customFieldDefinitions" :key="field.name">
                            <div>
                                <label class="block text-sm font-medium text-gray-700 mb-1">{{ field.name }}</label>

                                <!-- Text field with autocomplete -->
                                <AutocompleteInput
                                    v-if="field.type === 'text'"
                                    :model-value="String(getCustomFieldValue(field.name) || '')"
                                    @update:model-value="setCustomFieldValue(field.name, $event)"
                                    :suggestions="field.filtered_text_values || []"
                                    :placeholder="`Search ${field.name}...`"
                                />

                                <!-- Number field with value list (few unique values) -->
                                <div v-else-if="field.type === 'number' && hasNumberValueList(field)" class="max-h-40 overflow-y-auto border border-gray-300 rounded-md p-2 bg-surface">
                                    <label
                                        v-for="valueInfo in field.unique_values"
                                        :key="valueInfo.decimal"
                                        class="flex items-center gap-2 py-1 hover:bg-gray-50 cursor-pointer"
                                    >
                                        <input
                                            type="checkbox"
                                            :checked="isNumberValueSelected(field.name, valueInfo)"
                                            @change="toggleNumberValue(field.name, valueInfo)"
                                            class="rounded text-brand-600 focus:ring-brand-500"
                                        />
                                        <span class="text-sm text-gray-700">{{ valueInfo.display }}</span>
                                    </label>
                                </div>

                                <!-- Number field (range) - for many unique values -->
                                <div v-else-if="field.type === 'number'" class="flex gap-2">
                                    <input
                                        type="number"
                                        :value="getRangeValue(field.name, 'min')"
                                        @input="setRangeValue(field.name, 'min', ($event.target as HTMLInputElement).value)"
                                        placeholder="Min"
                                        class="w-1/2 rounded-md border-gray-500 shadow-sm focus:border-brand-500 focus:ring-brand-500"
                                    />
                                    <input
                                        type="number"
                                        :value="getRangeValue(field.name, 'max')"
                                        @input="setRangeValue(field.name, 'max', ($event.target as HTMLInputElement).value)"
                                        placeholder="Max"
                                        class="w-1/2 rounded-md border-gray-500 shadow-sm focus:border-brand-500 focus:ring-brand-500"
                                    />
                                </div>

                                <!-- Date field (range) -->
                                <div v-else-if="field.type === 'date'" class="flex gap-2">
                                    <input
                                        type="date"
                                        :value="getRangeValue(field.name, 'min')"
                                        @input="setRangeValue(field.name, 'min', ($event.target as HTMLInputElement).value)"
                                        class="w-1/2 rounded-md border-gray-500 shadow-sm focus:border-brand-500 focus:ring-brand-500"
                                    />
                                    <input
                                        type="date"
                                        :value="getRangeValue(field.name, 'max')"
                                        @input="setRangeValue(field.name, 'max', ($event.target as HTMLInputElement).value)"
                                        class="w-1/2 rounded-md border-gray-500 shadow-sm focus:border-brand-500 focus:ring-brand-500"
                                    />
                                </div>

                                <!-- Boolean field -->
                                <select
                                    v-else-if="field.type === 'boolean'"
                                    :value="getCustomFieldValue(field.name)"
                                    @change="setCustomFieldValue(field.name, ($event.target as HTMLSelectElement).value)"
                                    class="w-full rounded-md border-gray-500 shadow-sm focus:border-brand-500 focus:ring-brand-500"
                                >
                                    <option value="">Any</option>
                                    <option value="true">Yes</option>
                                    <option value="false">No</option>
                                </select>

                                <!-- Select field -->
                                <select
                                    v-else-if="field.type === 'select'"
                                    :value="getCustomFieldValue(field.name)"
                                    @change="setCustomFieldValue(field.name, ($event.target as HTMLSelectElement).value)"
                                    class="w-full rounded-md border-gray-500 shadow-sm focus:border-brand-500 focus:ring-brand-500"
                                >
                                    <option value="">Any</option>
                                    <option v-for="option in (field.filtered_options || field.options)" :key="option" :value="option">
                                        {{ option }}
                                    </option>
                                </select>

                                <!-- Multiselect field -->
                                <div v-else-if="field.type === 'multiselect'" class="max-h-32 overflow-y-auto border border-gray-300 rounded-md p-2 bg-surface">
                                    <label
                                        v-for="option in (field.filtered_options || field.options)"
                                        :key="option"
                                        class="flex items-center gap-2 py-1 hover:bg-gray-50 cursor-pointer"
                                    >
                                        <input
                                            type="checkbox"
                                            :checked="getMultiselectValues(field.name).includes(option)"
                                            @change="toggleMultiselectOption(field.name, option)"
                                            class="rounded text-brand-600 focus:ring-brand-500"
                                        />
                                        <span class="text-sm text-gray-700">{{ option }}</span>
                                    </label>
                                </div>
                            </div>
                        </template>
                    </div>
                </div>

                <!-- Active Filters Display -->
                <div v-if="hasActiveFilters || hideNoAvailable" class="mb-4 flex flex-wrap items-center gap-2 px-4 sm:px-0">
                    <span class="text-sm text-gray-500">Active filters:</span>

                    <span v-if="lowStockOnly" class="inline-flex items-center gap-1 px-2 py-1 rounded-full text-xs font-medium bg-red-100 text-red-800">
                        Low Stock
                        <button @click="removeFilter('low_stock')" class="hover:text-red-800">×</button>
                    </span>

                    <span v-if="lowAvailableStockOnly" class="inline-flex items-center gap-1 px-2 py-1 rounded-full text-xs font-medium bg-red-100 text-red-800">
                        Low Available Stock
                        <button @click="removeFilter('low_available_stock')" class="hover:text-red-800">×</button>
                    </span>

                    <span v-if="needsReviewOnly" class="inline-flex items-center gap-1 px-2 py-1 rounded-full text-xs font-medium bg-amber-100 text-amber-800">
                        Needs Review
                        <button @click="removeFilter('needs_review')" class="hover:text-amber-800">×</button>
                    </span>

                    <span v-if="hideNoAvailable" class="inline-flex items-center gap-1 px-2 py-1 rounded-full text-xs font-medium bg-orange-100 text-orange-800">
                        Hiding items with no available quantity
                        <button @click="removeFilter('hide_no_available')" class="hover:text-orange-800">×</button>
                    </span>

                    <span v-if="inventoryAgeFilter" class="inline-flex items-center gap-1 px-2 py-1 rounded-full text-xs font-medium bg-cyan-100 text-cyan-800">
                        Inventory {{ getInventoryAgeLabel(inventoryAgeFilter).toLowerCase() }}
                        <button @click="removeFilter('inventory_age')" class="hover:text-cyan-800">×</button>
                    </span>

                    <span v-if="consumableFilter !== 'all'" class="inline-flex items-center gap-1 px-2 py-1 rounded-full text-xs font-medium bg-green-100 text-green-800">
                        {{ consumableFilter === 'true' ? 'Consumable' : 'Non-Consumable' }}
                        <button @click="removeFilter('consumable')" class="hover:text-green-800">×</button>
                    </span>

                    <span v-for="catId in selectedCategoryIds" :key="`cat-${catId}`" class="inline-flex items-center gap-1 px-2 py-1 rounded-full text-xs font-medium bg-blue-100 text-blue-800">
                        {{ getCategoryName(catId) }}
                        <button @click="removeFilter('category', catId)" class="hover:text-blue-800">×</button>
                    </span>

                    <span v-for="vendorId in selectedVendorIds" :key="`vendor-${vendorId}`" class="inline-flex items-center gap-1 px-2 py-1 rounded-full text-xs font-medium bg-purple-100 text-purple-800">
                        {{ getVendorName(vendorId) }}
                        <button @click="removeFilter('vendor', vendorId)" class="hover:text-purple-800">×</button>
                    </span>

                    <span v-if="noStorageLocation" class="inline-flex items-center gap-1 px-2 py-1 rounded-full text-xs font-medium bg-teal-100 text-teal-800">
                        No storage location <button @click="removeFilter('no_storage_location')" class="hover:text-teal-800">×</button>
                    </span>
                    <span v-for="locId in selectedStorageLocationIds" :key="`loc-${locId}`" class="inline-flex items-center gap-1 px-2 py-1 rounded-full text-xs font-medium bg-teal-100 text-teal-800">
                        {{ getStorageLocationPath(locId) }}
                        <button @click="removeFilter('storage_location', locId)" class="hover:text-teal-800">×</button>
                    </span>

                    <template v-for="(value, key) in customFieldFilters" :key="`cf-${key}`">
                        <span v-if="hasCustomFieldValue(value)" class="inline-flex items-center gap-1 px-2 py-1 rounded-full text-xs font-medium bg-yellow-100 text-yellow-800">
                            {{ formatCustomFieldDisplay(String(key), value) }}
                            <button @click="removeFilter('custom_field', key)" class="hover:text-yellow-800">×</button>
                        </span>
                    </template>

                    <button @click="clearAllFilters" class="text-sm text-gray-500 hover:text-gray-700 underline">
                        Clear all
                    </button>
                </div>

                <div class="overflow-hidden bg-surface shadow-sm sm:rounded-lg">
                    <div class="p-6">
                        <div v-if="items.data.length === 0" class="text-center py-12">
                            <svg class="mx-auto h-12 w-12 text-gray-500" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M20 7l-8-4-8 4m16 0l-8 4m8-4v10l-8 4m0-10L4 7m8 4v10M4 7v10l8 4" />
                            </svg>
                            <h3 class="mt-2 text-sm font-medium text-gray-900">
                                {{ hasActiveFilters ? 'No items match your filters' : 'No items' }}
                            </h3>
                            <p class="mt-1 text-sm text-gray-500">
                                <template v-if="hasActiveFilters">
                                    Try adjusting your filters or <button @click="clearAllFilters" class="text-link hover:text-brand-800 underline">clear all filters</button>.
                                </template>
                                <template v-else>
                                    {{ canManageInventory ? 'Get started by creating a new item.' : 'No items have been added to this location yet.' }}
                                </template>
                            </p>
                            <div v-if="canManageInventory && !hasActiveFilters" class="mt-6">
                                <PrimaryButton @click="navigateToCreate">Create Item</PrimaryButton>
                            </div>
                        </div>

                        <div v-else>
                            <!-- Desktop Table View (hidden below 1024px to prevent horizontal scroll on tablets) -->
                            <div class="hidden lg:block overflow-x-auto">
                                <table class="min-w-full divide-y divide-gray-200">
                                    <thead class="bg-gray-50">
                                        <tr>
                                            <th class="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">Item</th>
                                            <th class="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">SKU</th>
                                            <th class="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">Categories</th>
                                            <th class="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">Quantity</th>
                                            <th class="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">Available</th>
                                            <th class="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">Price</th>
                                            <th class="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">Type</th>
                                        </tr>
                                    </thead>
                                    <tbody class="bg-surface divide-y divide-gray-200">
                                        <tr
                                            v-for="item in items.data"
                                            :key="item.id"
                                            @click="navigateToItem(item)"
                                            class="cursor-pointer hover:bg-gray-50 transition-colors"
                                        >
                                            <td class="px-6 py-4 max-w-xs">
                                                <span class="text-sm font-medium text-link">
                                                    {{ item.name }}
                                                </span>
                                                <span
                                                    v-if="item.needs_review"
                                                    class="ml-2 inline-flex items-center px-2 py-0.5 rounded-full text-xs font-medium bg-amber-100 text-amber-800"
                                                    :title="item.review_note || 'Flagged for review'"
                                                >Needs review</span>
                                            </td>
                                            <td class="px-6 py-4 whitespace-nowrap text-sm text-gray-500">{{ item.sku || '—' }}</td>
                                            <td class="px-6 py-4">
                                                <div v-if="item.categories && item.categories.length > 0" class="flex flex-wrap gap-1">
                                                    <span
                                                        v-for="cat in item.categories"
                                                        :key="cat.id"
                                                        class="inline-flex items-center px-2 py-0.5 rounded text-xs font-medium bg-blue-100 text-blue-800"
                                                        :title="getCategoryFullPath(cat.id)"
                                                    >
                                                        {{ cat.name }}
                                                    </span>
                                                </div>
                                                <span v-else class="text-sm text-gray-500">—</span>
                                            </td>
                                            <td class="px-6 py-4 whitespace-nowrap">
                                                <span :class="['text-sm', item.restock_threshold !== null && item.quantity_on_hand <= item.restock_threshold ? 'text-red-fg font-semibold' : 'text-gray-900']">
                                                    {{ item.quantity_on_hand }}
                                                </span>
                                            </td>
                                            <td class="px-6 py-4 whitespace-nowrap text-sm text-gray-900">
                                                {{ item.available_quantity }}
                                            </td>
                                            <td class="px-6 py-4 whitespace-nowrap text-sm text-gray-900">
                                                <template v-if="item.price !== null">{{ formatUnitPrice(item.price) }}</template>
                                                <span v-else class="text-gray-500">—</span>
                                            </td>
                                            <td class="px-6 py-4 whitespace-nowrap text-sm text-gray-500">{{ item.consumable ? 'Consumable' : 'Durable' }}</td>
                                        </tr>
                                    </tbody>
                                </table>
                            </div>

                            <!-- Mobile Card View (visible below 1024px for mobile and tablet devices) -->
                            <div class="lg:hidden space-y-4">
                                <div
                                    v-for="item in items.data"
                                    :key="item.id"
                                    @click="navigateToItem(item)"
                                    class="bg-surface border border-gray-200 rounded-lg p-4 cursor-pointer hover:shadow-md transition-shadow active:bg-gray-50 relative"
                                >
                                    <!-- Header with Item Name and Navigation Arrow -->
                                    <div class="flex items-start justify-between mb-3">
                                        <div class="flex-1 min-w-0 pr-8">
                                            <h3 class="text-sm font-semibold text-link truncate">
                                                {{ item.name }}
                                            </h3>
                                            <span
                                                v-if="item.needs_review"
                                                class="mt-1 inline-flex items-center px-2 py-0.5 rounded-full text-xs font-medium bg-amber-100 text-amber-800"
                                                :title="item.review_note || 'Flagged for review'"
                                            >Needs review</span>
                                            <p v-if="item.sku" class="text-xs text-gray-500 mt-1">
                                                SKU: {{ item.sku }}
                                            </p>
                                        </div>
                                        <!-- Navigation Arrow (top-right) -->
                                        <div class="absolute top-4 right-4 flex-shrink-0">
                                            <svg class="h-6 w-6 text-gray-500" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 5l7 7-7 7" />
                                            </svg>
                                        </div>
                                    </div>

                                    <!-- Categories -->
                                    <div v-if="item.categories && item.categories.length > 0" class="mb-3">
                                        <div class="flex flex-wrap gap-1">
                                            <span
                                                v-for="cat in item.categories"
                                                :key="cat.id"
                                                class="inline-flex items-center px-2 py-0.5 rounded text-xs font-medium bg-blue-100 text-blue-800"
                                                :title="getCategoryFullPath(cat.id)"
                                            >
                                                {{ cat.name }}
                                            </span>
                                        </div>
                                    </div>

                                    <!-- Details Grid -->
                                    <div class="grid grid-cols-2 gap-3 text-sm">
                                        <div>
                                            <span class="text-gray-500 text-xs">Quantity</span>
                                            <p :class="['font-medium', item.restock_threshold !== null && item.quantity_on_hand <= item.restock_threshold ? 'text-red-fg font-semibold' : 'text-gray-900']">
                                                {{ item.quantity_on_hand }}
                                            </p>
                                        </div>
                                        <div>
                                            <span class="text-gray-500 text-xs">Available</span>
                                            <p class="font-medium text-gray-900">
                                                {{ item.available_quantity }}
                                            </p>
                                        </div>
                                        <div>
                                            <span class="text-gray-500 text-xs">Price</span>
                                            <p class="font-medium text-gray-900">
                                                <template v-if="item.price !== null">{{ formatUnitPrice(item.price) }}</template>
                                                <span v-else class="text-gray-500">—</span>
                                            </p>
                                        </div>
                                        <div>
                                            <span class="text-gray-500 text-xs">Type</span>
                                            <p class="font-medium text-gray-900">{{ item.consumable ? 'Consumable' : 'Durable' }}</p>
                                        </div>
                                    </div>
                                </div>
                            </div>

                            <!-- Pagination -->
                            <div v-if="items.last_page > 1" class="mt-4 flex justify-center px-4 sm:px-0">
                                <nav class="relative z-0 inline-flex rounded-md shadow-sm -space-x-px" aria-label="Pagination">
                                    <template v-for="(link, index) in items.links" :key="index">
                                        <Link
                                            v-if="link.url"
                                            :href="link.url"
                                            :class="[
                                                'relative inline-flex items-center px-3 sm:px-4 py-2 min-h-[44px] border text-sm font-medium',
                                                link.active
                                                    ? 'z-10 bg-brand-50 border-brand-500 text-link'
                                                    : 'bg-surface border-gray-300 text-gray-500 hover:bg-gray-50 active:bg-gray-100',
                                                index === 0 ? 'rounded-l-md' : '',
                                                index === items.links.length - 1 ? 'rounded-r-md' : ''
                                            ]"
                                            v-html="link.label"
                                            preserve-state
                                        />
                                        <span
                                            v-else
                                            :class="[
                                                'relative inline-flex items-center px-3 sm:px-4 py-2 min-h-[44px] border border-gray-300 bg-surface text-sm font-medium text-gray-500',
                                                index === 0 ? 'rounded-l-md' : '',
                                                index === items.links.length - 1 ? 'rounded-r-md' : ''
                                            ]"
                                            v-html="link.label"
                                        />
                                    </template>
                                </nav>
                            </div>
                        </div>
                    </div>
                </div>
                </div>
            </div>
        </PullToRefresh>

        <!-- Barcode Scanner -->
        <BarcodeScanner
            v-if="showBarcodeScanner"
            @scanned="handleBarcodeScan"
            @error="handleBarcodeError"
            @close="closeBarcodeScanner"
        />
    </AuthenticatedLayout>
</template>
