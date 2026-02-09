<script setup lang="ts">
import { ref, computed } from 'vue';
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
    notes: string | null;
    product_url: string | null;
    needed_by: string | null;
    vendor: { id: number; name: string; product_link: string | null } | null;
    added_by: string;
    created_at: string;
}

interface Can {
    managePurchaseOrders: boolean;
    deleteShoppingListItems: boolean;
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
const selectedVendorFilter = ref<number | 'unspecified' | ''>('');
const showOverdueOnly = ref(false);
const sortColumn = ref<'item_name' | 'quantity' | 'vendor' | 'needed_by' | 'added_by' | null>(null);
const sortDirection = ref<'asc' | 'desc'>('asc');

const addForm = useForm({
    item_name: '',
    product_url: '',
    quantity: 1,
    notes: '',
    needed_by: '',
    vendor_id: '',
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
            items = items.filter(item => item.vendor === null);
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
                    aValue = a.vendor?.name.toLowerCase() || '';
                    bValue = b.vendor?.name.toLowerCase() || '';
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

// Format date to human-readable format
const formatDate = (dateString: string | null): string => {
    if (!dateString) return '-';
    const date = new Date(dateString);
    return date.toLocaleDateString('en-US', {
        year: 'numeric',
        month: 'short',
        day: 'numeric'
    });
};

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

const createOrderFromSelected = () => {
    if (selectedItems.value.length === 0) {
        alert('Please select at least one item.');
        return;
    }

    router.get(route('locations.purchase-orders.create', {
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
                <div class="overflow-hidden bg-white shadow-sm sm:rounded-lg">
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
                            </div>

                            <PrimaryButton
                                @click="createOrderFromSelected"
                                :disabled="selectedItems.length === 0"
                                v-if="can.managePurchaseOrders && shoppingListItems.length > 0"
                                class="min-h-[44px]"
                            >
                                Create Order from Selected ({{ selectedItems.length }})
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
                                @click="createOrderFromSelected"
                                :disabled="selectedItems.length === 0"
                                v-if="can.managePurchaseOrders && shoppingListItems.length > 0"
                                class="w-full justify-center min-h-[44px]"
                            >
                                Create Order from Selected ({{ selectedItems.length }})
                            </PrimaryButton>
                        </div>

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
                                        class="mt-1 block w-full min-h-[44px] border-gray-300 focus:border-indigo-500 focus:ring-indigo-500 rounded-md shadow-sm"
                                    >
                                        <option value="">All Vendors</option>
                                        <option v-if="hasUnspecifiedVendorItems" value="unspecified">Unspecified</option>
                                        <option v-for="vendor in vendors" :key="vendor.id" :value="vendor.id">
                                            {{ vendor.name }}
                                        </option>
                                    </select>
                                </div>

                                <!-- Overdue Filter -->
                                <div class="flex items-end">
                                    <label class="flex items-center space-x-2 cursor-pointer min-h-[44px]">
                                        <input
                                            type="checkbox"
                                            v-model="showOverdueOnly"
                                            class="rounded border-gray-300 text-indigo-600 focus:ring-indigo-500 w-5 h-5"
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
                                                class="rounded border-gray-300"
                                            />
                                        </th>
                                        <th
                                            @click="sortBy('item_name')"
                                            class="px-4 py-3 text-left text-xs font-medium text-gray-500 uppercase cursor-pointer hover:bg-gray-100 select-none"
                                        >
                                            <div class="flex items-center space-x-1">
                                                <span>Item Name</span>
                                                <span v-if="sortColumn === 'item_name'" class="text-indigo-600">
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
                                                <span v-if="sortColumn === 'quantity'" class="text-indigo-600">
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
                                                <span v-if="sortColumn === 'vendor'" class="text-indigo-600">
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
                                                <span v-if="sortColumn === 'needed_by'" class="text-indigo-600">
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
                                                <span v-if="sortColumn === 'added_by'" class="text-indigo-600">
                                                    {{ sortDirection === 'asc' ? '↑' : '↓' }}
                                                </span>
                                            </div>
                                        </th>
                                    </tr>
                                </thead>
                                <tbody class="bg-white divide-y divide-gray-200">
                                    <tr v-if="filteredAndSortedItems.length === 0">
                                        <td :colspan="(can.managePurchaseOrders ? 1 : 0) + 7" class="px-6 py-12 text-center text-gray-500">
                                            No items match your filters. <button @click="clearFilters" class="text-indigo-600 hover:text-indigo-900 underline">Clear filters</button>
                                        </td>
                                    </tr>
                                    <tr v-for="item in filteredAndSortedItems" :key="item.id">
                                        <td v-if="can.managePurchaseOrders" class="px-4 py-4">
                                            <input
                                                type="checkbox"
                                                :value="item.id"
                                                v-model="selectedItems"
                                                class="rounded border-gray-300"
                                            />
                                        </td>
                                        <td class="px-4 py-4">
                                            <Link
                                                v-if="item.item_id"
                                                :href="route('locations.items.show', [location.id, item.item_id])"
                                                class="text-indigo-600 hover:text-indigo-900 break-words"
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
                                                    class="inline-flex items-center justify-center w-11 h-11 rounded-md border border-gray-300 bg-white text-gray-700 hover:bg-gray-50 disabled:opacity-50 disabled:cursor-not-allowed focus:outline-none focus:ring-2 focus:ring-indigo-500 focus:ring-offset-2"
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
                                                    class="w-16 h-11 text-center font-medium border-gray-300 rounded-md shadow-sm focus:border-indigo-500 focus:ring-indigo-500 disabled:opacity-50 disabled:cursor-not-allowed"
                                                    aria-label="Quantity"
                                                />
                                                <button
                                                    @click="incrementQuantity(item)"
                                                    :disabled="updatingItems.has(item.id)"
                                                    class="inline-flex items-center justify-center w-11 h-11 rounded-md border border-gray-300 bg-white text-gray-700 hover:bg-gray-50 disabled:opacity-50 disabled:cursor-not-allowed focus:outline-none focus:ring-2 focus:ring-indigo-500 focus:ring-offset-2"
                                                    aria-label="Increase quantity"
                                                >
                                                    <svg class="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 4v16m8-8H4" />
                                                    </svg>
                                                </button>
                                            </div>
                                        </td>
                                        <td class="px-4 py-4">
                                            <a
                                                v-if="item.product_url || item.vendor?.product_link"
                                                :href="item.product_url || item.vendor?.product_link || ''"
                                                target="_blank"
                                                rel="noopener noreferrer"
                                                class="text-indigo-600 hover:text-indigo-900 break-words"
                                            >
                                                {{ item.vendor?.name || 'View Product' }}
                                            </a>
                                            <span v-else class="break-words">{{ item.vendor?.name || '-' }}</span>
                                        </td>
                                        <td class="px-4 py-4 whitespace-nowrap text-sm">
                                            <span :class="{ 'text-red-600 font-semibold': isOverdue(item.needed_by) }">
                                                {{ formatDate(item.needed_by) }}
                                            </span>
                                        </td>
                                        <td class="px-4 py-4 break-words text-sm">
                                            {{ item.notes || '-' }}
                                        </td>
                                        <td class="px-4 py-4 break-words text-sm">
                                            {{ item.added_by }}
                                        </td>
                                    </tr>
                                </tbody>
                            </table>
                        </div>

                        <!-- Mobile Card View (visible only on mobile) -->
                        <div v-if="shoppingListItems.length > 0" class="md:hidden space-y-4">
                            <!-- No results message -->
                            <div v-if="filteredAndSortedItems.length === 0" class="p-6 text-center text-gray-500">
                                No items match your filters. <button @click="clearFilters" class="text-indigo-600 hover:text-indigo-900 underline min-h-[44px]">Clear filters</button>
                            </div>

                            <!-- Mobile Cards -->
                            <div
                                v-for="item in filteredAndSortedItems"
                                :key="item.id"
                                class="bg-white border border-gray-200 rounded-lg p-4"
                            >
                                <!-- Checkbox and Item Name Header -->
                                <div class="mb-3 flex items-start gap-3">
                                    <input
                                        v-if="can.managePurchaseOrders"
                                        type="checkbox"
                                        :value="item.id"
                                        v-model="selectedItems"
                                        class="rounded border-gray-300 mt-1 w-5 h-5"
                                    />
                                    <div class="flex-1">
                                        <Link
                                            v-if="item.item_id"
                                            :href="route('locations.items.show', [location.id, item.item_id])"
                                            class="text-sm font-semibold text-indigo-600 hover:text-indigo-900"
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
                                                class="inline-flex items-center justify-center w-11 h-11 rounded-md border border-gray-300 bg-white text-gray-700 hover:bg-gray-50 disabled:opacity-50 disabled:cursor-not-allowed focus:outline-none focus:ring-2 focus:ring-indigo-500 focus:ring-offset-2"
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
                                                class="w-16 h-11 text-center font-medium border-gray-300 rounded-md shadow-sm focus:border-indigo-500 focus:ring-indigo-500 disabled:opacity-50 disabled:cursor-not-allowed"
                                                aria-label="Quantity"
                                            />
                                            <button
                                                @click="incrementQuantity(item)"
                                                :disabled="updatingItems.has(item.id)"
                                                class="inline-flex items-center justify-center w-11 h-11 rounded-md border border-gray-300 bg-white text-gray-700 hover:bg-gray-50 disabled:opacity-50 disabled:cursor-not-allowed focus:outline-none focus:ring-2 focus:ring-indigo-500 focus:ring-offset-2"
                                                aria-label="Increase quantity"
                                            >
                                                <svg class="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 4v16m8-8H4" />
                                                </svg>
                                            </button>
                                        </div>
                                    </div>
                                    <div>
                                        <span class="text-gray-500 text-xs">Needed By</span>
                                        <p :class="['font-medium', isOverdue(item.needed_by) ? 'text-red-600' : 'text-gray-900']">
                                            {{ formatDate(item.needed_by) }}
                                        </p>
                                    </div>
                                    <div v-if="item.vendor || item.product_url">
                                        <span class="text-gray-500 text-xs">Vendor</span>
                                        <p class="font-medium text-gray-900">
                                            <a
                                                v-if="item.product_url || item.vendor?.product_link"
                                                :href="item.product_url || item.vendor?.product_link || ''"
                                                target="_blank"
                                                rel="noopener noreferrer"
                                                class="text-indigo-600 hover:text-indigo-900"
                                            >
                                                {{ item.vendor?.name || 'View Product' }}
                                            </a>
                                            <span v-else>{{ item.vendor?.name }}</span>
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
                                class="mt-1 block w-full min-h-[88px] border-gray-300 focus:border-indigo-500 focus:ring-indigo-500 rounded-md shadow-sm"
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
    </AuthenticatedLayout>
</template>

