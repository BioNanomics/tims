<script setup lang="ts">
import { ref, computed, watch } from 'vue';
import axios from 'axios';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import { Head, useForm, router, Link } from '@inertiajs/vue3';
import BackButton from '@/Components/BackButton.vue';
import PrimaryButton from '@/Components/PrimaryButton.vue';
import SecondaryButton from '@/Components/SecondaryButton.vue';
import DangerButton from '@/Components/DangerButton.vue';
import Modal from '@/Components/Modal.vue';
import InputLabel from '@/Components/InputLabel.vue';
import TextInput from '@/Components/TextInput.vue';
import InputError from '@/Components/InputError.vue';
import VendorSelectWithCreate from '@/Components/VendorSelectWithCreate.vue';
import BomImportModal from '@/Components/BomImportModal.vue';
import { formatDate } from '@/Utils/dateUtils';
import { packOrder, describePackOrder, describeCartLine, hasPackedLines, type CartOrderLine } from '@/Utils/packUtils';

interface Location {
    id: number;
    name: string;
}

interface Vendor {
    id: number;
    name: string;
    is_global: boolean;
}

interface ShoppingListItem {
    id: number;
    item_id: number | null;
    item_name: string;
    quantity: number;
    /** Units per pack from this line's vendor; 1 when sold individually. */
    pack_size: number;
    notes: string | null;
    product_url: string | null;
    needed_by: string | null;
    vendor: { id: number; name: string; product_link: string | null } | null;
    /** Set when the line is requested from a trusted location instead of ordered from a vendor. */
    trusted_location: { id: number; name: string } | null;
    trusted_item_available: boolean;
    added_by: string;
    created_at: string;
}

interface Can {
    managePurchaseOrders: boolean;
    deleteShoppingListItems: boolean;
}

interface CartLinkResult {
    platform: 'shopify' | 'bigcommerce' | 'unsupported';
    cart_url: string | null;
    /** BigCommerce: one add-to-cart link per line; `quantity` is packs. */
    cart_lines: (CartOrderLine & { id: number; item_name: string; url: string })[];
    /** Every line sent to the cart, with its packs and units. */
    order_lines: (CartOrderLine & { id: number; item_name: string })[];
    view_cart_url: string | null;
    missing_items: { item_name: string; reason: string }[];
    resolved_count: number;
    resolved_item_ids: number[];
}

const props = defineProps<{
    location: Location;
    shoppingListItems: ShoppingListItem[];
    vendors: Vendor[];
    hasUnspecifiedVendorItems: boolean;
    can: Can;
}>();

const showAddModal = ref(false);
const showBomImportModal = ref(false);
const selectedItems = ref<number[]>([]);

// Filter and sort state
const searchQuery = ref('');
const selectedVendorFilter = ref<number | `trusted-${number}` | 'unspecified' | ''>('');
const showOverdueOnly = ref(false);
const sortColumn = ref<'item_name' | 'quantity' | 'vendor' | 'needed_by' | 'added_by' | null>(null);
const sortDirection = ref<'asc' | 'desc'>('asc');

// Vendor cart link state
const cartLinkLoading = ref(false);
const cartLinkResult = ref<CartLinkResult | null>(null);
const showMissingItemsModal = ref(false);
const showCartItemsModal = ref(false);
const showPackConfirmModal = ref(false);

const selectedVendorName = computed(() => {
    if (typeof selectedVendorFilter.value !== 'number') return null;
    return props.vendors.find(v => v.id === selectedVendorFilter.value)?.name ?? null;
});

const canSendToCart = computed(() => {
    return !!(cartLinkResult.value && (cartLinkResult.value.cart_url || cartLinkResult.value.cart_lines.length > 0));
});

// Whether there's anything at all to show the user about this vendor's cart
// (either resolvable items to send, or unresolvable ones to warn about).
const hasCartFeedback = computed(() => {
    return !!(cartLinkResult.value && (canSendToCart.value || cartLinkResult.value.missing_items.length > 0));
});

const cartButtonLabel = computed(() => {
    if (!cartLinkResult.value) return '';
    const result = cartLinkResult.value;

    if (result.cart_url) {
        return `Send to ${selectedVendorName.value} Cart (${result.resolved_count})`;
    }

    if (result.cart_lines.length > 0) {
        return `Add Items to ${selectedVendorName.value} Cart (${result.resolved_count})`;
    }

    return `Can't Auto-Add to ${selectedVendorName.value} Cart`;
});

// Detect the vendor's storefront platform and resolve cart links whenever the
// vendor filter changes to a specific vendor. The missing-items modal is only
// shown once the user actually clicks "Send to Cart" (see sendToVendorCart).
watch(selectedVendorFilter, (vendorId) => {
    cartLinkResult.value = null;

    if (typeof vendorId !== 'number') {
        return;
    }

    cartLinkLoading.value = true;

    // Requests can resolve out of order if the user switches vendors quickly —
    // only apply a response while its vendor is still the one selected, so a
    // slow, stale response can't overwrite a newer selection's result.
    axios.post(route('locations.shopping-list.cart-link', props.location.id), { vendor_id: vendorId })
        .then(({ data }) => {
            if (selectedVendorFilter.value === vendorId) {
                cartLinkResult.value = data;
            }
        })
        .catch(() => {
            if (selectedVendorFilter.value === vendorId) {
                cartLinkResult.value = null;
            }
        })
        .finally(() => {
            if (selectedVendorFilter.value === vendorId) {
                cartLinkLoading.value = false;
            }
        });
});

// Opens a URL in a genuinely separate tab/window. A real, temporary anchor click
// (native browser link-following, with noopener so the new context is fully
// independent) is more reliably a distinct window than a scripted window.open()
// call, which in some browsers/contexts can end up replacing the current tab
// instead of opening a new one.
const openInNewTab = (url: string) => {
    const link = document.createElement('a');
    link.href = url;
    link.target = '_blank';
    link.rel = 'noopener noreferrer';
    document.body.appendChild(link);
    link.click();
    link.remove();
};

// Marks shopping list items as selected so "Create Order from Selected" is one
// click away once the user has sent them to the vendor's cart.
const markItemsSelected = (ids: number[]) => {
    selectedItems.value = Array.from(new Set([...selectedItems.value, ...ids]));
};

// Open the resolved vendor cart link, or surface what to do next when there
// isn't a single link that covers everything.
const sendToVendorCart = () => {
    const result = cartLinkResult.value;
    if (!result) return;

    if (result.cart_url) {
        // Shopify: a single link that both adds every item and lands on the cart page.
        // When something is ordered in packs, show what's being ordered first so the
        // packs and units can be checked before leaving for the vendor's site.
        if (hasPackedLines(result.order_lines ?? [])) {
            showPackConfirmModal.value = true;
            return;
        }
        openShopifyCart();
        return;
    }

    if (result.cart_lines.length > 0) {
        // BigCommerce has no multi-item cart URL, and every way of scripting several
        // adds in the background (extra popups, reusing a named window, hidden
        // iframes) runs into either popup-blocking or third-party-cookie
        // restrictions that silently drop items in real browsers. So each item gets
        // its own link the user clicks directly — every click is a genuine user
        // gesture in the user's real browser session, which is the only thing that
        // reliably survives both restrictions.
        showCartItemsModal.value = true;
        return;
    }

    if (result.missing_items.length > 0) {
        showMissingItemsModal.value = true;
    }
};

// Shopify: open the one cart link that adds every resolved line, then flag anything
// that couldn't be added.
const openShopifyCart = () => {
    const result = cartLinkResult.value;
    if (!result?.cart_url) return;

    showPackConfirmModal.value = false;
    openInNewTab(result.cart_url);
    markItemsSelected(result.resolved_item_ids);
    if (result.missing_items.length > 0) {
        showMissingItemsModal.value = true;
    }
};

// Opens a single cart line's link and marks that item selected. Called directly
// from that line's own click in the modal, so it's its own genuine user gesture —
// not scripted or delayed.
const addCartLineToCart = (line: { id: number; url: string }) => {
    openInNewTab(line.url);
    markItemsSelected([line.id]);
};

const addForm = useForm({
    item_name: '',
    product_url: '',
    quantity: 1,
    notes: '',
    needed_by: '',
    vendor_id: '',
});

// Where a line comes from: its vendor or its trusted location
const sourceName = (item: ShoppingListItem): string | null => item.trusted_location?.name ?? item.vendor?.name ?? null;

// Trusted locations with lines on the list, for the vendor filter
const trustedLocations = computed(() => {
    const byId = new Map<number, { id: number; name: string }>();
    for (const { trusted_location } of props.shoppingListItems) {
        if (trusted_location) byId.set(trusted_location.id, trusted_location);
    }
    return [...byId.values()].sort((a, b) => a.name.localeCompare(b.name));
});

// Filtered and sorted items
const filteredAndSortedItems = computed(() => {
    let items = [...props.shoppingListItems];

    // Apply search filter
    if (searchQuery.value) {
        const query = searchQuery.value.toLowerCase();
        items = items.filter(item =>
            item.item_name.toLowerCase().includes(query)
        );
    }

    // Apply vendor filter
    if (selectedVendorFilter.value !== '') {
        if (selectedVendorFilter.value === 'unspecified') {
            items = items.filter(item => item.vendor === null && item.trusted_location === null);
        } else if (typeof selectedVendorFilter.value === 'string') {
            items = items.filter(item => item.trusted_location !== null && `trusted-${item.trusted_location.id}` === selectedVendorFilter.value);
        } else {
            items = items.filter(item =>
                item.vendor?.id === selectedVendorFilter.value
            );
        }
    }

    // Apply overdue filter
    if (showOverdueOnly.value) {
        items = items.filter(item => isOverdue(item.needed_by));
    }

    // Apply sorting
    if (sortColumn.value) {
        items.sort((a, b) => {
            let aValue: any;
            let bValue: any;

            switch (sortColumn.value) {
                case 'item_name':
                    aValue = a.item_name.toLowerCase();
                    bValue = b.item_name.toLowerCase();
                    break;
                case 'quantity':
                    aValue = a.quantity;
                    bValue = b.quantity;
                    break;
                case 'vendor':
                    aValue = sourceName(a)?.toLowerCase() || '';
                    bValue = sourceName(b)?.toLowerCase() || '';
                    break;
                case 'needed_by':
                    aValue = a.needed_by ? new Date(a.needed_by).getTime() : 0;
                    bValue = b.needed_by ? new Date(b.needed_by).getTime() : 0;
                    break;
                case 'added_by':
                    aValue = a.added_by.toLowerCase();
                    bValue = b.added_by.toLowerCase();
                    break;
                default:
                    return 0;
            }

            if (aValue < bValue) return sortDirection.value === 'asc' ? -1 : 1;
            if (aValue > bValue) return sortDirection.value === 'asc' ? 1 : -1;
            return 0;
        });
    }

    return items;
});

const selectAll = computed({
    get: () => selectedItems.value.length === filteredAndSortedItems.value.length && filteredAndSortedItems.value.length > 0,
    set: (value: boolean) => {
        selectedItems.value = value ? filteredAndSortedItems.value.map(item => item.id) : [];
    }
});

// Format date: use shared util with fallback for null
const formatDateDisplay = (dateString: string | null) => formatDate(dateString, 'short', '-');

// Check if date has passed
const isOverdue = (dateString: string | null): boolean => {
    if (!dateString) return false;
    const date = new Date(dateString);
    const today = new Date();
    today.setHours(0, 0, 0, 0);
    return date < today;
};

// Sort function
const sortBy = (column: 'item_name' | 'quantity' | 'vendor' | 'needed_by' | 'added_by') => {
    if (sortColumn.value === column) {
        // Toggle direction if same column
        sortDirection.value = sortDirection.value === 'asc' ? 'desc' : 'asc';
    } else {
        // Set new column and default to ascending
        sortColumn.value = column;
        sortDirection.value = 'asc';
    }
};

// Check if any filters are active
const hasActiveFilters = computed(() => {
    return searchQuery.value !== '' || selectedVendorFilter.value !== '' || showOverdueOnly.value;
});

// Clear all filters
const clearFilters = () => {
    searchQuery.value = '';
    selectedVendorFilter.value = '';
    showOverdueOnly.value = false;
};

const openAddModal = () => {
    addForm.reset();
    showAddModal.value = true;
};

const submitAdd = () => {
    addForm.post(route('locations.shopping-list.store', props.location.id), {
        onSuccess: () => {
            showAddModal.value = false;
            addForm.reset();
        },
    });
};

const removeItem = (itemId: number) => {
    if (confirm('Are you sure you want to remove this item from the shopping list?')) {
        router.delete(route('locations.shopping-list.destroy', [props.location.id, itemId]));
    }
};

// Track which items are currently being updated
const updatingItems = ref<Set<number>>(new Set());

// Track temporary quantity values for each item (for input field)
const tempQuantities = ref<Record<number, number>>({});

// Update quantity for a shopping list item
const updateQuantity = (itemId: number, newQuantity: number) => {
    if (newQuantity < 0) return;

    updatingItems.value.add(itemId);

    router.patch(
        route('locations.shopping-list.update', [props.location.id, itemId]),
        { quantity: newQuantity },
        {
            preserveScroll: true,
            onFinish: () => {
                updatingItems.value.delete(itemId);
            }
        }
    );
};

// Handle manual quantity input change
const handleQuantityInput = (item: ShoppingListItem, event: Event) => {
    const input = event.target as HTMLInputElement;
    const value = parseInt(input.value);

    if (isNaN(value) || value < 1) {
        // Reset to current quantity if invalid
        tempQuantities.value[item.id] = item.quantity;
        input.value = item.quantity.toString();
        return;
    }

    tempQuantities.value[item.id] = value;
};

// Save quantity when input loses focus or Enter is pressed
const saveQuantity = (item: ShoppingListItem) => {
    const newQuantity = tempQuantities.value[item.id];

    if (newQuantity === undefined || newQuantity === item.quantity) {
        // No change, reset temp value
        delete tempQuantities.value[item.id];
        return;
    }

    if (newQuantity < 1) {
        // Confirm before removing
        if (confirm('Setting quantity to 0 will remove this item from the shopping list. Continue?')) {
            updateQuantity(item.id, 0);
        }
        delete tempQuantities.value[item.id];
        return;
    }

    updateQuantity(item.id, newQuantity);
    delete tempQuantities.value[item.id];
};

// Handle Enter key press on quantity input
const handleQuantityKeydown = (item: ShoppingListItem, event: KeyboardEvent) => {
    if (event.key === 'Enter') {
        (event.target as HTMLInputElement).blur();
    }
};

// Get display quantity (temp value if being edited, otherwise actual value)
const getDisplayQuantity = (item: ShoppingListItem): number => {
    return tempQuantities.value[item.id] ?? item.quantity;
};

// "2 packs of 25 = 50 (+20 extra)" for the quantity being shown, or null when sold individually
const packLabel = (item: ShoppingListItem): string | null => {
    return describePackOrder(packOrder(getDisplayQuantity(item), item.pack_size));
};

// Increment quantity
const incrementQuantity = (item: ShoppingListItem) => {
    updateQuantity(item.id, item.quantity + 1);
};

// Decrement quantity
const decrementQuantity = (item: ShoppingListItem) => {
    if (item.quantity <= 1) {
        // If quantity is 1, confirm before removing
        if (confirm('Setting quantity to 0 will remove this item from the shopping list. Continue?')) {
            updateQuantity(item.id, 0);
        }
    } else {
        updateQuantity(item.id, item.quantity - 1);
    }
};

// Computed total quantity
const totalQuantity = computed(() => {
    return filteredAndSortedItems.value.reduce((sum, item) => sum + item.quantity, 0);
});

// Lines from a trusted location are requested with a transfer; everything else goes on a
// purchase order. One order can't mix them, or request from two locations.
const selectedLines = computed(() => props.shoppingListItems.filter(item => selectedItems.value.includes(item.id)));
const isTrustedOrder = computed(() => selectedLines.value.some(item => item.trusted_location !== null));
const orderProblem = computed<string | null>(() => {
    if (!isTrustedOrder.value) return null;
    if (new Set(selectedLines.value.map(item => item.trusted_location?.id ?? null)).size > 1) {
        return 'Trusted location items are requested separately. Select items from one trusted location at a time.';
    }
    const missing = selectedLines.value.filter(item => !item.trusted_item_available);
    return missing.length > 0
        ? `No longer in ${missing[0].trusted_location?.name}'s inventory: ${missing.map(item => item.item_name).join(', ')}.`
        : null;
});
const orderButtonLabel = computed(() =>
    `${isTrustedOrder.value ? 'Request Transfer' : 'Create Order'} from Selected (${selectedItems.value.length})`
);

const createOrderFromSelected = () => {
    if (selectedItems.value.length === 0) {
        alert('Please select at least one item.');
        return;
    }

    if (orderProblem.value) return;

    router.get(route(isTrustedOrder.value ? 'locations.transfers.create' : 'locations.purchase-orders.create', {
        location: props.location.id,
        shopping_list_items: selectedItems.value.join(',')
    }));
};
</script>

<template>
    <AuthenticatedLayout>
        <Head :title="`Shopping List - ${location.name}`" />

        <template #header>
            <div class="flex items-center gap-4">
                <BackButton :href="route('locations.show', location.id)" aria-label="Back to location details" />
                <h2 class="text-xl font-semibold leading-tight text-gray-800">
                    Shopping List - {{ location.name }}
                </h2>
            </div>
        </template>

        <div class="py-12">
            <div class="mx-auto max-w-7xl sm:px-6 lg:px-8">
                <div class="overflow-hidden bg-surface shadow-sm sm:rounded-lg">
                    <div class="p-4 md:p-6">
                        <!-- Actions -->
                        <!-- Desktop Actions (horizontal layout) -->
                        <div class="hidden md:flex mb-6 justify-between items-center">
                            <div class="flex gap-3">
                                <PrimaryButton @click="openAddModal" class="min-h-[44px]">
                                    Add Item
                                </PrimaryButton>

                                <SecondaryButton @click="showBomImportModal = true" class="min-h-[44px]">
                                    Import BOM
                                </SecondaryButton>

                                <PrimaryButton
                                    v-if="hasCartFeedback"
                                    @click="sendToVendorCart"
                                    class="min-h-[44px]"
                                >
                                    {{ cartButtonLabel }}
                                </PrimaryButton>
                                <span v-else-if="cartLinkLoading" class="text-sm text-gray-500 self-center">
                                    Checking {{ selectedVendorName }}'s site&hellip;
                                </span>
                            </div>

                            <PrimaryButton
                                @click="createOrderFromSelected"
                                :disabled="selectedItems.length === 0 || orderProblem !== null"
                                v-if="can.managePurchaseOrders && shoppingListItems.length > 0"
                                class="min-h-[44px]"
                            >
                                {{ orderButtonLabel }}
                            </PrimaryButton>
                        </div>

                        <!-- Mobile Actions (stacked layout) -->
                        <div class="flex md:hidden flex-col gap-3 mb-6">
                            <PrimaryButton @click="openAddModal" class="w-full justify-center min-h-[44px]">
                                Add Item
                            </PrimaryButton>

                            <SecondaryButton @click="showBomImportModal = true" class="w-full justify-center min-h-[44px]">
                                Import BOM
                            </SecondaryButton>

                            <PrimaryButton
                                v-if="hasCartFeedback"
                                @click="sendToVendorCart"
                                class="w-full justify-center min-h-[44px]"
                            >
                                {{ cartButtonLabel }}
                            </PrimaryButton>
                            <span v-else-if="cartLinkLoading" class="text-sm text-gray-500 text-center">
                                Checking {{ selectedVendorName }}'s site&hellip;
                            </span>

                            <PrimaryButton
                                @click="createOrderFromSelected"
                                :disabled="selectedItems.length === 0 || orderProblem !== null"
                                v-if="can.managePurchaseOrders && shoppingListItems.length > 0"
                                class="w-full justify-center min-h-[44px]"
                            >
                                {{ orderButtonLabel }}
                            </PrimaryButton>
                        </div>

                        <p v-if="can.managePurchaseOrders && orderProblem" class="-mt-4 mb-6 text-sm text-red-fg md:text-right" role="alert">
                            {{ orderProblem }}
                        </p>

                        <p v-if="canSendToCart" class="-mt-4 mb-6 text-xs text-gray-500">
                            Stock was only checked as available/unavailable, not against these quantities —
                            double-check quantities in {{ selectedVendorName }}'s cart before ordering.
                        </p>

                        <!-- Filters -->
                        <div v-if="shoppingListItems.length > 0" class="mb-6 space-y-4">
                            <div class="grid grid-cols-1 md:grid-cols-4 gap-4">
                                <!-- Search -->
                                <div>
                                    <InputLabel for="search" value="Search Items" />
                                    <TextInput
                                        id="search"
                                        v-model="searchQuery"
                                        type="text"
                                        placeholder="Search by item name..."
                                        class="mt-1 block w-full min-h-[44px]"
                                    />
                                </div>

                                <!-- Vendor Filter -->
                                <div>
                                    <InputLabel for="vendor_filter" value="Filter by Vendor" />
                                    <select
                                        id="vendor_filter"
                                        v-model="selectedVendorFilter"
                                        class="mt-1 block w-full min-h-[44px] border-gray-500 focus:border-brand-500 focus:ring-brand-500 rounded-md shadow-sm"
                                    >
                                        <option value="">All Vendors</option>
                                        <option v-if="hasUnspecifiedVendorItems" value="unspecified">Unspecified</option>
                                        <option v-for="vendor in vendors" :key="vendor.id" :value="vendor.id">
                                            {{ vendor.name }}
                                        </option>
                                        <option v-for="trusted in trustedLocations" :key="`trusted-${trusted.id}`" :value="`trusted-${trusted.id}`">
                                            {{ trusted.name }} (Trusted Location)
                                        </option>
                                    </select>
                                </div>

                                <!-- Overdue Filter -->
                                <div class="flex items-end">
                                    <label class="flex items-center space-x-2 cursor-pointer min-h-[44px]">
                                        <input
                                            type="checkbox"
                                            v-model="showOverdueOnly"
                                            class="rounded text-brand-600 focus:ring-brand-500 w-5 h-5"
                                        />
                                        <span class="text-sm text-gray-700">Show Overdue Only</span>
                                    </label>
                                </div>

                                <!-- Clear Filters -->
                                <div class="flex items-end">
                                    <SecondaryButton
                                        @click="clearFilters"
                                        class="w-full justify-center min-h-[44px]"
                                        v-if="hasActiveFilters"
                                    >
                                        Clear Filters
                                    </SecondaryButton>
                                </div>
                            </div>

                            <!-- Results count -->
                            <div class="text-sm text-gray-600">
                                Showing {{ filteredAndSortedItems.length }} of {{ shoppingListItems.length }} items ({{ totalQuantity }} pieces)
                            </div>
                        </div>

                        <!-- Desktop Table View (hidden on mobile) -->
                        <div v-if="shoppingListItems.length > 0" class="hidden md:block">
                            <table class="w-full divide-y divide-gray-200">
                                <thead class="bg-gray-50">
                                    <tr>
                                        <th v-if="can.managePurchaseOrders" class="w-12 px-4 py-3 text-left">
                                            <input
                                                type="checkbox"
                                                v-model="selectAll"
                                                class="rounded border-gray-500"
                                            />
                                        </th>
                                        <th
                                            @click="sortBy('item_name')"
                                            class="px-4 py-3 text-left text-xs font-medium text-gray-500 uppercase cursor-pointer hover:bg-gray-100 select-none"
                                        >
                                            <div class="flex items-center space-x-1">
                                                <span>Item Name</span>
                                                <span v-if="sortColumn === 'item_name'" class="text-link">
                                                    {{ sortDirection === 'asc' ? '↑' : '↓' }}
                                                </span>
                                            </div>
                                        </th>
                                        <th
                                            @click="sortBy('quantity')"
                                            class="w-24 px-4 py-3 text-left text-xs font-medium text-gray-500 uppercase cursor-pointer hover:bg-gray-100 select-none"
                                        >
                                            <div class="flex items-center space-x-1">
                                                <span>Qty</span>
                                                <span v-if="sortColumn === 'quantity'" class="text-link">
                                                    {{ sortDirection === 'asc' ? '↑' : '↓' }}
                                                </span>
                                            </div>
                                        </th>
                                        <th
                                            @click="sortBy('vendor')"
                                            class="px-4 py-3 text-left text-xs font-medium text-gray-500 uppercase cursor-pointer hover:bg-gray-100 select-none"
                                        >
                                            <div class="flex items-center space-x-1">
                                                <span>Vendor</span>
                                                <span v-if="sortColumn === 'vendor'" class="text-link">
                                                    {{ sortDirection === 'asc' ? '↑' : '↓' }}
                                                </span>
                                            </div>
                                        </th>
                                        <th
                                            @click="sortBy('needed_by')"
                                            class="w-28 px-4 py-3 text-left text-xs font-medium text-gray-500 uppercase cursor-pointer hover:bg-gray-100 select-none"
                                        >
                                            <div class="flex items-center space-x-1">
                                                <span>Needed By</span>
                                                <span v-if="sortColumn === 'needed_by'" class="text-link">
                                                    {{ sortDirection === 'asc' ? '↑' : '↓' }}
                                                </span>
                                            </div>
                                        </th>
                                        <th class="px-4 py-3 text-left text-xs font-medium text-gray-500 uppercase">
                                            Notes
                                        </th>
                                        <th
                                            @click="sortBy('added_by')"
                                            class="w-32 px-4 py-3 text-left text-xs font-medium text-gray-500 uppercase cursor-pointer hover:bg-gray-100 select-none"
                                        >
                                            <div class="flex items-center space-x-1">
                                                <span>Added By</span>
                                                <span v-if="sortColumn === 'added_by'" class="text-link">
                                                    {{ sortDirection === 'asc' ? '↑' : '↓' }}
                                                </span>
                                            </div>
                                        </th>
                                        <th v-if="can.deleteShoppingListItems" class="w-16 px-4 py-3 text-left text-xs font-medium text-gray-500 uppercase">
                                            Remove
                                        </th>
                                    </tr>
                                </thead>
                                <tbody class="bg-surface divide-y divide-gray-200">
                                    <tr v-if="filteredAndSortedItems.length === 0">
                                        <td :colspan="(can.managePurchaseOrders ? 1 : 0) + (can.deleteShoppingListItems ? 1 : 0) + 7" class="px-6 py-12 text-center text-gray-500">
                                            No items match your filters. <button @click="clearFilters" class="text-link hover:text-brand-900 underline">Clear filters</button>
                                        </td>
                                    </tr>
                                    <tr v-for="item in filteredAndSortedItems" :key="item.id">
                                        <td v-if="can.managePurchaseOrders" class="px-4 py-4">
                                            <input
                                                type="checkbox"
                                                :value="item.id"
                                                v-model="selectedItems"
                                                class="rounded border-gray-500"
                                            />
                                        </td>
                                        <td class="px-4 py-4">
                                            <Link
                                                v-if="item.item_id"
                                                :href="route('locations.items.show', [location.id, item.item_id])"
                                                class="text-link hover:text-brand-900 break-words"
                                            >
                                                {{ item.item_name }}
                                            </Link>
                                            <span v-else class="break-words">{{ item.item_name }}</span>
                                        </td>
                                        <td class="px-4 py-4 whitespace-nowrap">
                                            <div class="flex items-center gap-2">
                                                <button
                                                    @click="decrementQuantity(item)"
                                                    :disabled="updatingItems.has(item.id)"
                                                    class="inline-flex items-center justify-center w-11 h-11 rounded-md border border-gray-300 bg-surface text-gray-700 hover:bg-gray-50 disabled:opacity-50 disabled:cursor-not-allowed focus:outline-none focus:ring-2 focus:ring-brand-500 focus:ring-offset-2"
                                                    aria-label="Decrease quantity"
                                                >
                                                    <svg class="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M20 12H4" />
                                                    </svg>
                                                </button>
                                                <input
                                                    type="number"
                                                    :value="getDisplayQuantity(item)"
                                                    @input="handleQuantityInput(item, $event)"
                                                    @blur="saveQuantity(item)"
                                                    @keydown="handleQuantityKeydown(item, $event)"
                                                    :disabled="updatingItems.has(item.id)"
                                                    min="1"
                                                    class="w-16 h-11 text-center font-medium border-gray-500 rounded-md shadow-sm focus:border-brand-500 focus:ring-brand-500 disabled:opacity-50 disabled:cursor-not-allowed"
                                                    aria-label="Quantity"
                                                />
                                                <button
                                                    @click="incrementQuantity(item)"
                                                    :disabled="updatingItems.has(item.id)"
                                                    class="inline-flex items-center justify-center w-11 h-11 rounded-md border border-gray-300 bg-surface text-gray-700 hover:bg-gray-50 disabled:opacity-50 disabled:cursor-not-allowed focus:outline-none focus:ring-2 focus:ring-brand-500 focus:ring-offset-2"
                                                    aria-label="Increase quantity"
                                                >
                                                    <svg class="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 4v16m8-8H4" />
                                                    </svg>
                                                </button>
                                            </div>
                                            <p v-if="packLabel(item)" class="mt-1 text-xs text-gray-500" data-test="pack-order">
                                                {{ packLabel(item) }}
                                            </p>
                                        </td>
                                        <td class="px-4 py-4">
                                            <a
                                                v-if="item.product_url || item.vendor?.product_link"
                                                :href="item.product_url || item.vendor?.product_link || ''"
                                                target="_blank"
                                                rel="noopener noreferrer"
                                                class="text-link hover:text-brand-900 break-words"
                                            >
                                                {{ item.vendor?.name || 'View Product' }}
                                            </a>
                                            <span v-else class="break-words">{{ sourceName(item) || '-' }}</span>
                                            <p v-if="item.trusted_location" class="text-xs text-gray-500">Trusted Location</p>
                                            <p v-if="item.trusted_location && !item.trusted_item_available" class="text-xs text-red-fg">No longer in their inventory</p>
                                        </td>
                                        <td class="px-4 py-4 whitespace-nowrap text-sm">
                                            <span :class="{ 'text-red-fg font-semibold': isOverdue(item.needed_by) }">
                                                {{ formatDateDisplay(item.needed_by) }}
                                            </span>
                                        </td>
                                        <td class="px-4 py-4 break-words text-sm">
                                            {{ item.notes || '-' }}
                                        </td>
                                        <td class="px-4 py-4 break-words text-sm">
                                            {{ item.added_by }}
                                        </td>
                                        <td v-if="can.deleteShoppingListItems" class="px-4 py-4 whitespace-nowrap">
                                            <button
                                                @click="removeItem(item.id)"
                                                class="text-red-fg hover:text-red-800"
                                                aria-label="Remove item from shopping list"
                                            >
                                                Remove
                                            </button>
                                        </td>
                                    </tr>
                                </tbody>
                            </table>
                        </div>

                        <!-- Mobile Card View (visible only on mobile) -->
                        <div v-if="shoppingListItems.length > 0" class="md:hidden space-y-4">
                            <!-- No results message -->
                            <div v-if="filteredAndSortedItems.length === 0" class="p-6 text-center text-gray-500">
                                No items match your filters. <button @click="clearFilters" class="text-link hover:text-brand-900 underline min-h-[44px]">Clear filters</button>
                            </div>

                            <!-- Mobile Cards -->
                            <div
                                v-for="item in filteredAndSortedItems"
                                :key="item.id"
                                class="bg-surface border border-gray-200 rounded-lg p-4"
                            >
                                <!-- Checkbox and Item Name Header -->
                                <div class="mb-3 flex items-start gap-3">
                                    <input
                                        v-if="can.managePurchaseOrders"
                                        type="checkbox"
                                        :value="item.id"
                                        v-model="selectedItems"
                                        class="rounded border-gray-500 mt-1 w-5 h-5"
                                    />
                                    <div class="flex-1">
                                        <Link
                                            v-if="item.item_id"
                                            :href="route('locations.items.show', [location.id, item.item_id])"
                                            class="text-sm font-semibold text-link hover:text-brand-900"
                                        >
                                            {{ item.item_name }}
                                        </Link>
                                        <span v-else class="text-sm font-semibold text-gray-900">{{ item.item_name }}</span>
                                    </div>
                                </div>

                                <!-- Overdue Badge -->
                                <div v-if="isOverdue(item.needed_by)" class="mb-3">
                                    <span class="inline-flex items-center rounded-full bg-red-100 px-2.5 py-0.5 text-xs font-medium text-red-800">
                                        Overdue
                                    </span>
                                </div>

                                <!-- Details Grid -->
                                <div class="grid grid-cols-2 gap-3 text-sm mb-4">
                                    <div>
                                        <span class="text-gray-500 text-xs block mb-2">Quantity</span>
                                        <div class="flex items-center gap-2">
                                            <button
                                                @click="decrementQuantity(item)"
                                                :disabled="updatingItems.has(item.id)"
                                                class="inline-flex items-center justify-center w-11 h-11 rounded-md border border-gray-300 bg-surface text-gray-700 hover:bg-gray-50 disabled:opacity-50 disabled:cursor-not-allowed focus:outline-none focus:ring-2 focus:ring-brand-500 focus:ring-offset-2"
                                                aria-label="Decrease quantity"
                                            >
                                                <svg class="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M20 12H4" />
                                                </svg>
                                            </button>
                                            <input
                                                type="number"
                                                :value="getDisplayQuantity(item)"
                                                @input="handleQuantityInput(item, $event)"
                                                @blur="saveQuantity(item)"
                                                @keydown="handleQuantityKeydown(item, $event)"
                                                :disabled="updatingItems.has(item.id)"
                                                min="1"
                                                class="w-16 h-11 text-center font-medium border-gray-500 rounded-md shadow-sm focus:border-brand-500 focus:ring-brand-500 disabled:opacity-50 disabled:cursor-not-allowed"
                                                aria-label="Quantity"
                                            />
                                            <button
                                                @click="incrementQuantity(item)"
                                                :disabled="updatingItems.has(item.id)"
                                                class="inline-flex items-center justify-center w-11 h-11 rounded-md border border-gray-300 bg-surface text-gray-700 hover:bg-gray-50 disabled:opacity-50 disabled:cursor-not-allowed focus:outline-none focus:ring-2 focus:ring-brand-500 focus:ring-offset-2"
                                                aria-label="Increase quantity"
                                            >
                                                <svg class="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 4v16m8-8H4" />
                                                </svg>
                                            </button>
                                        </div>
                                        <p v-if="packLabel(item)" class="mt-1 text-xs text-gray-500">
                                            {{ packLabel(item) }}
                                        </p>
                                    </div>
                                    <div>
                                        <span class="text-gray-500 text-xs">Needed By</span>
                                        <p :class="['font-medium', isOverdue(item.needed_by) ? 'text-red-fg' : 'text-gray-900']">
                                            {{ formatDateDisplay(item.needed_by) }}
                                        </p>
                                    </div>
                                    <div v-if="item.vendor || item.product_url || item.trusted_location">
                                        <span class="text-gray-500 text-xs">Vendor</span>
                                        <p class="font-medium text-gray-900">
                                            <a
                                                v-if="item.product_url || item.vendor?.product_link"
                                                :href="item.product_url || item.vendor?.product_link || ''"
                                                target="_blank"
                                                rel="noopener noreferrer"
                                                class="text-link hover:text-brand-900"
                                            >
                                                {{ item.vendor?.name || 'View Product' }}
                                            </a>
                                            <span v-else>{{ sourceName(item) }}</span>
                                            <span v-if="item.trusted_location" class="block text-xs text-gray-500">Trusted Location</span>
                                            <span v-if="item.trusted_location && !item.trusted_item_available" class="block text-xs text-red-fg">No longer in their inventory</span>
                                        </p>
                                    </div>
                                    <div>
                                        <span class="text-gray-500 text-xs">Added By</span>
                                        <p class="font-medium text-gray-900">{{ item.added_by }}</p>
                                    </div>
                                </div>

                                <!-- Notes -->
                                <div v-if="item.notes">
                                    <span class="text-gray-500 text-xs">Notes</span>
                                    <p class="text-sm text-gray-900 mt-1">{{ item.notes }}</p>
                                </div>

                                <div v-if="can.deleteShoppingListItems" class="mt-4">
                                    <DangerButton
                                        @click="removeItem(item.id)"
                                        class="w-full justify-center"
                                        aria-label="Remove item from shopping list"
                                    >
                                        Remove from List
                                    </DangerButton>
                                </div>
                            </div>
                        </div>

                        <div v-else class="p-6 text-center text-gray-500">
                            No items in shopping list. Click "Add Item" to get started.
                        </div>
                    </div>
                </div>
            </div>
        </div>

        <!-- Add Item Modal -->
        <Modal :show="showAddModal" @close="showAddModal = false">
            <div class="p-4 md:p-6">
                <h2 class="text-lg font-medium text-gray-900 mb-4">
                    Add Item to Shopping List
                </h2>

                <form @submit.prevent="submitAdd">
                    <div class="space-y-4">
                        <div>
                            <InputLabel for="item_name" value="Item Name" />
                            <TextInput
                                id="item_name"
                                v-model="addForm.item_name"
                                type="text"
                                class="mt-1 block w-full min-h-[44px]"
                                required
                            />
                            <InputError :message="addForm.errors.item_name" class="mt-2" />
                        </div>

                        <div>
                            <InputLabel for="product_url" value="Product URL (Optional)" />
                            <TextInput
                                id="product_url"
                                v-model="addForm.product_url"
                                type="url"
                                class="mt-1 block w-full min-h-[44px]"
                                placeholder="https://example.com/product"
                            />
                            <InputError :message="addForm.errors.product_url" class="mt-2" />
                        </div>

                        <div>
                            <InputLabel for="quantity" value="Quantity" />
                            <TextInput
                                id="quantity"
                                v-model="addForm.quantity"
                                type="number"
                                min="1"
                                class="mt-1 block w-full min-h-[44px]"
                            />
                            <InputError :message="addForm.errors.quantity" class="mt-2" />
                        </div>

                        <div>
                            <InputLabel for="vendor_id" value="Vendor (Optional)" />
                            <VendorSelectWithCreate
                                v-model="addForm.vendor_id"
                                :vendors="vendors"
                                :location-id="location.id"
                                :can-create-vendor="true"
                                id="vendor_id"
                            />
                            <InputError :message="addForm.errors.vendor_id" class="mt-2" />
                        </div>

                        <div>
                            <InputLabel for="needed_by" value="Needed By (Optional)" />
                            <TextInput
                                id="needed_by"
                                v-model="addForm.needed_by"
                                type="date"
                                class="mt-1 block w-full min-h-[44px]"
                            />
                            <InputError :message="addForm.errors.needed_by" class="mt-2" />
                        </div>

                        <div>
                            <InputLabel for="notes" value="Notes (Optional)" />
                            <textarea
                                id="notes"
                                v-model="addForm.notes"
                                class="mt-1 block w-full min-h-[88px] border-gray-500 focus:border-brand-500 focus:ring-brand-500 rounded-md shadow-sm"
                                rows="3"
                            ></textarea>
                            <InputError :message="addForm.errors.notes" class="mt-2" />
                        </div>
                    </div>

                    <div class="mt-6 flex flex-col sm:flex-row justify-end gap-3">
                        <SecondaryButton @click="showAddModal = false" class="w-full sm:w-auto justify-center min-h-[44px]">
                            Cancel
                        </SecondaryButton>
                        <PrimaryButton :disabled="addForm.processing" class="w-full sm:w-auto justify-center min-h-[44px]">
                            Add to List
                        </PrimaryButton>
                    </div>
                </form>
            </div>
        </Modal>

        <!-- BOM Import Modal -->
        <BomImportModal
            :show="showBomImportModal"
            :location-id="location.id"
            @close="showBomImportModal = false"
        />

        <!-- Missing Cart Items Modal -->
        <Modal :show="showMissingItemsModal" @close="showMissingItemsModal = false">
            <div class="p-4 md:p-6">
                <h2 class="text-lg font-medium text-gray-900 mb-4">
                    Some items couldn't be added automatically
                </h2>

                <p class="text-sm text-gray-600 mb-4">
                    {{ cartLinkResult?.resolved_count ? 'These items will need to be added to the cart manually:' : "We couldn't resolve any items for this vendor's cart automatically:" }}
                </p>

                <ul class="divide-y divide-gray-200 border border-gray-200 rounded-md">
                    <li
                        v-for="(missingItem, index) in cartLinkResult?.missing_items ?? []"
                        :key="index"
                        class="px-4 py-3"
                    >
                        <p class="text-sm font-medium text-gray-900">{{ missingItem.item_name }}</p>
                        <p class="text-sm text-gray-500">{{ missingItem.reason }}</p>
                    </li>
                </ul>

                <div class="mt-6 flex justify-end">
                    <SecondaryButton @click="showMissingItemsModal = false" class="w-full sm:w-auto justify-center min-h-[44px]">
                        Close
                    </SecondaryButton>
                </div>
            </div>
        </Modal>

        <!-- Shopify: confirm packs before opening the cart -->
        <Modal :show="showPackConfirmModal" @close="showPackConfirmModal = false">
            <div class="p-4 md:p-6">
                <h2 class="text-lg font-medium text-gray-900 mb-2">
                    Check what's being ordered
                </h2>

                <p class="text-sm text-gray-600 mb-4">
                    Some of these items are sold in packs, so the cart is filled with whole packs. Check the quantities before you go to {{ selectedVendorName }}.
                </p>

                <ul class="divide-y divide-gray-200 border border-gray-200 rounded-md mb-4">
                    <li
                        v-for="line in cartLinkResult?.order_lines ?? []"
                        :key="line.id"
                        class="px-4 py-3"
                    >
                        <p class="text-sm font-medium text-gray-900 break-words">{{ line.item_name }}</p>
                        <p class="text-sm text-gray-500">{{ describeCartLine(line) }}</p>
                    </li>
                </ul>

                <div class="flex flex-col sm:flex-row justify-between gap-3">
                    <PrimaryButton @click="openShopifyCart" class="w-full sm:w-auto justify-center min-h-[44px]">
                        Open {{ selectedVendorName }} Cart
                    </PrimaryButton>
                    <SecondaryButton @click="showPackConfirmModal = false" class="w-full sm:w-auto justify-center min-h-[44px]">
                        Cancel
                    </SecondaryButton>
                </div>
            </div>
        </Modal>

        <!-- BigCommerce Cart Items Modal -->
        <Modal :show="showCartItemsModal" @close="showCartItemsModal = false">
            <div class="p-4 md:p-6">
                <h2 class="text-lg font-medium text-gray-900 mb-2">
                    Add Items to {{ selectedVendorName }} Cart
                </h2>

                <p class="text-sm text-gray-600 mb-2">
                    {{ selectedVendorName }} doesn't support adding several items with one link, so click each one below — every click opens a new tab that adds just that item to your cart there, and checks it off here so it's ready for "Create Order from Selected".
                </p>

                <p class="text-xs text-gray-500 mb-4">
                    Stock was only checked as available/unavailable, not against these quantities — double-check quantities in the cart before ordering.
                </p>

                <ul class="divide-y divide-gray-200 border border-gray-200 rounded-md mb-4">
                    <li
                        v-for="line in cartLinkResult?.cart_lines ?? []"
                        :key="line.id"
                        class="flex items-center justify-between gap-3 px-4 py-3"
                    >
                        <span class="text-sm text-gray-900 break-words">{{ line.item_name }} ({{ describeCartLine(line) }})</span>
                        <SecondaryButton @click="addCartLineToCart(line)" class="min-h-[44px] whitespace-nowrap">
                            Add to Cart
                        </SecondaryButton>
                    </li>
                </ul>

                <div v-if="cartLinkResult?.missing_items?.length" class="mb-4">
                    <p class="text-sm font-medium text-gray-900 mb-2">These items couldn't be resolved automatically:</p>
                    <ul class="divide-y divide-gray-200 border border-gray-200 rounded-md">
                        <li
                            v-for="(missingItem, index) in cartLinkResult?.missing_items ?? []"
                            :key="index"
                            class="px-4 py-3"
                        >
                            <p class="text-sm font-medium text-gray-900">{{ missingItem.item_name }}</p>
                            <p class="text-sm text-gray-500">{{ missingItem.reason }}</p>
                        </li>
                    </ul>
                </div>

                <div class="flex flex-col sm:flex-row justify-between gap-3">
                    <PrimaryButton
                        v-if="cartLinkResult?.view_cart_url"
                        @click="openInNewTab(cartLinkResult.view_cart_url)"
                        class="w-full sm:w-auto justify-center min-h-[44px]"
                    >
                        View {{ selectedVendorName }} Cart
                    </PrimaryButton>
                    <SecondaryButton @click="showCartItemsModal = false" class="w-full sm:w-auto justify-center min-h-[44px]">
                        Close
                    </SecondaryButton>
                </div>
            </div>
        </Modal>
    </AuthenticatedLayout>
</template>

