<script setup lang="ts">
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import { Head, Link, useForm, router } from '@inertiajs/vue3';
import { computed, ref } from 'vue';
import BackButton from '@/Components/BackButton.vue';
import PrimaryButton from '@/Components/PrimaryButton.vue';
import SecondaryButton from '@/Components/SecondaryButton.vue';
import InputLabel from '@/Components/InputLabel.vue';
import TextInput from '@/Components/TextInput.vue';
import InputError from '@/Components/InputError.vue';
import DangerButton from '@/Components/DangerButton.vue';
import Modal from '@/Components/Modal.vue';
import { decimalToFraction } from '@/Utils/fractionUtils';
import { formatDateTime } from '@/Utils/dateUtils';
import { formatCurrency } from '@/Utils/currencyUtils';

interface Checkout {
    id: number;
    quantity: number;
    checked_out_at: string;
    expected_return_at: string | null;
    notes: string | null;
    user: { id: number; name: string };
    borrowing_location: { id: number; name: string } | null;
    transfer_item_id: number | null;
    can_checkin: boolean;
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

interface CustomFieldDefinition {
    name: string;
    type: string;
    required: boolean;
    options: string[];
    sort_order?: number;
}

interface Category {
    id: number;
    name: string;
    custom_fields?: CustomFieldDefinition[] | null;
}

interface StorageLocation {
    id: number;
    name: string;
    path: string;
}

interface Item {
    id: number;
    name: string;
    sku: string | null;
    price: number | null;
    cost: number | null;
    quantity_on_hand: number;
    checked_out_quantity: number;
    pending_transfer_quantity: number;
    available_quantity: number;
    restock_threshold: number | null;
    consumable: boolean;
    notes: string | null;
    storage_location: string | null;
    storage_locations: StorageLocation[];
    storage_location_display: string | null;
    active_checkouts: Checkout[];
    categories: Category[];
    vendors: Vendor[];
    custom_field_values: Record<string, any> | null;
}

interface Location {
    id: number;
    name: string;
}

interface HistoryEntry {
    id: number;
    event_type: string;
    quantity_change: number | null;
    notes: string | null;
    metadata: Record<string, any> | null;
    created_at: string;
    user: { id: number; name: string } | null;
    source_type?: string;
    transfer?: { id: number } | null;
}

interface PaginatedHistory {
    data: HistoryEntry[];
    current_page: number;
    last_page: number;
    per_page: number;
    total: number;
    links: { url: string | null; label: string; active: boolean }[];
}

const props = defineProps<{
    location: Location;
    item: Item;
    history: PaginatedHistory | null;
    canManageInventory: boolean;
    canAdjustStock: boolean;
    canViewHistory: boolean;
    returnUrl: string;
    shoppingListQuantity: number;
    onOrderQuantity: number;
}>();

const checkoutForm = useForm({
    quantity: 1,
    expected_return_at: '',
    notes: '',
    confirm_overbook: false,
});

const adjustForm = useForm({
    amount: '0',
    reason: '',
    confirm_negative: false,
});

const adjustSign = ref<'+' | '-'>('+');

const parseToAbsoluteNumber = (value: string): number => Math.abs(parseInt(value) || 0);

const applyAdjustSign = (absVal: number) => {
    adjustForm.amount = adjustSign.value === '-' ? (-absVal).toString() : absVal.toString();
};

const adjustAbsAmount = computed({
    get() {
        return parseToAbsoluteNumber(adjustForm.amount).toString();
    },
    set(newVal: string) {
        applyAdjustSign(parseToAbsoluteNumber(newVal));
    },
});

const toggleAdjustSign = () => {
    adjustSign.value = adjustSign.value === '+' ? '-' : '+';
    applyAdjustSign(parseToAbsoluteNumber(adjustForm.amount));
};

const showAddToShoppingListModal = ref(false);
const showNegativeAdjustmentModal = ref(false);
const negativeAdjustmentWarning = ref('');

const addToShoppingListForm = useForm({
    quantity: 1,
    notes: '',
    needed_by: '',
    vendor_id: '',
});

// Check if item has multiple vendors
const hasMultipleVendors = computed(() => {
    return props.item.vendors && props.item.vendors.length >= 2;
});

// Get preferred vendor if one exists
const preferredVendor = computed(() => {
    if (!props.item.vendors) return null;
    return props.item.vendors.find(v => v.pivot?.preference === 'preferred') || null;
});

// Get default vendor ID (preferred vendor or first vendor if only one, or empty string)
const defaultVendorId = computed(() => {
    if (preferredVendor.value) {
        return preferredVendor.value.id.toString();
    }
    if (props.item.vendors && props.item.vendors.length === 1) {
        return props.item.vendors[0].id.toString();
    }
    return '';
});

// Open modal and set default vendor
const openAddToShoppingListModal = () => {
    addToShoppingListForm.reset();
    addToShoppingListForm.vendor_id = defaultVendorId.value;
    showAddToShoppingListModal.value = true;
};

const submitAddToShoppingList = () => {
    addToShoppingListForm.post(
        route('locations.items.add-to-shopping-list', [props.location.id, props.item.id]),
        {
            onSuccess: () => {
                showAddToShoppingListModal.value = false;
                addToShoppingListForm.reset();
            },
        }
    );
};

const checkout = () => {
    checkoutForm.post(route('locations.items.checkout', [props.location.id, props.item.id]) + `?returnUrl=${encodeURIComponent(props.returnUrl)}`, {
        onSuccess: () => {
            checkoutForm.reset();
            checkoutForm.confirm_overbook = false;
        },
    });
};

const confirmOverbookCheckout = () => {
    checkoutForm.confirm_overbook = true;
    checkout();
};

const adjust = () => {
    // Client-side validation: Check if adjustment would result in negative inventory
    const amount = parseInt(adjustForm.amount) || 0;
    const newQuantityOnHand = props.item.quantity_on_hand + amount;
    const checkedOutQuantity = props.item.checked_out_quantity;
    const pendingTransferQuantity = props.item.pending_transfer_quantity;
    const newAvailableQuantity = newQuantityOnHand - checkedOutQuantity - pendingTransferQuantity;

    // If confirm_negative is already set, proceed with submission
    if (adjustForm.confirm_negative) {
        submitAdjustment();
        return;
    }

    // Check if quantity on hand would go negative
    if (newQuantityOnHand < 0) {
        negativeAdjustmentWarning.value = `⚠️ This adjustment will result in negative inventory: ${newQuantityOnHand} items on hand.\n\n` +
            `Current quantity on hand: ${props.item.quantity_on_hand}\n` +
            `Adjustment amount: ${amount}\n\n` +
            `This means you'll be recording inventory you don't physically have.\n\n` +
            `Do you want to proceed?`;
        showNegativeAdjustmentModal.value = true;
        return;
    }

    // Check if available quantity would go negative (but quantity on hand is still positive)
    if (newAvailableQuantity < 0) {
        negativeAdjustmentWarning.value = `⚠️ This adjustment will result in negative available quantity: ${newAvailableQuantity} items available.\n\n` +
            `Current quantity on hand: ${props.item.quantity_on_hand}\n` +
            `Currently checked out: ${checkedOutQuantity}\n` +
            `Pending transfers: ${pendingTransferQuantity}\n` +
            `New quantity on hand: ${newQuantityOnHand}\n\n` +
            `This means you'll have more items committed than physically available.\n\n` +
            `Do you want to proceed?`;
        showNegativeAdjustmentModal.value = true;
        return;
    }

    // No issues, submit normally
    submitAdjustment();
};

const submitAdjustment = () => {
    adjustForm.post(route('locations.items.adjust', [props.location.id, props.item.id]) + `?returnUrl=${encodeURIComponent(props.returnUrl)}`, {
        onSuccess: () => {
            adjustForm.reset();
            adjustForm.confirm_negative = false;
            adjustSign.value = '+';
            showNegativeAdjustmentModal.value = false;
        },
        onError: () => {
            // If backend validation fails (safety net), close modal
            showNegativeAdjustmentModal.value = false;
        },
    });
};

const confirmNegativeAdjustment = () => {
    adjustForm.confirm_negative = true;
    showNegativeAdjustmentModal.value = false;
    submitAdjustment();
};

const cancelNegativeAdjustment = () => {
    showNegativeAdjustmentModal.value = false;
    adjustForm.confirm_negative = false;
};

const returnCheckout = (checkoutId: number) => {
    router.post(route('locations.items.checkin', [props.location.id, props.item.id, checkoutId]) + `?returnUrl=${encodeURIComponent(props.returnUrl)}`);
};

const formatDate = (dateString: string) => formatDateTime(dateString);

const hasCustomFields = props.item.custom_field_values && Object.keys(props.item.custom_field_values).length > 0;

// Sort vendors by preference: preferred first, then neutral, then discouraged
const sortedVendors = computed(() => {
    if (!props.item.vendors || props.item.vendors.length === 0) return [];

    const preferenceOrder: Record<string, number> = {
        'preferred': 0,
        '': 1,
        'discouraged': 2,
    };

    return [...props.item.vendors].sort((a, b) => {
        const prefA = a.pivot?.preference || '';
        const prefB = b.pivot?.preference || '';
        return (preferenceOrder[prefA] ?? 1) - (preferenceOrder[prefB] ?? 1);
    });
});

// Build a sorted list of custom field entries based on category definitions
const sortedCustomFieldEntries = computed(() => {
    if (!props.item.custom_field_values) return [];

    // Build a map of field name -> sort_order from category custom_fields
    // Track original index for fields without sort_order
    const fieldOrderMap = new Map<string, number>();
    let fieldIndex = 0;
    props.item.categories.forEach(cat => {
        if (cat.custom_fields && Array.isArray(cat.custom_fields)) {
            cat.custom_fields.forEach(field => {
                const existingOrder = fieldOrderMap.get(field.name);
                // Use sort_order if set, otherwise use index-based order
                const fieldOrder = field.sort_order ?? (fieldIndex * 10);
                if (existingOrder === undefined || fieldOrder < existingOrder) {
                    fieldOrderMap.set(field.name, fieldOrder);
                }
                fieldIndex++;
            });
        }
    });

    // Convert custom_field_values to sorted array of [key, value] pairs
    // For fields not in any category definition, use a high default order
    const entries = Object.entries(props.item.custom_field_values);
    return entries.sort((a, b) => {
        const orderA = fieldOrderMap.get(a[0]) ?? 9999;
        const orderB = fieldOrderMap.get(b[0]) ?? 9999;
        if (orderA !== orderB) return orderA - orderB;
        return a[0].localeCompare(b[0]);
    });
});

// Get custom field type by name from item's categories
function getCustomFieldType(fieldName: string): string | null {
    if (!props.item.categories) return null;

    for (const category of props.item.categories) {
        if (category.custom_fields) {
            const field = category.custom_fields.find(f => f.name === fieldName);
            if (field) return field.type;
        }
    }
    return null;
}

function formatCustomFieldValue(fieldName: string, value: any): string {
    if (value === null || value === undefined || value === '') {
        return '—';
    }
    if (typeof value === 'boolean') {
        return value ? 'Yes' : 'No';
    }
    if (Array.isArray(value)) {
        return value.join(', ') || '—';
    }

    // Format number fields as fractions when appropriate
    const fieldType = getCustomFieldType(fieldName);
    if (fieldType === 'number' && typeof value === 'number') {
        return decimalToFraction(value);
    }

    return String(value);
}

// Format event type for display
function formatEventType(eventType: string): string {
    const eventTypeMap: Record<string, string> = {
        'created': 'Created',
        'updated': 'Updated',
        'deleted': 'Deleted',
        'stock_adjustment': 'Stock Adjustment',
        'checkout': 'Checked Out',
        'checkin': 'Checked In',
        'transferred': 'Transferred',
        'merged': 'Merged',
        'loan_returned': 'Loan Returned',
        'imported': 'Imported',
        'transfer_requested': 'Transfer Requested',
        'transfer_rejected': 'Transfer Rejected',
        'transfer_cancelled': 'Transfer Cancelled',
        'transfer_receiver_approved': 'Transfer Approved',
        'transfer_price_override_rejected': 'Price Override Rejected',
        'purchase_order_received': 'Purchase Order Received',
        'purchase_order_unreceived': 'Purchase Order Un-received',
        // Legacy event types (for backwards compatibility)
        'transfer_out': 'Transferred Out',
        'transfer_in': 'Transferred In',
        'loan_out': 'Loaned Out',
        'loan_return': 'Loan Returned',
        'restored': 'Restored',
    };
    return eventTypeMap[eventType] || eventType.replace(/_/g, ' ').replace(/\b\w/g, c => c.toUpperCase());
}

// Get CSS class for event type badge
function getEventTypeClass(eventType: string): string {
    const positiveEvents = [
        'created',
        'checkin',
        'loan_returned',
        'imported',
        'transfer_receiver_approved',
        // Legacy
        'transfer_in',
        'loan_return',
        'restored'
    ];
    const negativeEvents = [
        'deleted',
        'checkout',
        'transferred',
        'transfer_rejected',
        'transfer_cancelled',
        'transfer_price_override_rejected',
        // Legacy
        'transfer_out',
        'loan_out'
    ];
    const neutralEvents = [
        'updated',
        'stock_adjustment',
        'merged',
        'transfer_requested'
    ];

    if (positiveEvents.includes(eventType)) {
        return 'bg-green-100 text-green-800';
    }
    if (negativeEvents.includes(eventType)) {
        return 'bg-red-100 text-red-800';
    }
    if (neutralEvents.includes(eventType)) {
        return 'bg-blue-100 text-blue-800';
    }
    return 'bg-gray-100 text-gray-800';
}

// Format quantity change with + or - sign
function formatQuantityChange(change: number | null): string {
    if (change === null || change === 0) return '—';
    return change > 0 ? `+${change}` : `${change}`;
}

// Get color class for quantity change
function getQuantityChangeClass(change: number | null): string {
    if (change === null || change === 0) return 'text-gray-500';
    return change > 0 ? 'text-green-600' : 'text-red-600';
}

// Check if a history row is clickable (transfer-related)
function isRowClickable(entry: HistoryEntry): boolean {
    return entry.source_type === 'transfer' && !!entry.transfer?.id;
}

// Get navigation URL for clickable rows
function getRowNavigationUrl(entry: HistoryEntry): string | null {
    if (!isRowClickable(entry)) return null;
    return route('locations.transfers.show', [props.location.id, entry.transfer!.id]);
}

// Handle row click navigation
function handleRowClick(entry: HistoryEntry, event: MouseEvent) {
    // Prevent navigation if clicking on a link or button
    const target = event.target as HTMLElement;
    if (target.tagName === 'A' || target.tagName === 'BUTTON' || target.closest('a, button')) {
        return;
    }

    const url = getRowNavigationUrl(entry);
    if (url) {
        router.visit(url);
    }
}
</script>

<template>
    <Head :title="`${item.name} - ${location.name}`" />

    <AuthenticatedLayout>
        <template #header>
            <div class="flex flex-col sm:flex-row sm:items-center sm:justify-between gap-3">
                <div class="flex items-center gap-4">
                    <BackButton :href="returnUrl" aria-label="Back to items" />
                    <h2 class="text-xl font-semibold leading-tight text-gray-800">{{ item.name }}</h2>
                </div>
                <!-- Desktop buttons -->
                <div v-if="canManageInventory" class="hidden sm:flex items-center gap-2">
                    <SecondaryButton
                        @click="openAddToShoppingListModal"
                        class="flex items-center gap-2 min-h-[44px]"
                    >
                        <svg class="h-4 w-4" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M3 3h2l.4 2M7 13h10l4-8H5.4M7 13L5.4 5M7 13l-2.293 2.293c-.63.63-.184 1.707.707 1.707H17m0 0a2 2 0 100 4 2 2 0 000-4zm-8 2a2 2 0 11-4 0 2 2 0 014 0z" />
                        </svg>
                        Add to Shopping List
                    </SecondaryButton>
                    <Link :href="route('locations.transfers.create', { location: location.id, item_id: item.id })">
                        <SecondaryButton class="flex items-center gap-2 min-h-[44px]">
                            <svg class="h-4 w-4" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M8 7h12m0 0l-4-4m4 4l-4 4m0 6H4m0 0l4 4m-4-4l4-4" />
                            </svg>
                            Transfer
                        </SecondaryButton>
                    </Link>
                    <Link :href="route('locations.items.edit', { location: location.id, item: item.id, returnUrl: returnUrl })">
                        <PrimaryButton class="min-h-[44px]">Edit</PrimaryButton>
                    </Link>
                </div>
                <!-- Mobile buttons (stacked) -->
                <div v-if="canManageInventory" class="flex sm:hidden flex-col gap-2">
                    <Link :href="route('locations.items.edit', { location: location.id, item: item.id, returnUrl: returnUrl })" class="w-full">
                        <PrimaryButton class="w-full justify-center min-h-[44px]">Edit Item</PrimaryButton>
                    </Link>
                    <SecondaryButton
                        @click="openAddToShoppingListModal"
                        class="w-full justify-center min-h-[44px]"
                    >
                        <svg class="h-4 w-4 mr-2" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M3 3h2l.4 2M7 13h10l4-8H5.4M7 13L5.4 5M7 13l-2.293 2.293c-.63.63-.184 1.707.707 1.707H17m0 0a2 2 0 100 4 2 2 0 000-4zm-8 2a2 2 0 11-4 0 2 2 0 014 0z" />
                        </svg>
                        Add to Shopping List
                    </SecondaryButton>
                    <Link :href="route('locations.transfers.create', { location: location.id, item_id: item.id })" class="w-full">
                        <SecondaryButton class="w-full justify-center min-h-[44px]">
                            <svg class="h-4 w-4 mr-2" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M8 7h12m0 0l-4-4m4 4l-4 4m0 6H4m0 0l4 4m-4-4l4-4" />
                            </svg>
                            Transfer Item
                        </SecondaryButton>
                    </Link>
                </div>
            </div>
        </template>

        <div class="py-12">
            <div class="mx-auto max-w-7xl sm:px-6 lg:px-8 space-y-6">
                <!-- Item Details -->
                <div class="overflow-hidden bg-white shadow-sm sm:rounded-lg">
                    <div class="p-6">
                        <h3 class="text-lg font-medium text-gray-900 mb-4">Item Details</h3>
                        <dl class="grid grid-cols-1 gap-4 sm:grid-cols-2">
                            <div v-if="item.sku">
                                <dt class="text-sm font-medium text-gray-500">SKU</dt>
                                <dd class="mt-1 text-sm text-gray-900">{{ item.sku }}</dd>
                            </div>
                            <div>
                                <dt class="text-sm font-medium text-gray-500">Price</dt>
                                <dd class="mt-1 text-sm text-gray-900">
                                    <template v-if="item.price !== null">{{ formatCurrency(item.price) }}</template>
                                    <span v-else class="text-gray-400">—</span>
                                </dd>
                                <p class="mt-0.5 text-xs text-gray-500">Transfer price to other locations</p>
                            </div>
                            <div>
                                <dt class="text-sm font-medium text-gray-500">Cost</dt>
                                <dd class="mt-1 text-sm text-gray-900">
                                    <template v-if="item.cost !== null">{{ formatCurrency(item.cost) }}</template>
                                    <span v-else class="text-gray-400">—</span>
                                </dd>
                                <p class="mt-0.5 text-xs text-gray-500">Purchase cost from vendors</p>
                            </div>
                            <div>
                                <dt class="text-sm font-medium text-gray-500">Quantity on Hand</dt>
                                <dd :class="['mt-1 text-sm font-semibold', item.restock_threshold !== null && item.quantity_on_hand <= item.restock_threshold ? 'text-red-600' : 'text-gray-900']">
                                    {{ item.quantity_on_hand }}
                                    <span v-if="item.restock_threshold !== null && item.quantity_on_hand <= item.restock_threshold" class="text-xs">(Low Stock)</span>
                                </dd>
                            </div>
                            <div>
                                <dt class="text-sm font-medium text-gray-500">Checked Out</dt>
                                <dd class="mt-1 text-sm text-gray-900">
                                    <template v-if="item.checked_out_quantity > 0">
                                        <span class="text-orange-600 font-semibold">{{ item.checked_out_quantity }}</span>
                                    </template>
                                    <template v-else>0</template>
                                </dd>
                            </div>
                            <div>
                                <dt class="text-sm font-medium text-gray-500">Pending Transfers</dt>
                                <dd class="mt-1 text-sm text-gray-900">
                                    <template v-if="item.pending_transfer_quantity > 0">
                                        <span class="text-blue-600 font-semibold">{{ item.pending_transfer_quantity }}</span>
                                    </template>
                                    <template v-else>0</template>
                                </dd>
                                <p class="mt-0.5 text-xs text-gray-500">Committed to outgoing transfers</p>
                            </div>
                            <div>
                                <dt class="text-sm font-medium text-gray-500">Available for Checkout</dt>
                                <dd class="mt-1 text-sm font-semibold" :class="item.available_quantity > 0 ? 'text-green-600' : 'text-red-600'">
                                    {{ item.available_quantity }}
                                </dd>
                            </div>
                            <div v-if="shoppingListQuantity > 0">
                                <dt class="text-sm font-medium text-gray-500">In Shopping List</dt>
                                <dd class="mt-1 text-sm text-gray-900">
                                    <Link
                                        :href="route('locations.shopping-list.index', location.id)"
                                        class="text-indigo-600 hover:text-indigo-900 font-semibold"
                                    >
                                        {{ shoppingListQuantity }}
                                    </Link>
                                </dd>
                                <p class="mt-0.5 text-xs text-gray-500">Needed for purchase</p>
                            </div>
                            <div v-if="onOrderQuantity > 0">
                                <dt class="text-sm font-medium text-gray-500">On Order</dt>
                                <dd class="mt-1 text-sm text-gray-900">
                                    <span class="text-purple-600 font-semibold">{{ onOrderQuantity }}</span>
                                </dd>
                                <p class="mt-0.5 text-xs text-gray-500">From purchase orders and transfers</p>
                            </div>
                            <div>
                                <dt class="text-sm font-medium text-gray-500">Restock Threshold</dt>
                                <dd class="mt-1 text-sm text-gray-900">
                                    <template v-if="item.restock_threshold !== null">{{ item.restock_threshold }}</template>
                                    <span v-else class="text-gray-400">Not tracked</span>
                                </dd>
                            </div>
                            <div>
                                <dt class="text-sm font-medium text-gray-500">Type</dt>
                                <dd class="mt-1 text-sm text-gray-900">{{ item.consumable ? 'Consumable' : 'Durable' }}</dd>
                            </div>
                            <div v-if="item.storage_locations?.length > 0 || item.storage_location">
                                <dt class="text-sm font-medium text-gray-500">Storage Location{{ item.storage_locations?.length > 1 ? 's' : '' }}</dt>
                                <dd class="mt-1">
                                    <!-- Hierarchical storage locations as badges -->
                                    <div v-if="item.storage_locations?.length > 0" class="flex flex-wrap gap-1">
                                        <span
                                            v-for="loc in item.storage_locations"
                                            :key="loc.id"
                                            class="inline-flex items-center px-2 py-0.5 rounded text-xs font-medium bg-indigo-100 text-indigo-800"
                                        >
                                            {{ loc.path }}
                                        </span>
                                    </div>
                                    <!-- Freeform storage location -->
                                    <div v-if="item.storage_location && item.storage_locations?.length === 0" class="text-sm text-gray-900">
                                        {{ item.storage_location }}
                                    </div>
                                    <div v-else-if="item.storage_location" class="mt-1 text-sm text-gray-600">
                                        <span class="text-xs text-gray-500">Additional:</span> {{ item.storage_location }}
                                    </div>
                                </dd>
                            </div>
                            <div v-if="item.categories && item.categories.length > 0">
                                <dt class="text-sm font-medium text-gray-500">Categories</dt>
                                <dd class="mt-1 text-sm text-gray-900">
                                    <span v-for="(category, index) in item.categories" :key="category.id">
                                        {{ category.name }}<span v-if="index < item.categories.length - 1">, </span>
                                    </span>
                                </dd>
                            </div>
                            <div v-if="item.notes" class="sm:col-span-2">
                                <dt class="text-sm font-medium text-gray-500">Notes</dt>
                                <dd class="mt-1 text-sm text-gray-900">{{ item.notes }}</dd>
                            </div>
                        </dl>
                    </div>
                </div>

                <!-- Custom Fields Section -->
                <div v-if="hasCustomFields" class="overflow-hidden bg-white shadow-sm sm:rounded-lg">
                    <div class="p-6">
                        <h3 class="text-lg font-medium text-gray-900 mb-4">Custom Fields</h3>
                        <dl class="grid grid-cols-1 gap-4 sm:grid-cols-2">
                            <div v-for="[key, value] in sortedCustomFieldEntries" :key="key">
                                <dt class="text-sm font-medium text-gray-500">{{ key }}</dt>
                                <dd class="mt-1 text-sm text-gray-900">{{ formatCustomFieldValue(key, value) }}</dd>
                            </div>
                        </dl>
                    </div>
                </div>

                <!-- Vendors Section -->
                <div v-if="item.vendors && item.vendors.length > 0" class="overflow-hidden bg-white shadow-sm sm:rounded-lg">
                    <div class="p-6">
                        <h3 class="text-lg font-medium text-gray-900 mb-4">Vendors</h3>

                        <!-- Desktop Table View (hidden on mobile) -->
                        <div class="hidden md:block overflow-x-auto">
                            <table class="min-w-full divide-y divide-gray-200">
                                <thead class="bg-gray-50">
                                    <tr>
                                        <th class="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">Vendor</th>
                                        <th class="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">Preference</th>
                                        <th class="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">Item Number</th>
                                        <th class="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">Vendor SKU</th>
                                        <th class="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">Product Link</th>
                                    </tr>
                                </thead>
                                <tbody class="bg-white divide-y divide-gray-200">
                                    <tr v-for="vendor in sortedVendors" :key="vendor.id">
                                        <td class="px-6 py-4 whitespace-nowrap text-sm font-medium text-gray-900">
                                            {{ vendor.name }}
                                            <span v-if="vendor.is_global" class="ml-1 text-xs text-gray-500">(Global)</span>
                                        </td>
                                        <td class="px-6 py-4 whitespace-nowrap text-sm">
                                            <span v-if="vendor.pivot?.preference === 'preferred'" class="inline-flex items-center gap-1 px-2 py-1 text-xs font-medium rounded-full bg-green-100 text-green-800">
                                                <svg class="w-3 h-3" fill="currentColor" viewBox="0 0 20 20">
                                                    <path d="M9.049 2.927c.3-.921 1.603-.921 1.902 0l1.07 3.292a1 1 0 00.95.69h3.462c.969 0 1.371 1.24.588 1.81l-2.8 2.034a1 1 0 00-.364 1.118l1.07 3.292c.3.921-.755 1.688-1.54 1.118l-2.8-2.034a1 1 0 00-1.175 0l-2.8 2.034c-.784.57-1.838-.197-1.539-1.118l1.07-3.292a1 1 0 00-.364-1.118L2.98 8.72c-.783-.57-.38-1.81.588-1.81h3.461a1 1 0 00.951-.69l1.07-3.292z" />
                                                </svg>
                                                Preferred
                                            </span>
                                            <span v-else-if="vendor.pivot?.preference === 'discouraged'" class="inline-flex items-center gap-1 px-2 py-1 text-xs font-medium rounded-full bg-red-100 text-red-800">
                                                <svg class="w-3 h-3" fill="currentColor" viewBox="0 0 20 20">
                                                    <path fill-rule="evenodd" d="M8.257 3.099c.765-1.36 2.722-1.36 3.486 0l5.58 9.92c.75 1.334-.213 2.98-1.742 2.98H4.42c-1.53 0-2.493-1.646-1.743-2.98l5.58-9.92zM11 13a1 1 0 11-2 0 1 1 0 012 0zm-1-8a1 1 0 00-1 1v3a1 1 0 002 0V6a1 1 0 00-1-1z" clip-rule="evenodd" />
                                                </svg>
                                                Discouraged
                                            </span>
                                            <span v-else class="text-gray-400 text-xs">—</span>
                                        </td>
                                        <td class="px-6 py-4 whitespace-nowrap text-sm text-gray-500">
                                            {{ vendor.pivot?.item_number || '—' }}
                                        </td>
                                        <td class="px-6 py-4 whitespace-nowrap text-sm text-gray-500">
                                            {{ vendor.pivot?.vendor_sku || '—' }}
                                        </td>
                                        <td class="px-6 py-4 whitespace-nowrap text-sm">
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
                        <div class="md:hidden space-y-4">
                            <div
                                v-for="vendor in sortedVendors"
                                :key="vendor.id"
                                class="bg-white border border-gray-200 rounded-lg p-4"
                            >
                                <!-- Vendor Name and Global Badge -->
                                <div class="mb-3">
                                    <h4 class="text-sm font-semibold text-gray-900">
                                        {{ vendor.name }}
                                        <span v-if="vendor.is_global" class="ml-1 text-xs text-gray-500">(Global)</span>
                                    </h4>
                                </div>

                                <!-- Preference Badge -->
                                <div v-if="vendor.pivot?.preference" class="mb-3">
                                    <span v-if="vendor.pivot.preference === 'preferred'" class="inline-flex items-center gap-1 px-2 py-1 text-xs font-medium rounded-full bg-green-100 text-green-800">
                                        <svg class="w-3 h-3" fill="currentColor" viewBox="0 0 20 20">
                                            <path d="M9.049 2.927c.3-.921 1.603-.921 1.902 0l1.07 3.292a1 1 0 00.95.69h3.462c.969 0 1.371 1.24.588 1.81l-2.8 2.034a1 1 0 00-.364 1.118l1.07 3.292c.3.921-.755 1.688-1.54 1.118l-2.8-2.034a1 1 0 00-1.175 0l-2.8 2.034c-.784.57-1.838-.197-1.539-1.118l1.07-3.292a1 1 0 00-.364-1.118L2.98 8.72c-.783-.57-.38-1.81.588-1.81h3.461a1 1 0 00.951-.69l1.07-3.292z" />
                                        </svg>
                                        Preferred
                                    </span>
                                    <span v-else-if="vendor.pivot.preference === 'discouraged'" class="inline-flex items-center gap-1 px-2 py-1 text-xs font-medium rounded-full bg-red-100 text-red-800">
                                        <svg class="w-3 h-3" fill="currentColor" viewBox="0 0 20 20">
                                            <path fill-rule="evenodd" d="M8.257 3.099c.765-1.36 2.722-1.36 3.486 0l5.58 9.92c.75 1.334-.213 2.98-1.742 2.98H4.42c-1.53 0-2.493-1.646-1.743-2.98l5.58-9.92zM11 13a1 1 0 11-2 0 1 1 0 012 0zm-1-8a1 1 0 00-1 1v3a1 1 0 002 0V6a1 1 0 00-1-1z" clip-rule="evenodd" />
                                        </svg>
                                        Discouraged
                                    </span>
                                </div>

                                <!-- Details Grid -->
                                <div class="space-y-2 text-sm">
                                    <div v-if="vendor.pivot?.item_number">
                                        <span class="text-gray-500 text-xs">Item Number</span>
                                        <p class="font-medium text-gray-900">{{ vendor.pivot.item_number }}</p>
                                    </div>
                                    <div v-if="vendor.pivot?.vendor_sku">
                                        <span class="text-gray-500 text-xs">Vendor SKU</span>
                                        <p class="font-medium text-gray-900">{{ vendor.pivot.vendor_sku }}</p>
                                    </div>
                                    <div v-if="vendor.pivot?.product_link">
                                        <span class="text-gray-500 text-xs">Product Link</span>
                                        <p>
                                            <a :href="vendor.pivot.product_link" target="_blank" class="text-indigo-600 hover:text-indigo-900 text-sm">
                                                View Product →
                                            </a>
                                        </p>
                                    </div>
                                </div>
                            </div>
                        </div>
                    </div>
                </div>

                <!-- Quick Actions -->
                <div class="grid grid-cols-1 gap-6 lg:grid-cols-2">
                    <!-- Checkout -->
                    <div class="overflow-hidden bg-white shadow-sm sm:rounded-lg">
                        <div class="p-6">
                            <h3 class="text-lg font-medium text-gray-900 mb-4">Checkout Item</h3>
                            <p v-if="item.available_quantity > 0" class="text-sm text-gray-600 mb-4">
                                {{ item.available_quantity }} available for checkout
                            </p>
                            <p v-else class="text-sm text-orange-600 mb-4">
                                No items currently available (all checked out)
                            </p>

                            <!-- Warning for overbooking -->
                            <div v-if="(checkoutForm.errors as any).overbook_warning" class="mb-4 p-4 bg-amber-50 border border-amber-300 rounded-lg">
                                <div class="flex items-start">
                                    <svg class="h-5 w-5 text-amber-600 mt-0.5 mr-3 flex-shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 9v2m0 4h.01m-6.938 4h13.856c1.54 0 2.502-1.667 1.732-3L13.732 4c-.77-1.333-2.694-1.333-3.464 0L3.34 16c-.77 1.333.192 3 1.732 3z" />
                                    </svg>
                                    <div class="flex-1">
                                        <h4 class="text-sm font-semibold text-amber-800">Warning: Overbooking</h4>
                                        <p class="mt-1 text-sm text-amber-700">{{ (checkoutForm.errors as any).overbook_warning }}</p>
                                        <div class="mt-3 flex gap-3">
                                            <DangerButton @click="confirmOverbookCheckout" :disabled="checkoutForm.processing">
                                                Yes, Proceed Anyway
                                            </DangerButton>
                                            <SecondaryButton @click="(checkoutForm.clearErrors as any)('overbook_warning')">
                                                Cancel
                                            </SecondaryButton>
                                        </div>
                                    </div>
                                </div>
                            </div>

                            <form v-if="!(checkoutForm.errors as any).overbook_warning" @submit.prevent="checkout" class="space-y-4">
                                <div>
                                    <InputLabel for="checkout_quantity" value="Quantity" />
                                    <TextInput id="checkout_quantity" v-model="checkoutForm.quantity" type="number" min="1" class="mt-1 block w-full min-h-[44px]" required />
                                    <InputError :message="checkoutForm.errors.quantity" class="mt-2" />
                                </div>
                                <div>
                                    <InputLabel for="expected_return_at" value="Expected Return Date (Optional)" />
                                    <TextInput id="expected_return_at" v-model="checkoutForm.expected_return_at" type="date" class="mt-1 block w-full min-h-[44px]" />
                                </div>
                                <div>
                                    <InputLabel for="checkout_notes" value="Notes (Optional)" />
                                    <TextInput id="checkout_notes" v-model="checkoutForm.notes" type="text" class="mt-1 block w-full min-h-[44px]" />
                                </div>
                                <PrimaryButton :disabled="checkoutForm.processing" class="min-h-[44px]">Checkout</PrimaryButton>
                            </form>
                        </div>
                    </div>

                    <!-- Adjust Quantity - Only visible to admin+ roles -->
                    <div v-if="canAdjustStock" class="overflow-hidden bg-white shadow-sm sm:rounded-lg">
                        <div class="p-6">
                            <h3 class="text-lg font-medium text-gray-900 mb-4">Adjust Quantity</h3>
                            <p class="text-sm text-gray-600 mb-4">
                                On hand: {{ item.quantity_on_hand }} | Checked out: {{ item.checked_out_quantity }} | Pending transfers: {{ item.pending_transfer_quantity }} | Available: {{ item.available_quantity }}
                            </p>

                            <form @submit.prevent="adjust" class="space-y-4">
                                <div>
                                    <InputLabel for="adjust_amount" value="Adjustment Amount" />
                                    <div class="mt-1 flex items-center gap-2">
                                        <button
                                            type="button"
                                            @click="toggleAdjustSign"
                                            class="inline-flex items-center justify-center w-12 h-[44px] rounded-md border border-gray-300 bg-white text-lg font-bold text-gray-700 shadow-sm transition duration-150 ease-in-out hover:bg-gray-50 focus:outline-none focus:ring-2 focus:ring-indigo-500 focus:ring-offset-2 min-h-[44px]"
                                            :aria-label="adjustSign === '+' ? 'Switch to negative adjustment' : 'Switch to positive adjustment'"
                                        >{{ adjustSign === '+' ? '+' : '−' }}</button>
                                        <TextInput id="adjust_amount" v-model="adjustAbsAmount" type="text" inputmode="numeric" class="block w-full min-h-[44px]" required />
                                    </div>
                                    <InputError :message="adjustForm.errors.amount" class="mt-2" />
                                    <p class="mt-1 text-xs text-gray-500">
                                        Tap <strong>+</strong> or <strong>−</strong> to set the direction, then enter the amount.
                                    </p>
                                </div>
                                <div>
                                    <InputLabel for="reason" value="Reason" />
                                    <TextInput id="reason" v-model="adjustForm.reason" type="text" class="mt-1 block w-full min-h-[44px]" required />
                                </div>
                                <PrimaryButton :disabled="adjustForm.processing" class="min-h-[44px]">Adjust</PrimaryButton>
                            </form>
                        </div>
                    </div>
                </div>

                <!-- Active Checkouts -->
                <div v-if="item.active_checkouts && item.active_checkouts.length > 0" class="overflow-hidden bg-white shadow-sm sm:rounded-lg">
                    <div class="p-6">
                        <h3 class="text-lg font-medium text-gray-900 mb-4">Active Checkouts</h3>

                        <!-- Desktop Table View (hidden on mobile) -->
                        <div class="hidden md:block overflow-x-auto">
                            <table class="min-w-full divide-y divide-gray-200">
                                <thead class="bg-gray-50">
                                    <tr>
                                        <th class="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">User</th>
                                        <th class="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">Quantity</th>
                                        <th class="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">Checked Out</th>
                                        <th class="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">Expected Return</th>
                                        <th class="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">Notes</th>
                                        <th class="px-6 py-3 text-right text-xs font-medium text-gray-500 uppercase tracking-wider">Actions</th>
                                    </tr>
                                </thead>
                                <tbody class="bg-white divide-y divide-gray-200">
                                    <tr v-for="checkout in item.active_checkouts" :key="checkout.id">
                                        <td class="px-6 py-4 whitespace-nowrap text-sm font-medium text-gray-900">
                                            {{ checkout.user.name }}
                                            <span v-if="checkout.transfer_item_id && checkout.borrowing_location" class="text-gray-500 font-normal">({{ checkout.borrowing_location.name }})</span>
                                        </td>
                                        <td class="px-6 py-4 whitespace-nowrap text-sm text-gray-900">{{ checkout.quantity }}</td>
                                        <td class="px-6 py-4 whitespace-nowrap text-sm text-gray-500">{{ formatDate(checkout.checked_out_at) }}</td>
                                        <td class="px-6 py-4 whitespace-nowrap text-sm text-gray-500">
                                            {{ checkout.expected_return_at ? formatDate(checkout.expected_return_at) : '—' }}
                                        </td>
                                        <td class="px-6 py-4 text-sm text-gray-500">
                                            <span v-if="checkout.notes" class="block max-w-xs truncate" :title="checkout.notes">{{ checkout.notes }}</span>
                                            <span v-else class="text-gray-400">—</span>
                                        </td>
                                        <td class="px-6 py-4 whitespace-nowrap text-right text-sm font-medium">
                                            <DangerButton
                                                v-if="checkout.can_checkin"
                                                @click="returnCheckout(checkout.id)"
                                                class="text-xs"
                                            >
                                                Return
                                            </DangerButton>
                                            <span v-else class="text-gray-400 text-xs">
                                                No permission
                                            </span>
                                        </td>
                                    </tr>
                                </tbody>
                            </table>
                        </div>

                        <!-- Mobile Card View (visible only on mobile) -->
                        <div class="md:hidden space-y-4">
                            <div
                                v-for="checkout in item.active_checkouts"
                                :key="checkout.id"
                                class="bg-white border border-gray-200 rounded-lg p-4"
                            >
                                <!-- Header with User -->
                                <div class="mb-3">
                                    <h4 class="text-sm font-semibold text-gray-900">
                                        {{ checkout.user.name }}
                                        <span v-if="checkout.transfer_item_id && checkout.borrowing_location" class="text-gray-500 font-normal">({{ checkout.borrowing_location.name }})</span>
                                    </h4>
                                </div>

                                <!-- Details Grid -->
                                <div class="grid grid-cols-2 gap-3 text-sm mb-4">
                                    <div>
                                        <span class="text-gray-500 text-xs">Quantity</span>
                                        <p class="font-medium text-gray-900">{{ checkout.quantity }}</p>
                                    </div>
                                    <div>
                                        <span class="text-gray-500 text-xs">Checked Out</span>
                                        <p class="font-medium text-gray-900">{{ formatDate(checkout.checked_out_at) }}</p>
                                    </div>
                                    <div class="col-span-2">
                                        <span class="text-gray-500 text-xs">Expected Return</span>
                                        <p class="font-medium text-gray-900">
                                            {{ checkout.expected_return_at ? formatDate(checkout.expected_return_at) : '—' }}
                                        </p>
                                    </div>
                                    <div v-if="checkout.notes" class="col-span-2">
                                        <span class="text-gray-500 text-xs">Notes</span>
                                        <p class="font-medium text-gray-900">{{ checkout.notes }}</p>
                                    </div>
                                </div>

                                <!-- Action Button -->
                                <DangerButton
                                    v-if="checkout.can_checkin"
                                    @click="returnCheckout(checkout.id)"
                                    class="w-full justify-center min-h-[44px]"
                                >
                                    Return Item
                                </DangerButton>
                                <div v-else class="w-full min-h-[44px] px-4 py-2 bg-gray-100 text-gray-500 rounded-md font-medium flex items-center justify-center">
                                    No permission to return
                                </div>
                            </div>
                        </div>
                    </div>
                </div>

                <!-- Transaction History - Only visible to inventory_manager+ roles -->
                <div v-if="canViewHistory" class="overflow-hidden bg-white shadow-sm sm:rounded-lg">
                    <div class="p-6">
                        <h3 class="text-lg font-medium text-gray-900 mb-4">Transaction History</h3>

                        <div v-if="!history || history.data.length === 0" class="text-sm text-gray-500">
                            No transaction history available.
                        </div>

                        <div v-else>
                            <!-- Desktop Table View (hidden on mobile) -->
                            <div class="hidden md:block overflow-x-auto">
                                <table class="min-w-full divide-y divide-gray-200">
                                    <thead class="bg-gray-50">
                                        <tr>
                                            <th class="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">Date</th>
                                            <th class="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">Event</th>
                                            <th class="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">Quantity</th>
                                            <th class="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">User</th>
                                            <th class="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">Notes</th>
                                        </tr>
                                    </thead>
                                    <tbody class="bg-white divide-y divide-gray-200">
                                        <tr
                                            v-for="entry in history.data"
                                            :key="entry.id"
                                            :class="[
                                                isRowClickable(entry) ? 'cursor-pointer hover:bg-gray-50' : ''
                                            ]"
                                            @click="handleRowClick(entry, $event)"
                                        >
                                            <td class="px-6 py-4 whitespace-nowrap text-sm text-gray-500">
                                                {{ formatDate(entry.created_at) }}
                                            </td>
                                            <td class="px-6 py-4 whitespace-nowrap">
                                                <span
                                                    class="inline-flex items-center px-2.5 py-0.5 rounded-full text-xs font-medium"
                                                    :class="getEventTypeClass(entry.event_type)"
                                                >
                                                    {{ formatEventType(entry.event_type) }}
                                                </span>
                                            </td>
                                            <td class="px-6 py-4 whitespace-nowrap text-sm font-medium" :class="getQuantityChangeClass(entry.quantity_change)">
                                                {{ formatQuantityChange(entry.quantity_change) }}
                                            </td>
                                            <td class="px-6 py-4 whitespace-nowrap text-sm text-gray-900">
                                                {{ entry.user?.name || '—' }}
                                            </td>
                                            <td class="px-6 py-4 text-sm text-gray-500 max-w-xs truncate" :title="entry.notes || ''">
                                                {{ entry.notes || '—' }}
                                            </td>
                                        </tr>
                                    </tbody>
                                </table>
                            </div>

                            <!-- Mobile Card View (visible only on mobile) -->
                            <div class="md:hidden space-y-4">
                                <div
                                    v-for="entry in history.data"
                                    :key="entry.id"
                                    :class="[
                                        'bg-white border border-gray-200 rounded-lg p-4',
                                        isRowClickable(entry) ? 'cursor-pointer hover:bg-gray-50' : ''
                                    ]"
                                    @click="handleRowClick(entry, $event)"
                                >
                                    <!-- Date and Event Type -->
                                    <div class="flex items-start justify-between mb-3">
                                        <div>
                                            <p class="text-xs text-gray-500">{{ formatDate(entry.created_at) }}</p>
                                            <span
                                                class="inline-flex items-center px-2.5 py-0.5 rounded-full text-xs font-medium mt-1"
                                                :class="getEventTypeClass(entry.event_type)"
                                            >
                                                {{ formatEventType(entry.event_type) }}
                                            </span>
                                        </div>
                                        <div class="text-right">
                                            <span class="text-xs text-gray-500">Quantity</span>
                                            <p class="text-sm font-medium" :class="getQuantityChangeClass(entry.quantity_change)">
                                                {{ formatQuantityChange(entry.quantity_change) }}
                                            </p>
                                        </div>
                                    </div>

                                    <!-- User -->
                                    <div class="mb-2">
                                        <span class="text-xs text-gray-500">User</span>
                                        <p class="text-sm font-medium text-gray-900">{{ entry.user?.name || '—' }}</p>
                                    </div>

                                    <!-- Notes -->
                                    <div v-if="entry.notes">
                                        <span class="text-xs text-gray-500">Notes</span>
                                        <p class="text-sm text-gray-700 mt-1">{{ entry.notes }}</p>
                                    </div>
                                </div>
                            </div>

                            <!-- Pagination -->
                            <div v-if="history.last_page > 1" class="mt-4 flex items-center justify-between border-t border-gray-200 pt-4">
                                <div class="text-sm text-gray-700">
                                    Showing {{ (history.current_page - 1) * history.per_page + 1 }} to
                                    {{ Math.min(history.current_page * history.per_page, history.total) }} of
                                    {{ history.total }} entries
                                </div>
                                <div class="flex gap-1">
                                    <template v-for="link in history.links" :key="link.label">
                                        <Link
                                            v-if="link.url"
                                            :href="link.url"
                                            class="px-3 py-1 text-sm border rounded"
                                            :class="link.active ? 'bg-indigo-600 text-white border-indigo-600' : 'bg-white text-gray-700 border-gray-300 hover:bg-gray-50'"
                                            v-html="link.label"
                                            preserve-scroll
                                        />
                                        <span
                                            v-else
                                            class="px-3 py-1 text-sm border rounded bg-gray-100 text-gray-400 border-gray-200 cursor-not-allowed"
                                            v-html="link.label"
                                        />
                                    </template>
                                </div>
                            </div>
                        </div>
                    </div>
                </div>
            </div>
        </div>

        <!-- Add to Shopping List Modal -->
        <Modal :show="showAddToShoppingListModal" @close="showAddToShoppingListModal = false">
            <div class="p-6">
                <h2 class="text-lg font-medium text-gray-900 mb-4">
                    Add {{ item.name }} to Shopping List
                </h2>

                <form @submit.prevent="submitAddToShoppingList">
                    <div class="space-y-4">
                        <!-- Vendor Selection (only shown when multiple vendors) -->
                        <div v-if="hasMultipleVendors">
                            <InputLabel for="shopping_vendor" value="Select Vendor *" />
                            <select
                                id="shopping_vendor"
                                v-model="addToShoppingListForm.vendor_id"
                                class="mt-1 block w-full border-gray-300 focus:border-indigo-500 focus:ring-indigo-500 rounded-md shadow-sm"
                                required
                            >
                                <option value="">Select a vendor...</option>
                                <option
                                    v-for="vendor in item.vendors"
                                    :key="vendor.id"
                                    :value="vendor.id"
                                >
                                    {{ vendor.name }}
                                    <template v-if="vendor.pivot?.item_number">
                                        - Item #{{ vendor.pivot.item_number }}
                                    </template>
                                    <template v-if="vendor.pivot?.preference === 'preferred'">
                                        ⭐ (Preferred)
                                    </template>
                                    <template v-else-if="vendor.pivot?.preference === 'discouraged'">
                                        ⚠️ (Discouraged)
                                    </template>
                                </option>
                            </select>
                            <InputError :message="addToShoppingListForm.errors.vendor_id" class="mt-2" />
                        </div>

                        <div>
                            <InputLabel for="shopping_quantity" value="Quantity" />
                            <TextInput
                                id="shopping_quantity"
                                v-model="addToShoppingListForm.quantity"
                                type="number"
                                min="1"
                                class="mt-1 block w-full"
                            />
                            <InputError :message="addToShoppingListForm.errors.quantity" class="mt-2" />
                        </div>

                        <div>
                            <InputLabel for="shopping_needed_by" value="Needed By (Optional)" />
                            <TextInput
                                id="shopping_needed_by"
                                v-model="addToShoppingListForm.needed_by"
                                type="date"
                                class="mt-1 block w-full"
                            />
                            <InputError :message="addToShoppingListForm.errors.needed_by" class="mt-2" />
                        </div>

                        <div>
                            <InputLabel for="shopping_notes" value="Notes (Optional)" />
                            <textarea
                                id="shopping_notes"
                                v-model="addToShoppingListForm.notes"
                                class="mt-1 block w-full border-gray-300 focus:border-indigo-500 focus:ring-indigo-500 rounded-md shadow-sm"
                                rows="3"
                            ></textarea>
                            <InputError :message="addToShoppingListForm.errors.notes" class="mt-2" />
                        </div>
                    </div>

                    <div class="mt-6 flex justify-end space-x-3">
                        <SecondaryButton @click="showAddToShoppingListModal = false">
                            Cancel
                        </SecondaryButton>
                        <PrimaryButton :disabled="addToShoppingListForm.processing">
                            Add to List
                        </PrimaryButton>
                    </div>
                </form>
            </div>
        </Modal>

        <!-- Negative Adjustment Confirmation Modal -->
        <Modal :show="showNegativeAdjustmentModal" @close="cancelNegativeAdjustment">
            <div class="p-6">
                <div class="flex items-start mb-4">
                    <div class="flex-shrink-0">
                        <svg class="h-6 w-6 text-amber-600" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 9v2m0 4h.01m-6.938 4h13.856c1.54 0 2.502-1.667 1.732-3L13.732 4c-.77-1.333-2.694-1.333-3.464 0L3.34 16c-.77 1.333.192 3 1.732 3z" />
                        </svg>
                    </div>
                    <div class="ml-3 flex-1">
                        <h3 class="text-lg font-medium text-gray-900">
                            Confirm Negative Inventory Adjustment
                        </h3>
                        <div class="mt-2">
                            <p class="text-sm text-gray-700 whitespace-pre-line">{{ negativeAdjustmentWarning }}</p>
                        </div>
                    </div>
                </div>

                <div class="mt-6 flex justify-end space-x-3">
                    <SecondaryButton @click="cancelNegativeAdjustment">
                        Cancel
                    </SecondaryButton>
                    <DangerButton @click="confirmNegativeAdjustment" :disabled="adjustForm.processing">
                        Yes, Proceed Anyway
                    </DangerButton>
                </div>
            </div>
        </Modal>
    </AuthenticatedLayout>
</template>

