<script setup lang="ts">
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import { Head, router, Link } from '@inertiajs/vue3';
import { ref, watch, computed, onMounted, nextTick } from 'vue';
import CategoryTreeSelect, { type CategoryWithHierarchy } from '@/Components/CategoryTreeSelect.vue';
import PullToRefresh from '@/Components/PullToRefresh.vue';
import BarcodeScanner from '@/Components/BarcodeScanner.vue';
import AutocompleteInput from '@/Components/AutocompleteInput.vue';
import Modal from '@/Components/Modal.vue';
import Toast from '@/Components/Toast.vue';
import PrimaryButton from '@/Components/PrimaryButton.vue';
import SecondaryButton from '@/Components/SecondaryButton.vue';
import { decimalToFraction } from '@/Utils/fractionUtils';
import { formatCurrency } from '@/Utils/currencyUtils';
interface CartItem {
    item_id: number;
    quantity: number;
    item?: {
        id: number;
        name: string;
        sku: string | null;
        available_quantity: number;
    };
}

interface CurrentUserLocation {
    id: number;
    name: string;
}

interface ItemCategory {
    id: number;
    name: string;
}

interface StorageLocation {
    id: number;
    name: string;
    path: string;
}

interface Vendor {
    id: number;
    name: string;
    is_global: boolean;
    pivot?: {
        item_number: string | null;
        vendor_sku: string | null;
        product_link: string | null;
        preference: 'preferred' | 'discouraged' | null;
    };
}

interface Item {
    id: number;
    name: string;
    sku: string | null;
    quantity_on_hand: number;
    restock_threshold: number | null;
    price: number | null;
    consumable: boolean;
    categories: ItemCategory[];
    checked_out_quantity: number;
    pending_transfer_quantity: number;
    available_quantity: number;
    on_order_quantity: number;
    storage_location: string | null;
    storage_locations: StorageLocation[];
    storage_location_display: string | null;
    vendors: Vendor[];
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
    trustedLocation: Location;
    items: PaginatedItems;
    filters: {
        search?: string;
        category_ids?: number[];
        vendor_ids?: number[];
        storage_location_ids?: number[];
        consumable?: string;
        low_stock?: boolean;
        hide_no_available?: boolean;
        custom_fields?: CustomFieldFilters;
    };
    categories: Category[];
    vendors: Vendor[];
    storageLocations?: StorageLocationNode[];
    storageLocationMode?: 'freeform' | 'hierarchy' | 'both';
    customFieldDefinitions: CustomFieldDefinition[];
    totalCount: number;
    filteredCount: number;
    // For initiating transfers from trusted inventory
    currentUserLocations?: CurrentUserLocation[];
    canInitiateTransfer?: boolean;
}>();

// Get the transfer URL for a given item
// If user has multiple locations with trust, use the first one (most common case)
// Future enhancement: allow location selection if multiple locations available
const getTransferUrl = (itemId: number): string | null => {
    if (!props.canInitiateTransfer || !props.currentUserLocations?.length) {
        return null;
    }
    const userLocation = props.currentUserLocations[0];
    return route('locations.transfers.create', userLocation.id) +
        `?direction=incoming&other_location_id=${props.trustedLocation.id}&item_id=${itemId}`;
};

// Shopping Cart State Management
const cart = ref<CartItem[]>([]);
const showCartModal = ref(false);
const showToast = ref(false);
const toastMessage = ref('');
const toastType = ref<'success' | 'error' | 'info'>('success');

// Cart storage key (isolated per trusted location)
const cartStorageKey = computed(() => `cart_${props.trustedLocation.id}`);

// Cart item count (total quantity across all items)
const cartItemCount = computed(() => {
    return cart.value.reduce((sum, item) => sum + item.quantity, 0);
});

// Load cart from localStorage
const loadCartFromStorage = () => {
    try {
        const stored = localStorage.getItem(cartStorageKey.value);
        if (stored) {
            const parsed = JSON.parse(stored);
            // Ensure backward compatibility with old cart format
            cart.value = parsed.map((cartItem: any) => {
                // If item data is missing, try to find it in current items
                if (!cartItem.item) {
                    const item = props.items.data.find(i => i.id === cartItem.item_id);
                    if (item) {
                        return {
                            ...cartItem,
                            item: {
                                id: item.id,
                                name: item.name,
                                sku: item.sku,
                                available_quantity: item.available_quantity
                            }
                        };
                    }
                }
                return cartItem;
            });
        } else {
            cart.value = [];
        }
    } catch (error) {
        console.error('Failed to load cart from localStorage:', error);
        cart.value = [];
    }
};

// Save cart to localStorage
const saveCartToStorage = () => {
    try {
        localStorage.setItem(cartStorageKey.value, JSON.stringify(cart.value));
    } catch (error) {
        console.error('Failed to save cart to localStorage:', error);
        toastMessage.value = 'Failed to save cart. Storage may be full.';
        toastType.value = 'error';
        showToast.value = true;
    }
};

// Add item to cart
const addToCart = (itemId: number, quantity: number = 1) => {
    const item = props.items.data.find(i => i.id === itemId);
    if (!item) return;

    const existingItem = cart.value.find(cartItem => cartItem.item_id === itemId);

    if (existingItem) {
        existingItem.quantity += quantity;
        // Update item data in case it changed
        existingItem.item = {
            id: item.id,
            name: item.name,
            sku: item.sku,
            available_quantity: item.available_quantity
        };
        toastMessage.value = `Updated ${item.name} quantity in cart`;
    } else {
        cart.value.push({
            item_id: itemId,
            quantity,
            item: {
                id: item.id,
                name: item.name,
                sku: item.sku,
                available_quantity: item.available_quantity
            }
        });
        toastMessage.value = `Added ${item.name} to cart`;
    }

    saveCartToStorage();
    toastType.value = 'success';
    showToast.value = true;
};

// Remove item from cart
const removeFromCart = (itemId: number) => {
    const cartItem = cart.value.find(ci => ci.item_id === itemId);
    if (!cartItem) return;

    // Use stored item data if available, otherwise try to find in current items
    const itemName = cartItem.item?.name || props.items.data.find(i => i.id === itemId)?.name || 'item';

    cart.value = cart.value.filter(ci => ci.item_id !== itemId);
    saveCartToStorage();

    toastMessage.value = `Removed ${itemName} from cart`;
    toastType.value = 'info';
    showToast.value = true;
};

// Update cart item quantity
const updateCartItemQuantity = (itemId: number, quantity: number) => {
    const item = cart.value.find(cartItem => cartItem.item_id === itemId);
    if (item) {
        item.quantity = Math.max(1, quantity);
        saveCartToStorage();
    }
};

// Clear entire cart
const clearCart = () => {
    cart.value = [];
    localStorage.removeItem(cartStorageKey.value);
    toastMessage.value = 'Cart cleared';
    toastType.value = 'info';
    showToast.value = true;
    showCartModal.value = false;
};

// Get cart item for a specific item ID
const getCartItemForItem = (itemId: number): CartItem | undefined => {
    return cart.value.find(cartItem => cartItem.item_id === itemId);
};

// Increase item quantity in cart (for inline controls)
const increaseCartQuantity = (itemId: number) => {
    const item = props.items.data.find(i => i.id === itemId);
    if (!item) return;

    const cartItem = cart.value.find(ci => ci.item_id === itemId);
    const availableQty = item.available_quantity ?? 0;

    if (cartItem) {
        // Check if we can increase
        if (cartItem.quantity < availableQty) {
            cartItem.quantity += 1;
            // Update item data in case it changed
            cartItem.item = {
                id: item.id,
                name: item.name,
                sku: item.sku,
                available_quantity: item.available_quantity
            };
            saveCartToStorage();
        }
    } else {
        // Add to cart with quantity 1
        addToCart(itemId, 1);
    }
};

// Decrease item quantity in cart (for inline controls)
const decreaseCartQuantity = (itemId: number) => {
    const cartItem = cart.value.find(ci => ci.item_id === itemId);
    if (!cartItem) return;

    if (cartItem.quantity > 1) {
        cartItem.quantity -= 1;
        saveCartToStorage();
    } else {
        // Remove from cart when quantity reaches 0
        removeFromCart(itemId);
    }
};

// Get cart quantity for a specific item
const getCartQuantity = (itemId: number): number => {
    const cartItem = cart.value.find(ci => ci.item_id === itemId);
    return cartItem ? cartItem.quantity : 0;
};

// Check if item is in cart
const isInCart = (itemId: number): boolean => {
    return cart.value.some(ci => ci.item_id === itemId);
};

// Check if we can increase quantity for an item
const canIncreaseQuantity = (itemId: number): boolean => {
    const item = props.items.data.find(i => i.id === itemId);
    if (!item) return false;

    const cartQuantity = getCartQuantity(itemId);
    const availableQty = item.available_quantity ?? 0;

    return cartQuantity < availableQty;
};

// Navigate to transfer page with cart
const navigateToTransferWithCart = () => {
    if (!props.canInitiateTransfer || !props.currentUserLocations?.length) {
        return;
    }

    const userLocation = props.currentUserLocations[0];

    // Use POST request to avoid 414 Request-URI Too Large errors with large carts
    // The cart data is stored in session on the backend instead of being passed via URL
    router.post(route('locations.transfers.prepare-cart', userLocation.id), {
        cart_items: cart.value,
        direction: 'incoming',
        other_location_id: props.trustedLocation.id,
    });
};

// Get cart items with full item data for display
const cartItemsWithData = computed(() => {
    return cart.value.map(cartItem => {
        // Use stored item data if available, otherwise try to find in current items
        let itemData = cartItem.item;
        if (!itemData) {
            const item = props.items.data.find(i => i.id === cartItem.item_id);
            if (item) {
                itemData = {
                    id: item.id,
                    name: item.name,
                    sku: item.sku,
                    available_quantity: item.available_quantity
                };
            }
        }
        return {
            ...cartItem,
            item: itemData || null
        };
    }).filter(ci => ci.item !== null);
});

// Initialize filter values from props
const searchQuery = ref(props.filters.search || '');
const lowStockOnly = ref(props.filters.low_stock || false);
const hideNoAvailable = ref(props.filters.hide_no_available ?? true);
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
const customFieldFilters = ref<CustomFieldFilters>(props.filters.custom_fields || {});
const showFilters = ref(false);

// Storage location accordion state
const expandedStorageLocationIds = ref<Set<number>>(new Set());

// Search input ref for focusing
const searchInputRef = ref<HTMLInputElement | null>(null);

// Barcode scanner state
const showBarcodeScanner = ref(false);
const barcodeError = ref('');

// Item detail modal state
const showItemModal = ref(false);
const selectedItem = ref<Item | null>(null);

// Detect mobile/touch devices
const detectMobileDevice = () => {
    if (typeof window === 'undefined') return false;
    return 'ontouchstart' in window ||
        navigator.maxTouchPoints > 0 ||
        window.matchMedia('(pointer: coarse)').matches;
};
const isMobileDevice = ref(detectMobileDevice());

// Debounce timer
let debounceTimer: ReturnType<typeof setTimeout> | null = null;

// On mount, if search query is present (from global search), scroll to and highlight the search input
onMounted(() => {
    // Load cart from localStorage
    loadCartFromStorage();

    if (searchQuery.value) {
        nextTick(() => {
            searchInputRef.value?.scrollIntoView({ behavior: 'smooth', block: 'center' });
            // Brief highlight effect to draw attention
            searchInputRef.value?.focus();
        });
    }
});

// Build filter params for the request
const buildFilterParams = () => {
    const params: Record<string, any> = {};

    // Always include search parameter to ensure proper clearing
    // Trim whitespace to avoid sending empty spaces as search terms
    const trimmedSearch = searchQuery.value.trim();
    if (trimmedSearch) {
        params.search = trimmedSearch;
    }

    if (lowStockOnly.value) params.low_stock = true;
    params.hide_no_available = hideNoAvailable.value;
    if (consumableFilter.value !== 'all') params.consumable = consumableFilter.value;
    if (selectedCategoryIds.value.length > 0) params.category_ids = selectedCategoryIds.value;
    if (selectedVendorIds.value.length > 0) params.vendor_ids = selectedVendorIds.value;
    if (selectedStorageLocationIds.value.length > 0) params.storage_location_ids = selectedStorageLocationIds.value;

    // Custom field filters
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

// Apply filters with debouncing for text inputs
const applyFilters = (immediate = false) => {
    if (debounceTimer) clearTimeout(debounceTimer);

    const doApply = () => {
        // Check if search input is currently focused before making the request
        const wasSearchFocused = document.activeElement === searchInputRef.value;

        router.get(route('trusted-inventory.index', props.trustedLocation.id), buildFilterParams(), {
            preserveScroll: true,
            preserveState: true,
            replace: true,
            only: ['items', 'filters', 'filteredCount', 'categories', 'vendors', 'storageLocations', 'customFieldDefinitions'],
            onFinish: () => {
                // Restore focus to search input if it was focused before the request
                if (wasSearchFocused) {
                    nextTick(() => {
                        searchInputRef.value?.focus();
                    });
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

// Watch search with debouncing
watch(searchQuery, () => {
    applyFilters(false);
});

// Watch filters - apply immediately
watch([lowStockOnly, hideNoAvailable, consumableFilter, selectedCategoryIds, selectedVendorIds, selectedStorageLocationIds], () => {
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

// Check if any filters are active
const hasActiveFilters = computed(() => {
    return searchQuery.value !== '' ||
        lowStockOnly.value ||
        consumableFilter.value !== 'all' ||
        selectedCategoryIds.value.length > 0 ||
        selectedVendorIds.value.length > 0 ||
        selectedStorageLocationIds.value.length > 0 ||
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

// Clear all filters
const clearAllFilters = () => {
    searchQuery.value = '';
    lowStockOnly.value = false;
    hideNoAvailable.value = true;
    consumableFilter.value = 'all';
    selectedCategoryIds.value = [];
    selectedVendorIds.value = [];
    selectedStorageLocationIds.value = [];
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
        case 'hide_no_available':
            hideNoAvailable.value = false;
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
        case 'storage_location':
            selectedStorageLocationIds.value = selectedStorageLocationIds.value.filter(id => id !== value);
            break;
        case 'custom_field':
            delete customFieldFilters.value[value];
            break;
    }
    applyFilters(true);
};

// Get category full path by ID
const getCategoryFullPath = (id: number) => {
    const cat = props.categories.find(c => c.id === id);
    return cat?.full_path || 'Unknown';
};

const getCategoryName = getCategoryFullPath;

// Get vendor name by ID
const getVendorName = (id: number) => {
    const vendor = props.vendors.find(v => v.id === id);
    return vendor?.name || 'Unknown';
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
        selectedStorageLocationIds.value.push(locationId);

        const flattened = flattenStorageLocations(props.storageLocations ?? []);
        const node = flattened.find(l => l.id === locationId);
        if (node && hasStorageLocationChildren(node) && !isStorageLocationExpanded(locationId)) {
            toggleStorageLocationExpand(locationId);
        }

        const ancestorIds = getStorageLocationAncestorIds(locationId);
        for (const ancestorId of ancestorIds) {
            if (!selectedStorageLocationIds.value.includes(ancestorId)) {
                selectedStorageLocationIds.value.push(ancestorId);
                if (!isStorageLocationExpanded(ancestorId)) {
                    toggleStorageLocationExpand(ancestorId);
                }
            }
        }
    } else {
        selectedStorageLocationIds.value.splice(index, 1);
    }
};

const isStorageLocationSelected = (locationId: number): boolean => {
    return selectedStorageLocationIds.value.includes(locationId);
};

// Custom field filter helpers
const getCustomFieldValue = (fieldName: string) => {
    return customFieldFilters.value[fieldName] ?? '';
};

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
    const newValues = current.includes(option)
        ? current.filter(v => v !== option)
        : [...current, option];
    customFieldFilters.value[fieldName] = { values: newValues };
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
    const newValues = current.includes(decimalStr)
        ? current.filter(v => v !== decimalStr)
        : [...current, decimalStr];
    customFieldFilters.value[fieldName] = { values: newValues };
};

const isNumberValueSelected = (fieldName: string, valueInfo: NumberValueInfo): boolean => {
    const selected = getNumberValues(fieldName);
    return selected.includes(String(valueInfo.decimal));
};

const hasNumberValueList = (field: CustomFieldDefinition): boolean => {
    return field.type === 'number' && Array.isArray(field.unique_values) && field.unique_values.length > 0;
};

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

const formatCustomFieldDisplay = (fieldName: string, value: any): string => {
    if (typeof value === 'object' && value !== null) {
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

// Open item detail modal
const openItemModal = (item: Item) => {
    selectedItem.value = item;
    showItemModal.value = true;
};

// Close item detail modal
const closeItemModal = () => {
    showItemModal.value = false;
    // Clear selected item after animation completes
    setTimeout(() => {
        selectedItem.value = null;
    }, 300);
};

// Sort vendors by preference: preferred first, then neutral, then discouraged
const sortedVendors = computed(() => {
    if (!selectedItem.value?.vendors || selectedItem.value.vendors.length === 0) return [];

    const preferenceOrder: Record<string, number> = {
        'preferred': 0,
        '': 1,
        'discouraged': 2,
    };

    return [...selectedItem.value.vendors].sort((a, b) => {
        const prefA = a.pivot?.preference || '';
        const prefB = b.pivot?.preference || '';
        return (preferenceOrder[prefA] ?? 1) - (preferenceOrder[prefB] ?? 1);
    });
});
</script>

<template>
    <Head :title="`${trustedLocation.name} - Trusted Inventory`" />

    <AuthenticatedLayout>
        <template #header>
            <div class="flex flex-col sm:flex-row sm:items-center sm:justify-between gap-4">
                <div>
                    <h2 class="text-xl font-semibold leading-tight text-gray-800">
                        {{ trustedLocation.name }} - Inventory
                    </h2>
                    <p class="mt-1 text-sm text-gray-500">
                        Read-only view of trusted partner's inventory
                    </p>
                </div>
                <div class="flex items-center gap-2">
                    <span class="inline-flex items-center px-3 py-1 rounded-full text-sm font-medium bg-green-100 text-green-800">
                        <svg class="h-4 w-4 mr-1" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 12l2 2 4-4m5.618-4.016A11.955 11.955 0 0112 2.944a11.955 11.955 0 01-8.618 3.04A12.02 12.02 0 003 9c0 5.591 3.824 10.29 9 11.622 5.176-1.332 9-6.03 9-11.622 0-1.042-.133-2.052-.382-3.016z" />
                        </svg>
                        Trusted Partner
                    </span>
                    <span class="inline-flex items-center px-3 py-1 rounded-full text-sm font-medium bg-amber-100 text-amber-800">
                        <svg class="h-4 w-4 mr-1" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M15 12a3 3 0 11-6 0 3 3 0 016 0z" />
                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M2.458 12C3.732 7.943 7.523 5 12 5c4.478 0 8.268 2.943 9.542 7-1.274 4.057-5.064 7-9.542 7-4.477 0-8.268-2.943-9.542-7z" />
                        </svg>
                        Read Only
                    </span>
                    <!-- Cart Icon (Desktop) -->
                    <button
                        v-if="canInitiateTransfer && currentUserLocations?.length"
                        @click="showCartModal = true"
                        class="hidden md:inline-flex relative items-center px-3 py-2 min-h-[44px] min-w-[44px] border border-gray-300 rounded-md text-gray-700 bg-white hover:bg-gray-50 active:bg-gray-100"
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
                </div>
            </div>
        </template>

        <PullToRefresh @refresh="handleRefresh">
            <div class="py-8">
                <div class="mx-auto max-w-7xl sm:px-6 lg:px-8">
                <!-- Search and Filter Controls -->
                <div class="mb-4 px-4 sm:px-0">
                    <div class="flex flex-col sm:flex-row gap-3">
                        <!-- Search Input -->
                        <div class="flex-1 relative">
                            <div class="absolute inset-y-0 left-0 pl-3 flex items-center pointer-events-none">
                                <svg class="h-5 w-5 text-gray-400" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M21 21l-6-6m2-5a7 7 0 11-14 0 7 7 0 0114 0z" />
                                </svg>
                            </div>
                            <input
                                ref="searchInputRef"
                                v-model="searchQuery"
                                type="text"
                                placeholder="Search by name, SKU, notes, or vendor item number..."
                                class="block w-full pl-10 pr-3 py-2 border border-gray-300 rounded-md leading-5 bg-white placeholder-gray-500 focus:outline-none focus:placeholder-gray-400 focus:ring-1 focus:ring-indigo-500 focus:border-indigo-500 sm:text-sm"
                                :class="{ 'pr-20': isMobileDevice && searchQuery }"
                            />
                            <!-- Clear button -->
                            <button
                                v-if="searchQuery"
                                @click="searchQuery = ''"
                                type="button"
                                class="absolute inset-y-0 flex items-center text-gray-400 hover:text-gray-600"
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
                                class="absolute inset-y-0 right-0 flex items-center pr-3 text-gray-400 hover:text-gray-600 min-h-[44px] min-w-[44px] justify-center"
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
                            class="inline-flex items-center justify-center gap-2 px-4 py-2 min-h-[44px] border border-gray-300 rounded-md text-sm font-medium text-gray-700 bg-white hover:bg-gray-50 active:bg-gray-100 whitespace-nowrap"
                        >
                            <svg class="h-5 w-5" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M3 4a1 1 0 011-1h16a1 1 0 011 1v2.586a1 1 0 01-.293.707l-6.414 6.414a1 1 0 00-.293.707V17l-4 4v-6.586a1 1 0 00-.293-.707L3.293 7.293A1 1 0 013 6.586V4z" />
                            </svg>
                            Filters
                            <span v-if="hasActiveFilters" class="bg-indigo-100 text-indigo-800 text-xs font-medium px-2 py-0.5 rounded-full">
                                Active
                            </span>
                        </button>
                    </div>

                    <!-- Barcode Error Banner -->
                    <div
                        v-if="barcodeError"
                        class="mt-3 px-4 py-2 bg-red-50 border border-red-200 rounded-md flex items-center justify-between"
                    >
                        <span class="text-sm text-red-600">{{ barcodeError }}</span>
                        <button
                            @click="barcodeError = ''"
                            class="text-red-400 hover:text-red-600"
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
                <div v-if="showFilters" class="mb-6 bg-white rounded-lg shadow-sm border border-gray-200 p-4">
                    <div class="grid grid-cols-1 md:grid-cols-2 lg:grid-cols-3 gap-4">
                        <!-- Item Type Filter -->
                        <div>
                            <label class="block text-sm font-medium text-gray-700 mb-1">Item Type</label>
                            <select
                                v-model="consumableFilter"
                                class="w-full rounded-md border-gray-300 shadow-sm focus:border-indigo-500 focus:ring-indigo-500"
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
                                    class="rounded border-gray-300 text-indigo-600 shadow-sm focus:ring-indigo-500"
                                />
                                <span class="text-sm text-gray-700">Low Stock Only</span>
                            </label>
                            <label class="flex items-center gap-2 mt-2 cursor-pointer">
                                <input
                                    v-model="hideNoAvailable"
                                    type="checkbox"
                                    class="rounded border-gray-300 text-indigo-600 shadow-sm focus:ring-indigo-500"
                                />
                                <span class="text-sm text-gray-700">Hide items with no available quantity</span>
                            </label>
                        </div>

                        <!-- Categories Filter -->
                        <CategoryTreeSelect
                            :categories="categories"
                            v-model="selectedCategoryIds"
                            label="Categories"
                        />

                        <!-- Vendors Filter -->
                        <div v-if="vendors.length > 0">
                            <label class="block text-sm font-medium text-gray-700 mb-1">Vendors</label>
                            <div class="max-h-40 overflow-y-auto border border-gray-300 rounded-md p-2 bg-white">
                                <label
                                    v-for="vendor in vendors"
                                    :key="vendor.id"
                                    class="flex items-center gap-2 py-1 hover:bg-gray-50 cursor-pointer"
                                >
                                    <input
                                        type="checkbox"
                                        :checked="selectedVendorIds.includes(vendor.id)"
                                        @change="toggleVendor(vendor.id)"
                                        class="rounded border-gray-300 text-indigo-600 focus:ring-indigo-500"
                                    />
                                    <span class="text-sm text-gray-700">{{ vendor.name }}</span>
                                </label>
                            </div>
                        </div>

                        <!-- Storage Locations Filter -->
                        <div v-if="storageLocations && storageLocations.length > 0 && storageLocationMode !== 'freeform'">
                            <label class="block text-sm font-medium text-gray-700 mb-1">Storage Locations</label>
                            <div class="max-h-48 overflow-y-auto border border-gray-300 rounded-md p-2 bg-white">
                                <div v-for="loc in storageLocations" :key="loc.id">
                                    <div class="flex items-center py-1 hover:bg-gray-50 rounded px-1">
                                        <button
                                            v-if="hasStorageLocationChildren(loc)"
                                            type="button"
                                            @click="toggleStorageLocationExpand(loc.id)"
                                            class="mr-1 p-0.5 text-gray-400 hover:text-gray-600 focus:outline-none"
                                        >
                                            <svg class="w-4 h-4 transition-transform" :class="{ 'rotate-90': isStorageLocationExpanded(loc.id) }" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 5l7 7-7 7" />
                                            </svg>
                                        </button>
                                        <span v-else class="w-5 mr-1"></span>
                                        <label class="flex items-center cursor-pointer flex-1">
                                            <input
                                                type="checkbox"
                                                :checked="isStorageLocationSelected(loc.id)"
                                                @change="toggleStorageLocation(loc.id)"
                                                class="rounded border-gray-300 text-indigo-600 focus:ring-indigo-500"
                                            />
                                            <span class="ml-2 text-sm text-gray-700">{{ loc.name }}</span>
                                        </label>
                                    </div>
                                    <!-- Level 2 -->
                                    <div v-if="hasStorageLocationChildren(loc) && isStorageLocationExpanded(loc.id)" class="ml-5 border-l border-gray-200 pl-3">
                                        <div v-for="child in loc.children" :key="child.id">
                                            <div class="flex items-center py-1 hover:bg-gray-50 rounded px-1">
                                                <button
                                                    v-if="hasStorageLocationChildren(child)"
                                                    type="button"
                                                    @click="toggleStorageLocationExpand(child.id)"
                                                    class="mr-1 p-0.5 text-gray-400 hover:text-gray-600 focus:outline-none"
                                                >
                                                    <svg class="w-4 h-4 transition-transform" :class="{ 'rotate-90': isStorageLocationExpanded(child.id) }" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 5l7 7-7 7" />
                                                    </svg>
                                                </button>
                                                <span v-else class="w-5 mr-1"></span>
                                                <label class="flex items-center cursor-pointer flex-1">
                                                    <input
                                                        type="checkbox"
                                                        :checked="isStorageLocationSelected(child.id)"
                                                        @change="toggleStorageLocation(child.id)"
                                                        class="rounded border-gray-300 text-indigo-600 focus:ring-indigo-500"
                                                    />
                                                    <span class="ml-2 text-sm text-gray-600">{{ child.name }}</span>
                                                </label>
                                            </div>
                                            <!-- Level 3 -->
                                            <div v-if="hasStorageLocationChildren(child) && isStorageLocationExpanded(child.id)" class="ml-5 border-l border-gray-200 pl-3">
                                                <div v-for="grandchild in child.children" :key="grandchild.id">
                                                    <div class="flex items-center py-1 hover:bg-gray-50 rounded px-1">
                                                        <span class="w-5 mr-1"></span>
                                                        <label class="flex items-center cursor-pointer flex-1">
                                                            <input
                                                                type="checkbox"
                                                                :checked="isStorageLocationSelected(grandchild.id)"
                                                                @change="toggleStorageLocation(grandchild.id)"
                                                                class="rounded border-gray-300 text-indigo-600 focus:ring-indigo-500"
                                                            />
                                                            <span class="ml-2 text-sm text-gray-500">{{ grandchild.name }}</span>
                                                        </label>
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

                                <!-- Number field with value list -->
                                <div v-else-if="field.type === 'number' && hasNumberValueList(field)" class="max-h-40 overflow-y-auto border border-gray-300 rounded-md p-2 bg-white">
                                    <label
                                        v-for="valueInfo in field.unique_values"
                                        :key="valueInfo.decimal"
                                        class="flex items-center gap-2 py-1 hover:bg-gray-50 cursor-pointer"
                                    >
                                        <input
                                            type="checkbox"
                                            :checked="isNumberValueSelected(field.name, valueInfo)"
                                            @change="toggleNumberValue(field.name, valueInfo)"
                                            class="rounded border-gray-300 text-indigo-600 focus:ring-indigo-500"
                                        />
                                        <span class="text-sm text-gray-700">{{ valueInfo.display }}</span>
                                    </label>
                                </div>

                                <!-- Number field (range) -->
                                <div v-else-if="field.type === 'number'" class="flex gap-2">
                                    <input
                                        type="number"
                                        :value="getRangeValue(field.name, 'min')"
                                        @input="setRangeValue(field.name, 'min', ($event.target as HTMLInputElement).value)"
                                        placeholder="Min"
                                        class="w-1/2 rounded-md border-gray-300 shadow-sm focus:border-indigo-500 focus:ring-indigo-500"
                                    />
                                    <input
                                        type="number"
                                        :value="getRangeValue(field.name, 'max')"
                                        @input="setRangeValue(field.name, 'max', ($event.target as HTMLInputElement).value)"
                                        placeholder="Max"
                                        class="w-1/2 rounded-md border-gray-300 shadow-sm focus:border-indigo-500 focus:ring-indigo-500"
                                    />
                                </div>

                                <!-- Date field (range) -->
                                <div v-else-if="field.type === 'date'" class="flex gap-2">
                                    <input
                                        type="date"
                                        :value="getRangeValue(field.name, 'min')"
                                        @input="setRangeValue(field.name, 'min', ($event.target as HTMLInputElement).value)"
                                        class="w-1/2 rounded-md border-gray-300 shadow-sm focus:border-indigo-500 focus:ring-indigo-500"
                                    />
                                    <input
                                        type="date"
                                        :value="getRangeValue(field.name, 'max')"
                                        @input="setRangeValue(field.name, 'max', ($event.target as HTMLInputElement).value)"
                                        class="w-1/2 rounded-md border-gray-300 shadow-sm focus:border-indigo-500 focus:ring-indigo-500"
                                    />
                                </div>

                                <!-- Boolean field -->
                                <select
                                    v-else-if="field.type === 'boolean'"
                                    :value="getCustomFieldValue(field.name)"
                                    @change="setCustomFieldValue(field.name, ($event.target as HTMLSelectElement).value)"
                                    class="w-full rounded-md border-gray-300 shadow-sm focus:border-indigo-500 focus:ring-indigo-500"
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
                                    class="w-full rounded-md border-gray-300 shadow-sm focus:border-indigo-500 focus:ring-indigo-500"
                                >
                                    <option value="">Any</option>
                                    <option v-for="option in (field.filtered_options || field.options)" :key="option" :value="option">
                                        {{ option }}
                                    </option>
                                </select>

                                <!-- Multiselect field -->
                                <div v-else-if="field.type === 'multiselect'" class="max-h-32 overflow-y-auto border border-gray-300 rounded-md p-2 bg-white">
                                    <label
                                        v-for="option in (field.filtered_options || field.options)"
                                        :key="option"
                                        class="flex items-center gap-2 py-1 hover:bg-gray-50 cursor-pointer"
                                    >
                                        <input
                                            type="checkbox"
                                            :checked="getMultiselectValues(field.name).includes(option)"
                                            @change="toggleMultiselectOption(field.name, option)"
                                            class="rounded border-gray-300 text-indigo-600 focus:ring-indigo-500"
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

                    <span v-if="searchQuery" class="inline-flex items-center gap-1 px-2 py-1 rounded-full text-xs font-medium bg-gray-100 text-gray-800">
                        Search: {{ searchQuery }}
                        <button @click="removeFilter('search')" class="hover:text-gray-600">×</button>
                    </span>

                    <span v-if="lowStockOnly" class="inline-flex items-center gap-1 px-2 py-1 rounded-full text-xs font-medium bg-red-100 text-red-800">
                        Low Stock
                        <button @click="removeFilter('low_stock')" class="hover:text-red-600">×</button>
                    </span>

                    <span v-if="hideNoAvailable" class="inline-flex items-center gap-1 px-2 py-1 rounded-full text-xs font-medium bg-orange-100 text-orange-800">
                        Hiding items with no available quantity
                        <button @click="removeFilter('hide_no_available')" class="hover:text-orange-600">×</button>
                    </span>

                    <span v-if="consumableFilter !== 'all'" class="inline-flex items-center gap-1 px-2 py-1 rounded-full text-xs font-medium bg-green-100 text-green-800">
                        {{ consumableFilter === 'true' ? 'Consumable' : 'Non-Consumable' }}
                        <button @click="removeFilter('consumable')" class="hover:text-green-600">×</button>
                    </span>

                    <span v-for="catId in selectedCategoryIds" :key="`cat-${catId}`" class="inline-flex items-center gap-1 px-2 py-1 rounded-full text-xs font-medium bg-blue-100 text-blue-800">
                        {{ getCategoryName(catId) }}
                        <button @click="removeFilter('category', catId)" class="hover:text-blue-600">×</button>
                    </span>

                    <span v-for="vendorId in selectedVendorIds" :key="`vendor-${vendorId}`" class="inline-flex items-center gap-1 px-2 py-1 rounded-full text-xs font-medium bg-purple-100 text-purple-800">
                        {{ getVendorName(vendorId) }}
                        <button @click="removeFilter('vendor', vendorId)" class="hover:text-purple-600">×</button>
                    </span>

                    <span v-for="locId in selectedStorageLocationIds" :key="`loc-${locId}`" class="inline-flex items-center gap-1 px-2 py-1 rounded-full text-xs font-medium bg-teal-100 text-teal-800">
                        {{ getStorageLocationPath(locId) }}
                        <button @click="removeFilter('storage_location', locId)" class="hover:text-teal-600">×</button>
                    </span>

                    <template v-for="(value, key) in customFieldFilters" :key="`cf-${key}`">
                        <span v-if="hasCustomFieldValue(value)" class="inline-flex items-center gap-1 px-2 py-1 rounded-full text-xs font-medium bg-yellow-100 text-yellow-800">
                            {{ formatCustomFieldDisplay(String(key), value) }}
                            <button @click="removeFilter('custom_field', key)" class="hover:text-yellow-600">×</button>
                        </span>
                    </template>

                    <button @click="clearAllFilters" class="text-sm text-gray-500 hover:text-gray-700 underline">
                        Clear all
                    </button>
                </div>

                <!-- Items Table/Cards -->
                <div class="overflow-hidden bg-white shadow-sm sm:rounded-lg">
                    <div class="p-6">
                        <div v-if="items.data.length === 0" class="text-center py-12">
                            <svg class="mx-auto h-12 w-12 text-gray-400" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M20 7l-8-4-8 4m16 0l-8 4m8-4v10l-8 4m0-10L4 7m8 4v10M4 7v10l8 4" />
                            </svg>
                            <h3 class="mt-2 text-sm font-medium text-gray-900">
                                {{ hasActiveFilters ? 'No items match your filters' : 'No items available' }}
                            </h3>
                            <p v-if="hasActiveFilters" class="mt-1 text-sm text-gray-500">
                                Try adjusting your filters or <button @click="clearAllFilters" class="text-indigo-600 hover:text-indigo-500 underline">clear all filters</button>.
                            </p>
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
                                            <th class="px-6 py-3 text-right text-xs font-medium text-gray-500 uppercase tracking-wider">Price</th>
                                            <th class="px-6 py-3 text-right text-xs font-medium text-gray-500 uppercase tracking-wider">Available</th>
                                            <th class="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">Type</th>
                                            <th v-if="canInitiateTransfer" class="px-6 py-3 text-center text-xs font-medium text-gray-500 uppercase tracking-wider">Cart</th>
                                        </tr>
                                    </thead>
                                    <tbody class="bg-white divide-y divide-gray-200">
                                        <tr
                                            v-for="item in items.data"
                                            :key="item.id"
                                            @click="openItemModal(item)"
                                            class="hover:bg-gray-50 cursor-pointer"
                                        >
                                            <td class="px-6 py-4 max-w-xs">
                                                <span class="text-sm font-medium text-gray-900">{{ item.name }}</span>
                                            </td>
                                            <td class="px-6 py-4 whitespace-nowrap text-sm text-gray-500">{{ item.sku || '—' }}</td>
                                            <td class="px-6 py-4">
                                                <div v-if="item.categories && item.categories.length > 0" class="flex flex-wrap gap-1">
                                                    <span
                                                        v-for="cat in item.categories"
                                                        :key="cat.id"
                                                        class="inline-flex items-center px-2 py-0.5 rounded text-xs font-medium bg-blue-100 text-blue-800"
                                                    >
                                                        {{ cat.name }}
                                                    </span>
                                                </div>
                                                <span v-else class="text-sm text-gray-400">—</span>
                                            </td>
                                            <td class="px-6 py-4 whitespace-nowrap text-sm text-gray-900 text-right">
                                                <span v-if="item.price !== null">{{ formatCurrency(item.price) }}</span>
                                                <span v-else class="text-gray-400">—</span>
                                            </td>
                                            <td class="px-6 py-4 whitespace-nowrap text-right">
                                                <span
                                                    class="text-sm font-medium"
                                                    :class="{
                                                        'text-red-600': item.restock_threshold !== null && item.available_quantity <= item.restock_threshold,
                                                        'text-gray-900': item.restock_threshold === null || item.available_quantity > item.restock_threshold
                                                    }"
                                                >
                                                    {{ item.available_quantity }}
                                                </span>
                                                <span
                                                    v-if="item.restock_threshold !== null && item.available_quantity <= item.restock_threshold"
                                                    class="ml-1 inline-flex items-center px-1.5 py-0.5 rounded text-xs font-medium bg-red-100 text-red-800"
                                                >
                                                    Low
                                                </span>
                                            </td>
                                            <td class="px-6 py-4 whitespace-nowrap">
                                                <span
                                                    class="inline-flex items-center px-2 py-0.5 rounded text-xs font-medium"
                                                    :class="item.consumable ? 'bg-yellow-100 text-yellow-800' : 'bg-gray-100 text-gray-800'"
                                                >
                                                    {{ item.consumable ? 'Consumable' : 'Non-Consumable' }}
                                                </span>
                                            </td>
                                            <td v-if="canInitiateTransfer" class="px-6 py-4 whitespace-nowrap text-center" @click.stop>
                                                <!-- Single "+" button when item is not in cart -->
                                                <button
                                                    v-if="!isInCart(item.id)"
                                                    @click="increaseCartQuantity(item.id)"
                                                    :disabled="item.available_quantity === 0"
                                                    class="inline-flex items-center justify-center min-h-[44px] min-w-[44px] p-2 text-indigo-600 hover:text-indigo-800 disabled:opacity-50 disabled:cursor-not-allowed"
                                                    :title="item.available_quantity === 0 ? 'No stock available' : 'Add to cart'"
                                                >
                                                    <svg class="h-5 w-5" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 4v16m8-8H4" />
                                                    </svg>
                                                </button>

                                                <!-- Inline quantity adjuster when item is in cart -->
                                                <div v-else class="inline-flex items-center gap-2">
                                                    <button
                                                        @click="decreaseCartQuantity(item.id)"
                                                        class="inline-flex items-center justify-center min-h-[44px] min-w-[44px] p-2 text-indigo-600 hover:text-indigo-800"
                                                        title="Decrease quantity"
                                                    >
                                                        <svg class="h-5 w-5" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M20 12H4" />
                                                        </svg>
                                                    </button>
                                                    <span class="min-w-[2rem] text-center font-medium text-gray-900">
                                                        {{ getCartQuantity(item.id) }}
                                                    </span>
                                                    <button
                                                        @click="increaseCartQuantity(item.id)"
                                                        :disabled="!canIncreaseQuantity(item.id)"
                                                        class="inline-flex items-center justify-center min-h-[44px] min-w-[44px] p-2 text-indigo-600 hover:text-indigo-800 disabled:opacity-50 disabled:cursor-not-allowed"
                                                        title="Increase quantity"
                                                    >
                                                        <svg class="h-5 w-5" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 4v16m8-8H4" />
                                                        </svg>
                                                    </button>
                                                </div>
                                            </td>
                                        </tr>
                                    </tbody>
                                </table>
                            </div>

                            <!-- Mobile Card View (visible below 1024px for mobile and tablet devices) -->
                            <div class="lg:hidden space-y-4">
                                <div
                                    v-for="item in items.data"
                                    :key="item.id"
                                    @click="openItemModal(item)"
                                    class="bg-white border border-gray-200 rounded-lg p-4 cursor-pointer active:bg-gray-50"
                                >
                                    <!-- Header with Item Name -->
                                    <div class="mb-3">
                                        <h3 class="text-sm font-semibold text-gray-900">{{ item.name }}</h3>
                                        <p v-if="item.sku" class="text-xs text-gray-500 mt-1">SKU: {{ item.sku }}</p>
                                    </div>

                                    <!-- Categories -->
                                    <div v-if="item.categories && item.categories.length > 0" class="mb-3">
                                        <div class="flex flex-wrap gap-1">
                                            <span
                                                v-for="cat in item.categories"
                                                :key="cat.id"
                                                class="inline-flex items-center px-2 py-0.5 rounded text-xs font-medium bg-blue-100 text-blue-800"
                                            >
                                                {{ cat.name }}
                                            </span>
                                        </div>
                                    </div>

                                    <!-- Details Grid (2 columns) -->
                                    <div class="grid grid-cols-2 gap-3 text-sm mb-3">
                                        <div>
                                            <span class="text-gray-500 text-xs">Price</span>
                                            <p class="font-medium text-gray-900">
                                                <span v-if="item.price !== null">{{ formatCurrency(item.price) }}</span>
                                                <span v-else class="text-gray-400">—</span>
                                            </p>
                                        </div>
                                        <div>
                                            <span class="text-gray-500 text-xs">Available</span>
                                            <p class="font-medium flex items-center gap-1"
                                               :class="{
                                                   'text-red-600': item.restock_threshold !== null && item.available_quantity <= item.restock_threshold,
                                                   'text-gray-900': item.restock_threshold === null || item.available_quantity > item.restock_threshold
                                               }"
                                            >
                                                {{ item.available_quantity }}
                                                <span
                                                    v-if="item.restock_threshold !== null && item.available_quantity <= item.restock_threshold"
                                                    class="inline-flex items-center px-1.5 py-0.5 rounded text-xs font-medium bg-red-100 text-red-800"
                                                >
                                                    Low
                                                </span>
                                            </p>
                                        </div>
                                        <div class="col-span-2">
                                            <span class="text-gray-500 text-xs">Type</span>
                                            <p class="font-medium text-gray-900">
                                                <span
                                                    class="inline-flex items-center px-2 py-0.5 rounded text-xs font-medium"
                                                    :class="item.consumable ? 'bg-yellow-100 text-yellow-800' : 'bg-gray-100 text-gray-800'"
                                                >
                                                    {{ item.consumable ? 'Consumable' : 'Non-Consumable' }}
                                                </span>
                                            </p>
                                        </div>
                                    </div>

                                    <!-- Action Buttons (Mobile) -->
                                    <div v-if="canInitiateTransfer" class="mt-3 pt-3 border-t border-gray-100" @click.stop>
                                        <!-- Single "+" button when item is not in cart -->
                                        <button
                                            v-if="!isInCart(item.id)"
                                            @click="increaseCartQuantity(item.id)"
                                            :disabled="item.available_quantity === 0"
                                            class="w-full inline-flex items-center justify-center min-h-[44px] min-w-[44px] p-2 rounded-md border border-gray-300 bg-white text-indigo-600 hover:bg-gray-50 active:bg-gray-100 disabled:opacity-50 disabled:cursor-not-allowed"
                                            :title="item.available_quantity === 0 ? 'No stock available' : 'Add to cart'"
                                        >
                                            <svg class="h-5 w-5" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 4v16m8-8H4" />
                                            </svg>
                                            <span class="ml-2 text-sm font-medium">Add to Cart</span>
                                        </button>

                                        <!-- Inline quantity adjuster when item is in cart -->
                                        <div v-else class="flex items-center justify-center gap-3 p-2 rounded-md border border-gray-300 bg-white">
                                            <button
                                                @click="decreaseCartQuantity(item.id)"
                                                class="inline-flex items-center justify-center min-h-[44px] min-w-[44px] p-2 text-indigo-600 hover:bg-gray-50 active:bg-gray-100 rounded-md"
                                                title="Decrease quantity"
                                            >
                                                <svg class="h-5 w-5" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M20 12H4" />
                                                </svg>
                                            </button>
                                            <span class="min-w-[3rem] text-center font-medium text-gray-900 text-lg">
                                                {{ getCartQuantity(item.id) }}
                                            </span>
                                            <button
                                                @click="increaseCartQuantity(item.id)"
                                                :disabled="!canIncreaseQuantity(item.id)"
                                                class="inline-flex items-center justify-center min-h-[44px] min-w-[44px] p-2 text-indigo-600 hover:bg-gray-50 active:bg-gray-100 rounded-md disabled:opacity-50 disabled:cursor-not-allowed"
                                                title="Increase quantity"
                                            >
                                                <svg class="h-5 w-5" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 4v16m8-8H4" />
                                                </svg>
                                            </button>
                                        </div>
                                    </div>
                                </div>
                            </div>
                        </div>

                        <!-- Pagination -->
                        <div v-if="items.last_page > 1" class="mt-6 flex justify-center px-4 sm:px-0">
                            <nav class="flex items-center gap-1">
                                <template v-for="link in items.links" :key="link.label">
                                    <button
                                        v-if="link.url"
                                        @click="router.get(link.url)"
                                        class="px-3 sm:px-4 py-2 min-h-[44px] text-sm rounded-md transition-colors"
                                        :class="link.active ? 'bg-indigo-600 text-white' : 'bg-white text-gray-700 hover:bg-gray-100 active:bg-gray-200 border border-gray-300'"
                                        v-html="link.label"
                                    />
                                    <span
                                        v-else
                                        class="px-3 sm:px-4 py-2 text-sm text-gray-400"
                                        v-html="link.label"
                                    />
                                </template>
                            </nav>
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

        <!-- Item Detail Modal -->
        <Modal :show="showItemModal" @close="closeItemModal" max-width="2xl">
            <div v-if="selectedItem" class="p-6">
                <!-- Modal Header -->
                <div class="flex items-start justify-between mb-6">
                    <div class="flex-1">
                        <h2 class="text-xl font-semibold text-gray-900">{{ selectedItem.name }}</h2>
                        <p v-if="selectedItem.sku" class="mt-1 text-sm text-gray-500">SKU: {{ selectedItem.sku }}</p>
                    </div>
                    <button
                        @click="closeItemModal"
                        type="button"
                        class="ml-4 text-gray-400 hover:text-gray-500 focus:outline-none focus:ring-2 focus:ring-indigo-500 rounded-md p-1"
                        aria-label="Close modal"
                    >
                        <svg class="h-6 w-6" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M6 18L18 6M6 6l12 12" />
                        </svg>
                    </button>
                </div>

                <!-- Item Information -->
                <div class="space-y-6">
                    <!-- Basic Details -->
                    <div>
                        <h3 class="text-sm font-medium text-gray-900 mb-3">Item Information</h3>
                        <dl class="grid grid-cols-1 sm:grid-cols-2 gap-4">
                            <div>
                                <dt class="text-xs font-medium text-gray-500">Price</dt>
                                <dd class="mt-1 text-sm text-gray-900">
                                    <span v-if="selectedItem.price !== null">{{ formatCurrency(selectedItem.price) }}</span>
                                    <span v-else class="text-gray-400">—</span>
                                </dd>
                            </div>
                            <div>
                                <dt class="text-xs font-medium text-gray-500">Quantity on Hand</dt>
                                <dd class="mt-1 text-sm font-semibold" :class="selectedItem.restock_threshold !== null && selectedItem.available_quantity <= selectedItem.restock_threshold ? 'text-red-600' : 'text-gray-900'">
                                    {{ selectedItem.quantity_on_hand }}
                                    <span v-if="selectedItem.restock_threshold !== null && selectedItem.available_quantity <= selectedItem.restock_threshold" class="text-xs">(Low Stock)</span>
                                </dd>
                            </div>
                            <div>
                                <dt class="text-xs font-medium text-gray-500">Checked Out</dt>
                                <dd class="mt-1 text-sm text-gray-900">
                                    <span v-if="selectedItem.checked_out_quantity > 0" class="text-orange-600 font-semibold">{{ selectedItem.checked_out_quantity }}</span>
                                    <span v-else>0</span>
                                </dd>
                            </div>
                            <div>
                                <dt class="text-xs font-medium text-gray-500">Pending Transfers</dt>
                                <dd class="mt-1 text-sm text-gray-900">
                                    <span v-if="selectedItem.pending_transfer_quantity > 0" class="text-blue-600 font-semibold">{{ selectedItem.pending_transfer_quantity }}</span>
                                    <span v-else>0</span>
                                </dd>
                            </div>
                            <div>
                                <dt class="text-xs font-medium text-gray-500">Available for Checkout</dt>
                                <dd class="mt-1 text-sm font-semibold" :class="selectedItem.available_quantity > 0 ? 'text-green-600' : 'text-red-600'">
                                    {{ selectedItem.available_quantity }}
                                </dd>
                            </div>
                            <div>
                                <dt class="text-xs font-medium text-gray-500">On Order</dt>
                                <dd class="mt-1 text-sm text-gray-900">
                                    <span v-if="selectedItem.on_order_quantity > 0" class="text-purple-600 font-semibold">{{ selectedItem.on_order_quantity }}</span>
                                    <span v-else>0</span>
                                </dd>
                            </div>
                            <div v-if="selectedItem.storage_locations?.length > 0 || selectedItem.storage_location">
                                <dt class="text-xs font-medium text-gray-500">Storage Location{{ selectedItem.storage_locations?.length > 1 ? 's' : '' }}</dt>
                                <dd class="mt-1">
                                    <div v-if="selectedItem.storage_locations?.length > 0" class="flex flex-wrap gap-1">
                                        <span
                                            v-for="loc in selectedItem.storage_locations"
                                            :key="loc.id"
                                            class="inline-flex items-center px-2 py-0.5 rounded text-xs font-medium bg-indigo-100 text-indigo-800"
                                        >
                                            {{ loc.path }}
                                        </span>
                                    </div>
                                    <div v-else-if="selectedItem.storage_location" class="text-sm text-gray-900">
                                        {{ selectedItem.storage_location }}
                                    </div>
                                    <span v-else class="text-sm text-gray-400">—</span>
                                </dd>
                            </div>
                            <div>
                                <dt class="text-xs font-medium text-gray-500">Type</dt>
                                <dd class="mt-1">
                                    <span
                                        class="inline-flex items-center px-2 py-0.5 rounded text-xs font-medium"
                                        :class="selectedItem.consumable ? 'bg-yellow-100 text-yellow-800' : 'bg-gray-100 text-gray-800'"
                                    >
                                        {{ selectedItem.consumable ? 'Consumable' : 'Non-Consumable' }}
                                    </span>
                                </dd>
                            </div>
                            <div v-if="selectedItem.categories && selectedItem.categories.length > 0" class="sm:col-span-2">
                                <dt class="text-xs font-medium text-gray-500">Categories</dt>
                                <dd class="mt-1 flex flex-wrap gap-1">
                                    <span
                                        v-for="cat in selectedItem.categories"
                                        :key="cat.id"
                                        class="inline-flex items-center px-2 py-0.5 rounded text-xs font-medium bg-blue-100 text-blue-800"
                                    >
                                        {{ cat.name }}
                                    </span>
                                </dd>
                            </div>
                        </dl>
                    </div>

                    <!-- Vendors Section -->
                    <div v-if="selectedItem.vendors && selectedItem.vendors.length > 0" class="border-t border-gray-200 pt-6">
                        <h3 class="text-sm font-medium text-gray-900 mb-3">Vendors</h3>

                        <!-- Desktop Table View (hidden on mobile) -->
                        <div class="hidden md:block overflow-x-auto">
                            <table class="min-w-full divide-y divide-gray-200">
                                <thead class="bg-gray-50">
                                    <tr>
                                        <th class="px-4 py-2 text-left text-xs font-medium text-gray-500 uppercase">Vendor</th>
                                        <th class="px-4 py-2 text-left text-xs font-medium text-gray-500 uppercase">Preference</th>
                                        <th class="px-4 py-2 text-left text-xs font-medium text-gray-500 uppercase">Item Number</th>
                                        <th class="px-4 py-2 text-left text-xs font-medium text-gray-500 uppercase">Vendor SKU</th>
                                        <th class="px-4 py-2 text-left text-xs font-medium text-gray-500 uppercase">Product Link</th>
                                    </tr>
                                </thead>
                                <tbody class="bg-white divide-y divide-gray-200">
                                    <tr v-for="vendor in sortedVendors" :key="vendor.id">
                                        <td class="px-4 py-3 text-sm font-medium text-gray-900">
                                            {{ vendor.name }}
                                            <span v-if="vendor.is_global" class="ml-1 text-xs text-gray-500">(Global)</span>
                                        </td>
                                        <td class="px-4 py-3 text-sm">
                                            <span v-if="vendor.pivot?.preference === 'preferred'" class="inline-flex items-center gap-1 px-2 py-0.5 text-xs font-medium rounded-full bg-green-100 text-green-800">
                                                <svg class="w-3 h-3" fill="currentColor" viewBox="0 0 20 20">
                                                    <path d="M9.049 2.927c.3-.921 1.603-.921 1.902 0l1.07 3.292a1 1 0 00.95.69h3.462c.969 0 1.371 1.24.588 1.81l-2.8 2.034a1 1 0 00-.364 1.118l1.07 3.292c.3.921-.755 1.688-1.54 1.118l-2.8-2.034a1 1 0 00-1.175 0l-2.8 2.034c-.784.57-1.838-.197-1.539-1.118l1.07-3.292a1 1 0 00-.364-1.118L2.98 8.72c-.783-.57-.38-1.81.588-1.81h3.461a1 1 0 00.951-.69l1.07-3.292z" />
                                                </svg>
                                                Preferred
                                            </span>
                                            <span v-else-if="vendor.pivot?.preference === 'discouraged'" class="inline-flex items-center gap-1 px-2 py-0.5 text-xs font-medium rounded-full bg-red-100 text-red-800">
                                                <svg class="w-3 h-3" fill="currentColor" viewBox="0 0 20 20">
                                                    <path fill-rule="evenodd" d="M8.257 3.099c.765-1.36 2.722-1.36 3.486 0l5.58 9.92c.75 1.334-.213 2.98-1.742 2.98H4.42c-1.53 0-2.493-1.646-1.743-2.98l5.58-9.92zM11 13a1 1 0 11-2 0 1 1 0 012 0zm-1-8a1 1 0 00-1 1v3a1 1 0 002 0V6a1 1 0 00-1-1z" clip-rule="evenodd" />
                                                </svg>
                                                Discouraged
                                            </span>
                                            <span v-else class="text-gray-400 text-xs">—</span>
                                        </td>
                                        <td class="px-4 py-3 text-sm text-gray-500">
                                            {{ vendor.pivot?.item_number || '—' }}
                                        </td>
                                        <td class="px-4 py-3 text-sm text-gray-500">
                                            {{ vendor.pivot?.vendor_sku || '—' }}
                                        </td>
                                        <td class="px-4 py-3 text-sm">
                                            <a v-if="vendor.pivot?.product_link" :href="vendor.pivot.product_link" target="_blank" class="text-indigo-600 hover:text-indigo-900">
                                                View Product
                                            </a>
                                            <span v-else class="text-gray-500">—</span>
                                        </td>
                                    </tr>
                                </tbody>
                            </table>
                        </div>

                        <!-- Mobile Card View (visible only on mobile) -->
                        <div class="md:hidden space-y-3">
                            <div
                                v-for="vendor in sortedVendors"
                                :key="vendor.id"
                                class="bg-gray-50 border border-gray-200 rounded-lg p-3"
                            >
                                <div class="mb-2">
                                    <h4 class="text-sm font-semibold text-gray-900">
                                        {{ vendor.name }}
                                        <span v-if="vendor.is_global" class="ml-1 text-xs text-gray-500">(Global)</span>
                                    </h4>
                                </div>
                                <div v-if="vendor.pivot?.preference" class="mb-2">
                                    <span v-if="vendor.pivot.preference === 'preferred'" class="inline-flex items-center gap-1 px-2 py-0.5 text-xs font-medium rounded-full bg-green-100 text-green-800">
                                        <svg class="w-3 h-3" fill="currentColor" viewBox="0 0 20 20">
                                            <path d="M9.049 2.927c.3-.921 1.603-.921 1.902 0l1.07 3.292a1 1 0 00.95.69h3.462c.969 0 1.371 1.24.588 1.81l-2.8 2.034a1 1 0 00-.364 1.118l1.07 3.292c.3.921-.755 1.688-1.54 1.118l-2.8-2.034a1 1 0 00-1.175 0l-2.8 2.034c-.784.57-1.838-.197-1.539-1.118l1.07-3.292a1 1 0 00-.364-1.118L2.98 8.72c-.783-.57-.38-1.81.588-1.81h3.461a1 1 0 00.951-.69l1.07-3.292z" />
                                        </svg>
                                        Preferred
                                    </span>
                                    <span v-else-if="vendor.pivot.preference === 'discouraged'" class="inline-flex items-center gap-1 px-2 py-0.5 text-xs font-medium rounded-full bg-red-100 text-red-800">
                                        <svg class="w-3 h-3" fill="currentColor" viewBox="0 0 20 20">
                                            <path fill-rule="evenodd" d="M8.257 3.099c.765-1.36 2.722-1.36 3.486 0l5.58 9.92c.75 1.334-.213 2.98-1.742 2.98H4.42c-1.53 0-2.493-1.646-1.743-2.98l5.58-9.92zM11 13a1 1 0 11-2 0 1 1 0 012 0zm-1-8a1 1 0 00-1 1v3a1 1 0 002 0V6a1 1 0 00-1-1z" clip-rule="evenodd" />
                                        </svg>
                                        Discouraged
                                    </span>
                                </div>
                                <div class="space-y-1 text-sm">
                                    <div v-if="vendor.pivot?.item_number">
                                        <span class="text-gray-500 text-xs">Item Number:</span>
                                        <span class="ml-1 font-medium text-gray-900">{{ vendor.pivot.item_number }}</span>
                                    </div>
                                    <div v-if="vendor.pivot?.vendor_sku">
                                        <span class="text-gray-500 text-xs">Vendor SKU:</span>
                                        <span class="ml-1 font-medium text-gray-900">{{ vendor.pivot.vendor_sku }}</span>
                                    </div>
                                    <div v-if="vendor.pivot?.product_link">
                                        <a :href="vendor.pivot.product_link" target="_blank" class="text-indigo-600 hover:text-indigo-900 text-sm">
                                            View Product →
                                        </a>
                                    </div>
                                </div>
                            </div>
                        </div>
                    </div>

                    <!-- No Vendors Message -->
                    <div v-else class="border-t border-gray-200 pt-6">
                        <h3 class="text-sm font-medium text-gray-900 mb-3">Vendors</h3>
                        <p class="text-sm text-gray-500">No vendors assigned</p>
                    </div>
                </div>
            </div>
        </Modal>

        <!-- Shopping Cart Modal -->
        <Modal :show="showCartModal" @close="showCartModal = false" max-width="2xl">
            <div class="p-6">
                <div class="flex items-center justify-between mb-6">
                    <h2 class="text-xl font-semibold text-gray-900">Shopping Cart</h2>
                    <button
                        @click="showCartModal = false"
                        class="text-gray-400 hover:text-gray-500"
                    >
                        <svg class="h-6 w-6" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M6 18L18 6M6 6l12 12" />
                        </svg>
                    </button>
                </div>

                <!-- Empty State -->
                <div v-if="cart.length === 0" class="text-center py-12">
                    <svg class="mx-auto h-12 w-12 text-gray-400" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M3 3h2l.4 2M7 13h10l4-8H5.4M7 13L5.4 5M7 13l-2.293 2.293c-.63.63-.184 1.707.707 1.707H17m0 0a2 2 0 100 4 2 2 0 000-4zm-8 2a2 2 0 11-4 0 2 2 0 014 0z" />
                    </svg>
                    <h3 class="mt-2 text-sm font-medium text-gray-900">Cart is empty</h3>
                    <p class="mt-1 text-sm text-gray-500">Add items from the inventory list to get started.</p>
                </div>

                <!-- Cart Items -->
                <div v-else class="space-y-3 max-h-96 overflow-y-auto mb-6">
                    <div
                        v-for="cartItem in cartItemsWithData"
                        :key="cartItem.item_id"
                        class="flex items-center justify-between p-3 bg-gray-50 rounded-lg"
                    >
                        <div class="flex-1 min-w-0">
                            <p class="font-medium text-gray-900 truncate">{{ cartItem.item?.name }}</p>
                            <p class="text-sm text-gray-500">SKU: {{ cartItem.item?.sku || 'N/A' }}</p>
                            <p class="text-xs text-gray-400 mt-1">
                                Available: {{ cartItem.item?.available_quantity ?? 0 }}
                            </p>
                        </div>
                        <div class="flex items-center gap-3 ml-4">
                            <input
                                v-model.number="cartItem.quantity"
                                @change="updateCartItemQuantity(cartItem.item_id, cartItem.quantity)"
                                type="number"
                                min="1"
                                :max="cartItem.item?.available_quantity ?? 1"
                                class="w-20 rounded-md border-gray-300 min-h-[44px] text-center"
                            />
                            <button
                                @click="removeFromCart(cartItem.item_id)"
                                class="inline-flex items-center justify-center min-h-[44px] min-w-[44px] p-2 text-red-600 hover:text-red-800"
                                title="Remove from cart"
                            >
                                <svg class="h-5 w-5" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M19 7l-.867 12.142A2 2 0 0116.138 21H7.862a2 2 0 01-1.995-1.858L5 7m5 4v6m4-6v6m1-10V4a1 1 0 00-1-1h-4a1 1 0 00-1 1v3M4 7h16" />
                                </svg>
                            </button>
                        </div>
                    </div>
                </div>

                <!-- Cart Actions -->
                <div v-if="cart.length > 0" class="flex flex-col sm:flex-row gap-3 pt-4 border-t border-gray-200">
                    <SecondaryButton
                        @click="clearCart"
                        class="flex-1 justify-center"
                    >
                        Clear Cart
                    </SecondaryButton>
                    <PrimaryButton
                        @click="navigateToTransferWithCart"
                        class="flex-1 justify-center"
                    >
                        Initiate Transfer ({{ cartItemCount }} {{ cartItemCount === 1 ? 'item' : 'items' }})
                    </PrimaryButton>
                </div>
            </div>
        </Modal>

        <!-- Mobile FAB (Floating Action Button) -->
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

        <!-- Toast Notification -->
        <Toast
            :show="showToast"
            :message="toastMessage"
            :type="toastType"
            @close="showToast = false"
        />
    </AuthenticatedLayout>
</template>

