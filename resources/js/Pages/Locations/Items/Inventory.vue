<script setup lang="ts">
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import { Head, Link, router } from '@inertiajs/vue3';
import BackButton from '@/Components/BackButton.vue';
import PrimaryButton from '@/Components/PrimaryButton.vue';
import CategoryTreeSelect, { type CategoryWithHierarchy } from '@/Components/CategoryTreeSelect.vue';
import AutocompleteInput from '@/Components/AutocompleteInput.vue';
import PullToRefresh from '@/Components/PullToRefresh.vue';
import { computed, nextTick, onBeforeUnmount, onMounted, ref, watch } from 'vue';
import { decimalToFraction } from '@/Utils/fractionUtils';

interface ItemCategory {
    id: number;
    name: string;
}

interface ItemStorageLocation {
    id: number;
    path: string;
    pivot?: { quantity: number };
}

interface Item {
    id: number;
    name: string;
    sku: string | null;
    quantity_on_hand: number;
    available_quantity: number;
    checked_out_quantity: number;
    storage_location_display: string | null;
    quantity_split_by_location: boolean;
    storage_locations?: ItemStorageLocation[];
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
    path?: string;
    depth?: number;
    children?: StorageLocationNode[];
}

interface FlattenedStorageLocation extends StorageLocationNode {
    path: string;
    depth: number;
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
    filtered_options?: string[];
    filtered_text_values?: string[];
    sort_order?: number;
    unique_values?: NumberValueInfo[];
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

const searchQuery = ref(props.filters.search || '');
const lowStockOnly = ref(props.filters.low_stock || false);
const lowAvailableStockOnly = ref(props.filters.low_available_stock || false);
const hideNoAvailable = ref(props.filters.hide_no_available ?? false);
const needsReviewOnly = ref(props.filters.needs_review === true || props.filters.needs_review === 'true' || props.filters.needs_review === '1');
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
const expandedStorageLocationIds = ref<Set<number>>(new Set());
const searchInputRef = ref<HTMLInputElement | null>(null);
const countedQuantities = ref<Record<number, string>>({});
// Per-(item, storage location) counted quantities, only used for split items: { itemId: { storageLocationId: value } }
const locationCountedQuantities = ref<Record<number, Record<number, string>>>({});
// Items flagged for later review during this count: { itemId: note }
const reviewFlags = ref<Record<number, string>>({});
const isSaving = ref(false);

const isFlaggedForReview = (itemId: number) => Object.prototype.hasOwnProperty.call(reviewFlags.value, itemId);

const toggleReviewFlag = (itemId: number) => {
    if (isFlaggedForReview(itemId)) {
        const next = { ...reviewFlags.value };
        delete next[itemId];
        reviewFlags.value = next;
    } else {
        reviewFlags.value = { ...reviewFlags.value, [itemId]: '' };
    }
};

let debounceTimer: ReturnType<typeof setTimeout> | null = null;

// Ensure every split item has a (reactive) per-location bucket ready before the
// inputs below try to v-model into it, so we never have to mutate state mid-render.
watch(
    () => props.items.data,
    (items) => {
        for (const item of items) {
            if (item.quantity_split_by_location && !locationCountedQuantities.value[item.id]) {
                locationCountedQuantities.value[item.id] = {};
            }
        }
    },
    { immediate: true },
);

const flattenedStorageLocations = computed(() => {
    const result: FlattenedStorageLocation[] = [];
    const flatten = (nodes: StorageLocationNode[], parentPath = '', depth = 0) => {
        for (const node of nodes) {
            const nodePath = node.path || (parentPath ? `${parentPath} > ${node.name}` : node.name);
            const nodeDepth = node.depth ?? depth;

            result.push({
                ...node,
                path: nodePath,
                depth: nodeDepth,
            });

            if (node.children && node.children.length > 0) {
                flatten(node.children, nodePath, nodeDepth + 1);
            }
        }
    };
    flatten(props.storageLocations ?? []);
    return result;
});

const draftCounts = computed(() => {
    const counts: Record<number, number> = {};
    for (const [itemId, value] of Object.entries(countedQuantities.value)) {
        if (value !== '' && value !== null && value !== undefined) {
            counts[Number(itemId)] = Number(value);
        }
    }
    return counts;
});

const draftLocationCounts = computed(() => {
    const counts: Record<number, Record<number, number>> = {};
    for (const [itemId, perLocation] of Object.entries(locationCountedQuantities.value)) {
        const entries: Record<number, number> = {};
        for (const [storageLocationId, value] of Object.entries(perLocation)) {
            if (value !== '' && value !== null && value !== undefined) {
                entries[Number(storageLocationId)] = Number(value);
            }
        }
        if (Object.keys(entries).length > 0) {
            counts[Number(itemId)] = entries;
        }
    }
    return counts;
});

const draftCountTotal = computed(() => Object.keys(draftCounts.value).length + Object.keys(draftLocationCounts.value).length);
const draftFlagTotal = computed(() => Object.keys(reviewFlags.value).length);
const canSave = computed(() => (draftCountTotal.value > 0 || draftFlagTotal.value > 0) && !isSaving.value);
const hasUnsavedCounts = computed(() => draftCountTotal.value > 0 || draftFlagTotal.value > 0);
const unsavedCountsMessage = 'You have entered inventory counts or review flags that have not been saved. Leave this page without saving?';

const isInventoryPageUrl = (url: URL) => {
    if (typeof window === 'undefined') return true;

    return url.pathname === new URL(route('locations.items.inventory.index', props.location.id), window.location.origin).pathname;
};

const confirmDiscardUnsavedCounts = () => {
    return !hasUnsavedCounts.value || window.confirm(unsavedCountsMessage);
};

const buildFilterParams = () => {
    const params: Record<string, any> = {};
    const trimmedSearch = searchQuery.value.trim();

    if (trimmedSearch) params.search = trimmedSearch;
    if (lowStockOnly.value) params.low_stock = true;
    if (lowAvailableStockOnly.value) params.low_available_stock = true;
    if (needsReviewOnly.value) params.needs_review = true;
    params.hide_no_available = hideNoAvailable.value;
    if (inventoryAgeFilter.value) params.inventory_age = inventoryAgeFilter.value;
    if (consumableFilter.value !== 'all') params.consumable = consumableFilter.value;
    if (selectedCategoryIds.value.length > 0) params.category_ids = selectedCategoryIds.value;
    if (selectedVendorIds.value.length > 0) params.vendor_ids = selectedVendorIds.value;
    if (selectedStorageLocationIds.value.length > 0) params.storage_location_ids = selectedStorageLocationIds.value;
    if (noStorageLocation.value) params.no_storage_location = true;

    const activeCustomFields: CustomFieldFilters = {};
    for (const [key, value] of Object.entries(customFieldFilters.value)) {
        if (value !== '' && value !== null && value !== undefined) {
            if (typeof value === 'object' && !Array.isArray(value)) {
                const hasValue = Object.values(value).some(v =>
                    v !== '' && v !== null && v !== undefined &&
                    (!Array.isArray(v) || v.length > 0)
                );
                if (hasValue) activeCustomFields[key] = value;
            } else {
                activeCustomFields[key] = value;
            }
        }
    }
    if (Object.keys(activeCustomFields).length > 0) {
        params.custom_fields = activeCustomFields;
    }

    return params;
};

const applyFilters = (immediate = false) => {
    if (debounceTimer) clearTimeout(debounceTimer);

    const doApply = () => {
        const wasSearchFocused = document.activeElement === searchInputRef.value;

        router.get(route('locations.items.inventory.index', props.location.id), buildFilterParams(), {
            preserveScroll: true,
            preserveState: true,
            replace: true,
            only: ['items', 'filters', 'filteredCount', 'categories', 'vendors', 'storageLocations', 'customFieldDefinitions'],
            onFinish: () => {
                if (wasSearchFocused) {
                    nextTick(() => searchInputRef.value?.focus());
                }
            },
        });
    };

    if (immediate) {
        doApply();
    } else {
        debounceTimer = setTimeout(doApply, 500);
    }
};

watch(searchQuery, () => applyFilters(false));
watch([lowStockOnly, lowAvailableStockOnly, needsReviewOnly, hideNoAvailable, inventoryAgeFilter, consumableFilter, selectedCategoryIds, selectedVendorIds, selectedStorageLocationIds, noStorageLocation], () => {
    applyFilters(true);
}, { deep: true });
watch(customFieldFilters, () => applyFilters(false), { deep: true });

onMounted(() => {
    if (searchQuery.value) {
        nextTick(() => {
            searchInputRef.value?.scrollIntoView({ behavior: 'smooth', block: 'center' });
            searchInputRef.value?.focus();
        });
    }
});

const removeBeforeVisitListener = router.on('before', (event) => {
    if (isInventoryPageUrl(event.detail.visit.url) || confirmDiscardUnsavedCounts()) {
        return;
    }

    event.preventDefault();
});

const handleBeforeUnload = (event: BeforeUnloadEvent) => {
    if (!hasUnsavedCounts.value) return;

    event.preventDefault();
    event.returnValue = '';
};

if (typeof window !== 'undefined') {
    window.addEventListener('beforeunload', handleBeforeUnload);
}

onBeforeUnmount(() => {
    removeBeforeVisitListener();
    if (typeof window !== 'undefined') {
        window.removeEventListener('beforeunload', handleBeforeUnload);
    }
});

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
        Object.keys(customFieldFilters.value).some(key => hasCustomFieldValue(customFieldFilters.value[key]));
});

const clearAllFilters = () => {
    searchQuery.value = '';
    lowStockOnly.value = false;
    lowAvailableStockOnly.value = false;
    needsReviewOnly.value = false;
    hideNoAvailable.value = false;
    inventoryAgeFilter.value = '';
    consumableFilter.value = 'all';
    selectedCategoryIds.value = [];
    selectedVendorIds.value = [];
    selectedStorageLocationIds.value = [];
    noStorageLocation.value = false;
    customFieldFilters.value = {};
    applyFilters(true);
};

const removeFilter = (type: string, value?: any) => {
    switch (type) {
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

const handleRefresh = () => {
    router.reload({ only: ['items'] });
};

const getCategoryName = (id: number) => props.categories.find(c => c.id === id)?.full_path || 'Unknown';
const getVendorName = (id: number) => props.vendors.find(v => v.id === id)?.name || 'Unknown';
const getStorageLocationPath = (id: number) => flattenedStorageLocations.value.find(l => l.id === id)?.path || 'Unknown';
const getInventoryAgeLabel = (value: string): string => inventoryAgeOptions.find(option => option.value === value)?.label || 'Inventory freshness';

const toggleVendor = (vendorId: number) => {
    const index = selectedVendorIds.value.indexOf(vendorId);
    if (index === -1) {
        selectedVendorIds.value.push(vendorId);
    } else {
        selectedVendorIds.value.splice(index, 1);
    }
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

const toggleStorageLocation = (locationId: number) => {
    const index = selectedStorageLocationIds.value.indexOf(locationId);
    if (index === -1) {
        selectedStorageLocationIds.value.push(locationId);

        const node = flattenedStorageLocations.value.find(l => l.id === locationId);
        if (node && hasStorageLocationChildren(node) && !isStorageLocationExpanded(locationId)) {
            toggleStorageLocationExpand(locationId);
        }
    } else {
        selectedStorageLocationIds.value.splice(index, 1);
    }
};

const isStorageLocationSelected = (locationId: number): boolean => {
    return selectedStorageLocationIds.value.includes(locationId);
};

const getCustomFieldValue = (fieldName: string) => customFieldFilters.value[fieldName] ?? '';

const setCustomFieldValue = (fieldName: string, value: any) => {
    customFieldFilters.value[fieldName] = value;
};

const getRangeValue = (fieldName: string, key: 'min' | 'max') => {
    const val = customFieldFilters.value[fieldName];
    if (typeof val === 'object' && !Array.isArray(val)) {
        return (val as { min?: string; max?: string })[key] || '';
    }
    return '';
};

const setRangeValue = (fieldName: string, key: 'min' | 'max', value: string) => {
    const current = customFieldFilters.value[fieldName];
    if (typeof current === 'object' && !Array.isArray(current)) {
        customFieldFilters.value[fieldName] = { ...current, [key]: value };
    } else {
        customFieldFilters.value[fieldName] = { [key]: value };
    }
};

const getMultiselectValues = (fieldName: string): string[] => {
    const val = customFieldFilters.value[fieldName];
    if (typeof val === 'object' && val !== null && 'values' in val) {
        return (val as { values?: string[] }).values || [];
    }
    return [];
};

const toggleMultiselectOption = (fieldName: string, option: string) => {
    const current = getMultiselectValues(fieldName);
    customFieldFilters.value[fieldName] = {
        values: current.includes(option)
            ? current.filter(v => v !== option)
            : [...current, option],
    };
};

const getNumberValues = (fieldName: string): string[] => {
    const val = customFieldFilters.value[fieldName];
    if (typeof val === 'object' && val !== null && 'values' in val) {
        return (val as { values?: string[] }).values || [];
    }
    return [];
};

const toggleNumberValue = (fieldName: string, valueInfo: NumberValueInfo) => {
    const current = getNumberValues(fieldName);
    const decimalStr = String(valueInfo.decimal);
    customFieldFilters.value[fieldName] = {
        values: current.includes(decimalStr)
            ? current.filter(v => v !== decimalStr)
            : [...current, decimalStr],
    };
};

const isNumberValueSelected = (fieldName: string, valueInfo: NumberValueInfo) => {
    return getNumberValues(fieldName).includes(String(valueInfo.decimal));
};

const hasNumberValueList = (field: CustomFieldDefinition) => {
    return field.type === 'number' && Array.isArray(field.unique_values) && field.unique_values.length > 0;
};

const formatNumberForDisplay = (value: number | string): string => {
    const num = typeof value === 'string' ? parseFloat(value) : value;
    if (isNaN(num)) return String(value);
    const fraction = decimalToFraction(num);
    return fraction !== String(num) && fraction !== '' ? fraction : String(num);
};

const formatCustomFieldDisplay = (fieldName: string, value: any): string => {
    if (typeof value === 'object' && value !== null) {
        if ('values' in value && Array.isArray(value.values) && value.values.length > 0) {
            const values = value.values.map((v: string) => {
                const num = parseFloat(v);
                return !isNaN(num) ? formatNumberForDisplay(num) : v;
            });
            return values.length <= 3
                ? `${fieldName}: ${values.join(', ')}`
                : `${fieldName}: ${values.slice(0, 2).join(', ')} +${values.length - 2} more`;
        }

        const min = value.min;
        const max = value.max;
        if (min && max) return `${fieldName}: ${formatNumberForDisplay(min)} - ${formatNumberForDisplay(max)}`;
        if (min) return `${fieldName}: min ${formatNumberForDisplay(min)}`;
        if (max) return `${fieldName}: max ${formatNumberForDisplay(max)}`;
    } else if (value === 'true' || value === true) {
        return `${fieldName}: Yes`;
    } else if (value === 'false' || value === false) {
        return `${fieldName}: No`;
    } else if (value) {
        return `${fieldName}: ${value}`;
    }
    return fieldName;
};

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

const saveInventory = () => {
    if (!canSave.value) return;

    isSaving.value = true;
    router.post(route('locations.items.inventory.store', props.location.id), {
        counts: draftCounts.value,
        location_counts: draftLocationCounts.value,
        flags: Object.fromEntries(
            Object.entries(reviewFlags.value).map(([itemId, note]) => [itemId, { note: note.trim() || null }]),
        ),
    }, {
        preserveScroll: true,
        onSuccess: () => {
            countedQuantities.value = {};
            locationCountedQuantities.value = {};
            reviewFlags.value = {};
        },
        onFinish: () => {
            isSaving.value = false;
        },
    });
};
</script>

<template>
    <Head :title="`Perform Inventory - ${location.name}`" />

    <AuthenticatedLayout>
        <template #header>
            <div class="flex items-center justify-between gap-4">
                <div class="flex items-center gap-4 min-w-0">
                    <BackButton :href="route('locations.items.index', location.id)" aria-label="Back to items" />
                    <h2 class="text-xl font-semibold leading-tight text-gray-800 truncate">
                        Perform Inventory - {{ location.name }}
                    </h2>
                </div>
                <div class="hidden md:flex items-center gap-3">
                    <span class="text-sm text-gray-600">{{ draftCountTotal }} counted<template v-if="draftFlagTotal > 0">, {{ draftFlagTotal }} flagged</template></span>
                    <PrimaryButton :disabled="!canSave" @click="saveInventory">
                        {{ isSaving ? 'Saving...' : 'Save Counts' }}
                    </PrimaryButton>
                </div>
            </div>
        </template>

        <PullToRefresh @refresh="handleRefresh">
            <div class="py-8">
                <div class="mx-auto max-w-7xl sm:px-6 lg:px-8">
                    <div class="md:hidden mb-4 px-4 flex items-center gap-3">
                        <PrimaryButton :disabled="!canSave" @click="saveInventory" class="flex-1 justify-center min-h-[44px]">
                            {{ isSaving ? 'Saving...' : 'Save Counts' }}
                        </PrimaryButton>
                        <span class="text-sm text-gray-600 whitespace-nowrap">{{ draftCountTotal }} counted<template v-if="draftFlagTotal > 0">, {{ draftFlagTotal }} flagged</template></span>
                    </div>

                    <div class="mb-4 px-4 sm:px-0">
                        <div class="flex flex-col sm:flex-row gap-3">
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
                                    class="block w-full pl-10 pr-10 py-2 border border-gray-500 rounded-md leading-5 bg-surface placeholder-gray-500 focus:outline-none focus:ring-1 focus:ring-brand-500 focus:border-brand-500 sm:text-sm"
                                />
                                <button
                                    v-if="searchQuery"
                                    @click="searchQuery = ''"
                                    type="button"
                                    class="absolute inset-y-0 right-3 flex items-center text-gray-500 hover:text-gray-600"
                                    title="Clear search"
                                >
                                    <svg class="h-5 w-5" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M6 18L18 6M6 6l12 12" />
                                    </svg>
                                </button>
                            </div>

                            <button
                                @click="showFilters = !showFilters"
                                class="inline-flex items-center justify-center gap-2 px-4 py-2 min-h-[44px] border border-gray-300 rounded-md text-sm font-medium text-gray-700 bg-surface hover:bg-gray-50 active:bg-gray-100 whitespace-nowrap"
                            >
                                <svg class="h-5 w-5" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M3 4a1 1 0 011-1h16a1 1 0 011 1v2.586a1 1 0 01-.293.707l-6.414 6.414a1 1 0 00-.293.707V17l-4 4v-6.586a1 1 0 00-.293-.707L3.293 7.293A1 1 0 013 6.586V4z" />
                                </svg>
                                Filters
                                <span v-if="hasActiveFilters" class="bg-brand-100 text-brand-800 text-xs font-medium px-2 py-0.5 rounded-full">Active</span>
                            </button>

                        </div>
                    </div>

                    <div class="mb-3 px-4 sm:px-0 text-sm text-gray-600">
                        <span v-if="filteredCount !== totalCount">Showing {{ filteredCount }} of {{ totalCount }} items</span>
                        <span v-else>{{ totalCount }} item{{ totalCount !== 1 ? 's' : '' }}</span>
                    </div>

                    <div v-if="showFilters" class="mb-6 bg-surface rounded-lg shadow-sm border border-gray-200 p-4">
                        <div class="grid grid-cols-1 md:grid-cols-2 lg:grid-cols-3 gap-4">
                            <div>
                                <label class="block text-sm font-medium text-gray-700 mb-1">Item Type</label>
                                <select v-model="consumableFilter" class="w-full rounded-md border-gray-500 shadow-sm focus:border-brand-500 focus:ring-brand-500">
                                    <option value="all">All Items</option>
                                    <option value="true">Consumable</option>
                                    <option value="false">Non-Consumable (Durable)</option>
                                </select>
                            </div>

                            <div>
                                <label class="block text-sm font-medium text-gray-700 mb-1">Stock Status</label>
                                <label class="flex items-center gap-2 mt-2 cursor-pointer">
                                    <input v-model="lowStockOnly" type="checkbox" class="rounded text-brand-600 shadow-sm focus:ring-brand-500" />
                                    <span class="text-sm text-gray-700">Low Stock Only</span>
                                </label>
                                <label class="flex items-center gap-2 mt-2 cursor-pointer">
                                    <input v-model="lowAvailableStockOnly" type="checkbox" class="rounded text-brand-600 shadow-sm focus:ring-brand-500" />
                                    <span class="text-sm text-gray-700">Low Available Stock Only</span>
                                </label>
                                <label class="flex items-center gap-2 mt-2 cursor-pointer">
                                    <input v-model="needsReviewOnly" type="checkbox" class="rounded text-brand-600 shadow-sm focus:ring-brand-500" />
                                    <span class="text-sm text-gray-700">Needs Review Only</span>
                                </label>
                                <label class="flex items-center gap-2 mt-2 cursor-pointer">
                                    <input v-model="hideNoAvailable" type="checkbox" class="rounded text-brand-600 shadow-sm focus:ring-brand-500" />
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

                            <CategoryTreeSelect
                                :categories="categories"
                                v-model="selectedCategoryIds"
                                label="Categories"
                                :cascade-selection="false"
                            />

                            <div v-if="vendors.length > 0">
                                <label class="block text-sm font-medium text-gray-700 mb-1">Vendors</label>
                                <div class="max-h-40 overflow-y-auto border border-gray-300 rounded-md p-2 bg-surface">
                                    <label v-for="vendor in vendors" :key="vendor.id" class="flex items-center gap-2 py-1 hover:bg-gray-50 cursor-pointer">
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

                            <div>
                                <label class="block text-sm font-medium text-gray-700 mb-1">Storage Locations</label>
                                <label class="flex items-center gap-2 mb-2 cursor-pointer">
                                    <input v-model="noStorageLocation" type="checkbox" class="rounded text-brand-600 shadow-sm focus:ring-brand-500" />
                                    <span class="text-sm text-gray-700">No storage location</span>
                                </label>
                                <div v-if="storageLocations && storageLocations.length > 0 && storageLocationMode !== 'freeform'" class="max-h-48 overflow-y-auto border border-gray-300 rounded-md p-2 bg-surface">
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

                            <template v-for="field in customFieldDefinitions" :key="field.name">
                                <div>
                                    <label class="block text-sm font-medium text-gray-700 mb-1">{{ field.name }}</label>

                                    <AutocompleteInput
                                        v-if="field.type === 'text'"
                                        :model-value="String(getCustomFieldValue(field.name) || '')"
                                        @update:model-value="setCustomFieldValue(field.name, $event)"
                                        :suggestions="field.filtered_text_values || []"
                                        :placeholder="`Search ${field.name}...`"
                                    />

                                    <div v-else-if="field.type === 'number' && hasNumberValueList(field)" class="max-h-40 overflow-y-auto border border-gray-300 rounded-md p-2 bg-surface">
                                        <label v-for="valueInfo in field.unique_values" :key="valueInfo.decimal" class="flex items-center gap-2 py-1 hover:bg-gray-50 cursor-pointer">
                                            <input
                                                type="checkbox"
                                                :checked="isNumberValueSelected(field.name, valueInfo)"
                                                @change="toggleNumberValue(field.name, valueInfo)"
                                                class="rounded text-brand-600 focus:ring-brand-500"
                                            />
                                            <span class="text-sm text-gray-700">{{ valueInfo.display }}</span>
                                        </label>
                                    </div>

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

                                    <select
                                        v-else-if="field.type === 'select'"
                                        :value="getCustomFieldValue(field.name)"
                                        @change="setCustomFieldValue(field.name, ($event.target as HTMLSelectElement).value)"
                                        class="w-full rounded-md border-gray-500 shadow-sm focus:border-brand-500 focus:ring-brand-500"
                                    >
                                        <option value="">Any</option>
                                        <option v-for="option in (field.filtered_options || field.options)" :key="option" :value="option">{{ option }}</option>
                                    </select>

                                    <div v-else-if="field.type === 'multiselect'" class="max-h-32 overflow-y-auto border border-gray-300 rounded-md p-2 bg-surface">
                                        <label v-for="option in (field.filtered_options || field.options)" :key="option" class="flex items-center gap-2 py-1 hover:bg-gray-50 cursor-pointer">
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

                    <div v-if="hasActiveFilters || hideNoAvailable" class="mb-4 flex flex-wrap items-center gap-2 px-4 sm:px-0">
                        <span class="text-sm text-gray-500">Active filters:</span>
                        <span v-if="lowStockOnly" class="inline-flex items-center gap-1 px-2 py-1 rounded-full text-xs font-medium bg-red-100 text-red-800">
                            Low Stock <button @click="removeFilter('low_stock')" class="hover:text-red-800">x</button>
                        </span>
                        <span v-if="lowAvailableStockOnly" class="inline-flex items-center gap-1 px-2 py-1 rounded-full text-xs font-medium bg-red-100 text-red-800">
                            Low Available Stock <button @click="removeFilter('low_available_stock')" class="hover:text-red-800">x</button>
                        </span>
                        <span v-if="needsReviewOnly" class="inline-flex items-center gap-1 px-2 py-1 rounded-full text-xs font-medium bg-amber-100 text-amber-800">
                            Needs Review <button @click="removeFilter('needs_review')" class="hover:text-amber-800">x</button>
                        </span>
                        <span v-if="hideNoAvailable" class="inline-flex items-center gap-1 px-2 py-1 rounded-full text-xs font-medium bg-orange-100 text-orange-800">
                            Hiding items with no available quantity <button @click="removeFilter('hide_no_available')" class="hover:text-orange-800">x</button>
                        </span>
                        <span v-if="inventoryAgeFilter" class="inline-flex items-center gap-1 px-2 py-1 rounded-full text-xs font-medium bg-cyan-100 text-cyan-800">
                            Inventory {{ getInventoryAgeLabel(inventoryAgeFilter).toLowerCase() }} <button @click="removeFilter('inventory_age')" class="hover:text-cyan-800">x</button>
                        </span>
                        <span v-if="consumableFilter !== 'all'" class="inline-flex items-center gap-1 px-2 py-1 rounded-full text-xs font-medium bg-green-100 text-green-800">
                            {{ consumableFilter === 'true' ? 'Consumable' : 'Non-Consumable' }} <button @click="removeFilter('consumable')" class="hover:text-green-800">x</button>
                        </span>
                        <span v-for="catId in selectedCategoryIds" :key="`cat-${catId}`" class="inline-flex items-center gap-1 px-2 py-1 rounded-full text-xs font-medium bg-blue-100 text-blue-800">
                            {{ getCategoryName(catId) }} <button @click="removeFilter('category', catId)" class="hover:text-blue-800">x</button>
                        </span>
                        <span v-for="vendorId in selectedVendorIds" :key="`vendor-${vendorId}`" class="inline-flex items-center gap-1 px-2 py-1 rounded-full text-xs font-medium bg-purple-100 text-purple-800">
                            {{ getVendorName(vendorId) }} <button @click="removeFilter('vendor', vendorId)" class="hover:text-purple-800">x</button>
                        </span>
                        <span v-if="noStorageLocation" class="inline-flex items-center gap-1 px-2 py-1 rounded-full text-xs font-medium bg-teal-100 text-teal-800">
                            No storage location <button @click="removeFilter('no_storage_location')" class="hover:text-teal-800">x</button>
                        </span>
                        <span v-for="locId in selectedStorageLocationIds" :key="`loc-${locId}`" class="inline-flex items-center gap-1 px-2 py-1 rounded-full text-xs font-medium bg-teal-100 text-teal-800">
                            {{ getStorageLocationPath(locId) }} <button @click="removeFilter('storage_location', locId)" class="hover:text-teal-800">x</button>
                        </span>
                        <template v-for="(value, key) in customFieldFilters" :key="`cf-${key}`">
                            <span v-if="hasCustomFieldValue(value)" class="inline-flex items-center gap-1 px-2 py-1 rounded-full text-xs font-medium bg-yellow-100 text-yellow-800">
                                {{ formatCustomFieldDisplay(String(key), value) }} <button @click="removeFilter('custom_field', key)" class="hover:text-yellow-800">x</button>
                            </span>
                        </template>
                        <button @click="clearAllFilters" class="text-sm text-gray-500 hover:text-gray-700 underline">Clear all</button>
                    </div>

                    <div class="overflow-hidden bg-surface shadow-sm sm:rounded-lg">
                        <div class="p-6">
                            <div v-if="items.data.length === 0" class="text-center py-12">
                                <svg class="mx-auto h-12 w-12 text-gray-500" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M20 7l-8-4-8 4m16 0l-8 4m8-4v10l-8 4m0-10L4 7m8 4v10M4 7v10l8 4" />
                                </svg>
                                <h3 class="mt-2 text-sm font-medium text-gray-900">{{ hasActiveFilters ? 'No items match your filters' : 'No items' }}</h3>
                            </div>

                            <div v-else>
                                <div class="hidden md:block overflow-x-auto">
                                    <table class="min-w-full divide-y divide-gray-200">
                                        <thead class="bg-gray-50">
                                            <tr>
                                                <th class="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">Item</th>
                                                <th class="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">Storage Location</th>
                                                <th class="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">Counted Quantity</th>
                                                <th class="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">Review</th>
                                            </tr>
                                        </thead>
                                        <tbody class="bg-surface divide-y divide-gray-200">
                                            <tr v-for="item in items.data" :key="item.id" class="hover:bg-gray-50 transition-colors" :class="{ 'bg-amber-50': isFlaggedForReview(item.id) }">
                                                <td class="px-6 py-4 max-w-md">
                                                    <div class="text-sm font-medium text-gray-900">{{ item.name }}</div>
                                                    <div v-if="item.sku" class="mt-1 text-xs text-gray-500">SKU: {{ item.sku }}</div>
                                                    <div v-if="item.needs_review" class="mt-1">
                                                        <span class="inline-flex items-center px-2 py-0.5 rounded-full text-xs font-medium bg-amber-100 text-amber-800">Needs review</span>
                                                        <p v-if="item.review_note" class="mt-1 text-xs text-gray-600 whitespace-pre-line">{{ item.review_note }}</p>
                                                    </div>
                                                </td>
                                                <td class="px-6 py-4 text-sm text-gray-700">
                                                    {{ item.storage_location_display || '-' }}
                                                </td>
                                                <td class="px-6 py-4">
                                                    <input
                                                        v-if="!item.quantity_split_by_location"
                                                        v-model="countedQuantities[item.id]"
                                                        type="number"
                                                        min="0"
                                                        step="1"
                                                        inputmode="numeric"
                                                        class="w-32 rounded-md border-gray-500 shadow-sm focus:border-brand-500 focus:ring-brand-500"
                                                        :aria-label="`Counted Quantity for ${item.name}`"
                                                    />
                                                    <div v-else class="space-y-1">
                                                        <div
                                                            v-for="loc in item.storage_locations"
                                                            :key="loc.id"
                                                            class="flex items-center gap-2"
                                                        >
                                                            <span class="text-xs text-gray-500 w-32 truncate" :title="loc.path">{{ loc.path }}</span>
                                                            <input
                                                                v-model="locationCountedQuantities[item.id][loc.id]"
                                                                type="number"
                                                                min="0"
                                                                step="1"
                                                                inputmode="numeric"
                                                                class="w-24 rounded-md border-gray-500 shadow-sm focus:border-brand-500 focus:ring-brand-500"
                                                                :aria-label="`Counted Quantity for ${item.name} at ${loc.path}`"
                                                            />
                                                        </div>
                                                    </div>
                                                </td>
                                                <td class="px-6 py-4 align-top w-64">
                                                    <label class="inline-flex items-center gap-2 cursor-pointer text-sm text-gray-700">
                                                        <input
                                                            type="checkbox"
                                                            :checked="isFlaggedForReview(item.id)"
                                                            @change="toggleReviewFlag(item.id)"
                                                            class="rounded text-amber-600 focus:ring-amber-500"
                                                            :aria-label="`Flag ${item.name} for review`"
                                                        />
                                                        {{ item.needs_review ? 'Add review note' : 'Flag for review' }}
                                                    </label>
                                                    <input
                                                        v-if="isFlaggedForReview(item.id)"
                                                        v-model="reviewFlags[item.id]"
                                                        type="text"
                                                        maxlength="1000"
                                                        placeholder="What needs checking? (optional)"
                                                        class="mt-2 block w-full rounded-md border-gray-500 shadow-sm text-sm focus:border-amber-500 focus:ring-amber-500"
                                                        :aria-label="`Review note for ${item.name}`"
                                                    />
                                                </td>
                                            </tr>
                                        </tbody>
                                    </table>
                                </div>

                                <div class="md:hidden space-y-4">
                                    <div v-for="item in items.data" :key="item.id" class="border rounded-lg p-4" :class="isFlaggedForReview(item.id) ? 'bg-amber-50 border-amber-300' : 'bg-surface border-gray-200'">
                                        <div class="mb-3">
                                            <h3 class="text-sm font-semibold text-gray-900">{{ item.name }}</h3>
                                            <p v-if="item.sku" class="text-xs text-gray-500 mt-1">SKU: {{ item.sku }}</p>
                                            <div v-if="item.needs_review" class="mt-1">
                                                <span class="inline-flex items-center px-2 py-0.5 rounded-full text-xs font-medium bg-amber-100 text-amber-800">Needs review</span>
                                                <p v-if="item.review_note" class="mt-1 text-xs text-gray-600 whitespace-pre-line">{{ item.review_note }}</p>
                                            </div>
                                        </div>
                                        <div class="grid grid-cols-1 gap-3 text-sm">
                                            <div>
                                                <span class="text-gray-500 text-xs">Storage Location</span>
                                                <p class="font-medium text-gray-900">{{ item.storage_location_display || '-' }}</p>
                                            </div>
                                            <div v-if="!item.quantity_split_by_location">
                                                <label :for="`counted-${item.id}`" class="text-gray-500 text-xs">Counted Quantity</label>
                                                <input
                                                    :id="`counted-${item.id}`"
                                                    v-model="countedQuantities[item.id]"
                                                    type="number"
                                                    min="0"
                                                    step="1"
                                                    inputmode="numeric"
                                                    class="mt-1 block w-full rounded-md border-gray-500 shadow-sm focus:border-brand-500 focus:ring-brand-500"
                                                />
                                            </div>
                                            <div v-else class="space-y-2">
                                                <span class="text-gray-500 text-xs">Counted Quantity by Location</span>
                                                <div
                                                    v-for="loc in item.storage_locations"
                                                    :key="loc.id"
                                                    class="flex items-center gap-2"
                                                >
                                                    <label :for="`counted-${item.id}-${loc.id}`" class="text-xs text-gray-600 w-28 truncate" :title="loc.path">{{ loc.path }}</label>
                                                    <input
                                                        :id="`counted-${item.id}-${loc.id}`"
                                                        v-model="locationCountedQuantities[item.id][loc.id]"
                                                        type="number"
                                                        min="0"
                                                        step="1"
                                                        inputmode="numeric"
                                                        class="block w-full rounded-md border-gray-500 shadow-sm focus:border-brand-500 focus:ring-brand-500"
                                                    />
                                                </div>
                                            </div>
                                            <div>
                                                <label class="flex items-center gap-2 min-h-[44px] cursor-pointer text-sm text-gray-700">
                                                    <input
                                                        type="checkbox"
                                                        :checked="isFlaggedForReview(item.id)"
                                                        @change="toggleReviewFlag(item.id)"
                                                        class="rounded text-amber-600 focus:ring-amber-500"
                                                        :aria-label="item.needs_review ? `Add review note for ${item.name}` : `Flag ${item.name} for review`"
                                                    />
                                                    {{ item.needs_review ? 'Add review note' : 'Flag for review' }}
                                                </label>
                                                <input
                                                    v-if="isFlaggedForReview(item.id)"
                                                    v-model="reviewFlags[item.id]"
                                                    type="text"
                                                    maxlength="1000"
                                                    placeholder="What needs checking? (optional)"
                                                    class="block w-full rounded-md border-gray-500 shadow-sm text-sm focus:border-amber-500 focus:ring-amber-500"
                                                    :aria-label="`Review note for ${item.name}`"
                                                />
                                            </div>
                                        </div>
                                    </div>
                                </div>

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
    </AuthenticatedLayout>
</template>
