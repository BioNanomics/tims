<script setup lang="ts">
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import { Head, Link, router } from '@inertiajs/vue3';
import BackButton from '@/Components/BackButton.vue';
import DangerButton from '@/Components/DangerButton.vue';
import PrimaryButton from '@/Components/PrimaryButton.vue';
import { formatPhoneForDisplay, formatPhoneForTel } from '@/Utils/phoneUtils';
import { formatDateTime } from '@/Utils/dateUtils';
import { ref, computed, watch } from 'vue';

interface Location {
    id: number;
    name: string;
    description: string | null;
    contact_email: string | null;
    contact_phone: string | null;
    created_at: string;
}

interface LocationContact {
    id: number;
    location_id: number;
    name: string;
    role: string | null;
    email: string | null;
    phone: string | null;
    notes: string | null;
    display_to_trusted: boolean;
}

interface Can {
    update: boolean;
    delete: boolean;
    manageUsers: boolean;
    manageAccessRequests: boolean;
    manageInventory: boolean;
    adjustStock: boolean;
    manageCategories: boolean;
    viewTransfers: boolean;
    viewTrustRelationships: boolean;
    manageStorageLocations: boolean;
    viewTransactionHistory: boolean;
    viewShoppingList: boolean;
    viewPurchaseOrders: boolean;
    viewFinances: boolean;
}

interface TransactionHistoryEntry {
    id: number;
    source_type: 'item_history' | 'transfer';
    transaction_type: string;
    created_at: string;
    quantity_change: number | null;
    details: string | null;
    item: { id: number; name: string; deleted_at?: string | null } | null;
    user: { id: number; name: string } | null;
    transfer?: {
        id: number;
        source_location: { id: number; name: string } | null;
        destination_location: { id: number; name: string } | null;
        transfer_items: Array<{
            source_item: { id: number; name: string } | null;
            destination_item: { id: number; name: string } | null;
            quantity: number;
        }>;
    };
}

interface PaginatedTransactionHistory {
    data: TransactionHistoryEntry[];
    current_page: number;
    last_page: number;
    per_page: number;
    total: number;
    links: { url: string | null; label: string; active: boolean }[];
}

const props = defineProps<{
    location: Location;
    contacts: LocationContact[];
    userRole: string;
    isGlobalAdmin: boolean;
    can: Can;
    transactionHistory: PaginatedTransactionHistory | null;
    transactionFilters: {
        date_from?: string;
        date_to?: string;
        transaction_type?: string;
        item_search?: string;
        user_id?: number;
    } | null;
}>();

const roleLabels: Record<string, string> = {
    admin: 'Admin',
    inventory_manager: 'Inventory Manager',
    member: 'Member',
    system_admin: 'System Admin',
};

const roleColors: Record<string, string> = {
    admin: 'bg-green-100 text-green-800',
    inventory_manager: 'bg-yellow-100 text-yellow-800',
    member: 'bg-gray-100 text-gray-800',
    system_admin: 'bg-brand-100 text-brand-800',
};

const deleteLocation = (locationId: number) => {
    if (confirm('Are you sure you want to delete this location? This action cannot be undone.')) {
        router.delete(route('locations.destroy', locationId));
    }
};

const isDetailsExpanded = ref(false);

// Check if Location Details section should be displayed
const hasLocationDetails = computed(() => {
    return !!(
        (props.location.description && props.location.description.trim() !== '') ||
        (props.location.contact_email && props.location.contact_email.trim() !== '') ||
        (props.location.contact_phone && props.location.contact_phone.trim() !== '') ||
        (props.contacts && props.contacts.length > 0)
    );
});

// Check if Location Settings section should be displayed
const hasSettingsAccess = computed(() => {
    return props.can.manageUsers || props.can.manageCategories || props.can.viewTrustRelationships || props.can.manageStorageLocations || props.can.update;
});

// Transaction History Filters
const dateFrom = ref(props.transactionFilters?.date_from || '');
const dateTo = ref(props.transactionFilters?.date_to || '');
const transactionType = ref(props.transactionFilters?.transaction_type || '');
const itemSearch = ref(props.transactionFilters?.item_search || '');
const userId = ref(props.transactionFilters?.user_id || '');

// Debounce timer for search
let searchDebounceTimer: ReturnType<typeof setTimeout> | null = null;

// Apply transaction filters
const applyTransactionFilters = (immediate = false) => {
    if (searchDebounceTimer) clearTimeout(searchDebounceTimer);

    const doApply = () => {
        const params: Record<string, any> = {};
        if (dateFrom.value) params.date_from = dateFrom.value;
        if (dateTo.value) params.date_to = dateTo.value;
        if (transactionType.value) params.transaction_type = transactionType.value;
        if (itemSearch.value.trim()) params.item_search = itemSearch.value.trim();
        if (userId.value) params.user_id = userId.value;

        router.get(route('locations.show', props.location.id), params, {
            preserveScroll: true,
            preserveState: true,
            replace: true,
            only: ['transactionHistory', 'transactionFilters'],
        });
    };

    if (immediate) {
        doApply();
    } else {
        searchDebounceTimer = setTimeout(doApply, 500);
    }
};

// Watch filters
watch([dateFrom, dateTo, transactionType, userId], () => {
    applyTransactionFilters(true);
});

watch(itemSearch, () => {
    applyTransactionFilters(false);
});

// Format date for display in user's local timezone
const formatDate = (dateString: string) => formatDateTime(dateString);

// Format transaction type for display
function formatTransactionType(type: string): string {
    const typeMap: Record<string, string> = {
        'stock_adjustment': 'Stock Adjustment',
        'checkout': 'Checkout',
        'checkin': 'Check-in',
        'transfer_out': 'Transfer Out',
        'transfer_in': 'Transfer In',
        'created': 'Created',
        'updated': 'Updated',
        'deleted': 'Deleted',
        'transferred': 'Transferred',
        'merged': 'Merged',
        'loan_returned': 'Loan Returned',
        'imported': 'Imported',
    };
    return typeMap[type] || type.replace(/_/g, ' ').replace(/\b\w/g, c => c.toUpperCase());
}

// Get CSS class for transaction type badge
function getTransactionTypeClass(type: string): string {
    const positiveTypes = ['checkin', 'transfer_in', 'created', 'imported', 'loan_returned'];
    const negativeTypes = ['checkout', 'transfer_out', 'deleted'];
    const neutralTypes = ['stock_adjustment', 'updated', 'transferred', 'merged'];

    if (positiveTypes.includes(type)) {
        return 'bg-green-100 text-green-800';
    }
    if (negativeTypes.includes(type)) {
        return 'bg-red-100 text-red-800';
    }
    if (neutralTypes.includes(type)) {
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
    return change > 0 ? 'text-green-fg' : 'text-red-fg';
}

// Check if a transaction row is clickable
function isRowClickable(entry: TransactionHistoryEntry): boolean {
    // Transfer transactions are clickable if we have a transfer ID
    if (entry.transaction_type === 'transfer_in' || entry.transaction_type === 'transfer_out') {
        return entry.transfer?.id !== undefined;
    }

    // Item-related transactions are clickable if we have an item ID
    return entry.item?.id !== undefined;
}

// Get navigation URL for a transaction row
function getRowNavigationUrl(entry: TransactionHistoryEntry): string | null {
    // Transfer transactions navigate to transfer show page
    if (entry.transaction_type === 'transfer_in' || entry.transaction_type === 'transfer_out') {
        if (entry.transfer?.id) {
            return route('locations.transfers.show', [props.location.id, entry.transfer.id]);
        }
        return null;
    }

    // Item-related transactions navigate to item show page
    if (entry.item?.id) {
        return route('locations.items.show', [props.location.id, entry.item.id]);
    }

    return null;
}

// Handle row click with link prevention
function handleRowClick(entry: TransactionHistoryEntry, event: MouseEvent): void {
    // Don't navigate if clicking on a link or if the row isn't clickable
    const target = event.target as HTMLElement;
    if (target.tagName === 'A' || target.closest('a')) {
        return;
    }

    const url = getRowNavigationUrl(entry);
    if (url) {
        router.visit(url);
    }
}
</script>

<template>
    <Head :title="location.name" />

    <AuthenticatedLayout>
        <template #header>
            <div class="flex flex-col sm:flex-row sm:items-center sm:justify-between gap-3">
                <div class="flex items-center gap-4">
                    <BackButton :href="route('locations.index')" aria-label="Back to locations" />
                    <div>
                        <h2 class="text-xl font-semibold leading-tight text-gray-800">
                            {{ location.name }}
                        </h2>
                        <span :class="['inline-flex items-center rounded-full px-2.5 py-0.5 text-xs font-medium mt-1', roleColors[userRole]]">
                            {{ roleLabels[userRole] }}
                        </span>
                    </div>
                </div>
                <!-- Desktop buttons -->
                <div class="hidden sm:flex items-center gap-2">
                    <Link v-if="can.update" :href="route('locations.edit', location.id)">
                        <PrimaryButton class="min-h-[44px]">Edit</PrimaryButton>
                    </Link>
                    <DangerButton v-if="can.delete" @click="deleteLocation(location.id)" class="min-h-[44px]">
                        Delete
                    </DangerButton>
                </div>
                <!-- Mobile buttons (stacked) -->
                <div class="flex sm:hidden flex-col gap-2">
                    <Link v-if="can.update" :href="route('locations.edit', location.id)" class="w-full">
                        <PrimaryButton class="w-full justify-center min-h-[44px]">Edit Location</PrimaryButton>
                    </Link>
                    <DangerButton v-if="can.delete" @click="deleteLocation(location.id)" class="w-full justify-center min-h-[44px]">
                        Delete Location
                    </DangerButton>
                </div>
            </div>
        </template>

        <div class="py-12">
            <div class="mx-auto max-w-7xl sm:px-6 lg:px-8 space-y-6">
                <!-- Location Details -->
                <div v-if="hasLocationDetails" class="overflow-hidden bg-surface shadow-sm sm:rounded-lg">
                    <div class="p-6">
                        <div class="flex items-center justify-between cursor-pointer w-full" @click="isDetailsExpanded = !isDetailsExpanded">
                            <h3 class="text-lg font-medium text-gray-900">Location Details</h3>
                            <svg
                                :class="['h-5 w-5 text-gray-500 transition-transform duration-200', isDetailsExpanded ? 'rotate-180' : '']"
                                fill="none"
                                stroke="currentColor"
                                viewBox="0 0 24 24"
                            >
                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M19 9l-7 7-7-7" />
                            </svg>
                        </div>

                        <!-- Description - Always visible -->
                        <dl v-if="location.description" class="mt-4">
                            <dt class="text-sm font-medium text-gray-500">Description</dt>
                            <dd class="mt-1 text-sm text-gray-900">{{ location.description }}</dd>
                        </dl>

                        <!-- Collapsible content: Contact Email, Contact Phone, and Location Contacts -->
                        <div v-show="isDetailsExpanded" class="mt-4">
                            <dl class="grid grid-cols-1 gap-4 sm:grid-cols-2">
                                <div v-if="location.contact_email">
                                    <dt class="text-sm font-medium text-gray-500">Contact Email</dt>
                                    <dd class="mt-1 text-sm">
                                        <a :href="`mailto:${location.contact_email}`" class="text-link hover:text-brand-900">{{ location.contact_email }}</a>
                                    </dd>
                                </div>
                                <div v-if="location.contact_phone">
                                    <dt class="text-sm font-medium text-gray-500">Contact Phone</dt>
                                    <dd class="mt-1 text-sm">
                                        <a :href="`tel:${formatPhoneForTel(location.contact_phone)}`" class="text-link hover:text-brand-900">{{ formatPhoneForDisplay(location.contact_phone) }}</a>
                                    </dd>
                                </div>
                            </dl>

                            <!-- Location Contacts (nested inside Location Details) -->
                            <div v-if="contacts && contacts.length > 0" class="mt-6 pt-6 border-t border-gray-200">
                                <h4 class="text-md font-medium text-gray-900 mb-4">
                                    Location Contacts
                                    <span class="ml-2 text-sm font-normal text-gray-500">({{ contacts.length }} {{ contacts.length === 1 ? 'contact' : 'contacts' }})</span>
                                </h4>

                                <div class="space-y-4">
                                    <div v-for="contact in contacts" :key="contact.id" class="border-l-4 border-brand-500 pl-4 py-2 bg-gray-50 rounded">
                                        <div class="flex items-start justify-between">
                                            <div class="flex-1">
                                                <div class="font-medium text-gray-900">
                                                    {{ contact.name }}
                                                    <span v-if="contact.role" class="ml-2 text-sm font-normal text-gray-500">({{ contact.role }})</span>
                                                </div>
                                                <div v-if="contact.email" class="text-sm text-gray-600 mt-1">
                                                    <a :href="`mailto:${contact.email}`" class="text-link hover:text-brand-900">{{ contact.email }}</a>
                                                </div>
                                                <div v-if="contact.phone" class="text-sm text-gray-600 mt-1">
                                                    <a :href="`tel:${formatPhoneForTel(contact.phone)}`" class="text-link hover:text-brand-900">{{ formatPhoneForDisplay(contact.phone) }}</a>
                                                </div>
                                                <div v-if="contact.notes" class="text-sm text-gray-500 mt-2 italic">
                                                    {{ contact.notes }}
                                                </div>
                                                <div v-if="contact.display_to_trusted" class="mt-2">
                                                    <span class="inline-flex items-center rounded-full bg-green-100 px-2.5 py-0.5 text-xs font-medium text-green-800">
                                                        Visible to trusted locations
                                                    </span>
                                                </div>
                                            </div>
                                        </div>
                                    </div>
                                </div>
                            </div>
                        </div>
                    </div>
                </div>

                <!-- Quick Actions -->
                <div class="overflow-hidden bg-surface shadow-sm sm:rounded-lg">
                    <div class="p-6">
                        <h3 class="text-lg font-medium text-gray-900 mb-4">Quick Actions</h3>
                        <div class="grid grid-cols-2 gap-4 sm:grid-cols-4">
                            <Link :href="route('locations.items.index', location.id)" class="flex flex-col items-center p-4 min-h-[100px] rounded-lg border border-gray-200 hover:border-brand-500 hover:bg-brand-50 active:bg-brand-100 transition-colors">
                                <svg class="h-8 w-8 text-link mb-2" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M20 7l-8-4-8 4m16 0l-8 4m8-4v10l-8 4m0-10L4 7m8 4v10M4 7v10l8 4" />
                                </svg>
                                <span class="text-sm font-medium text-gray-900">Items</span>
                            </Link>
                            <Link v-if="can.viewTransfers" :href="route('locations.transfers.index', location.id)" class="flex flex-col items-center p-4 min-h-[100px] rounded-lg border border-gray-200 hover:border-brand-500 hover:bg-brand-50 active:bg-brand-100 transition-colors">
                                <svg class="h-8 w-8 text-link mb-2" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M8 7h12m0 0l-4-4m4 4l-4 4m0 6H4m0 0l4 4m-4-4l4-4" />
                                </svg>
                                <span class="text-sm font-medium text-gray-900">Transfers</span>
                            </Link>
                            <Link :href="route('locations.checkouts.index', location.id)" class="flex flex-col items-center p-4 min-h-[100px] rounded-lg border border-gray-200 hover:border-brand-500 hover:bg-brand-50 active:bg-brand-100 transition-colors">
                                <svg class="h-8 w-8 text-link mb-2" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 5H7a2 2 0 00-2 2v12a2 2 0 002 2h10a2 2 0 002-2V7a2 2 0 00-2-2h-2M9 5a2 2 0 002 2h2a2 2 0 002-2M9 5a2 2 0 012-2h2a2 2 0 012 2m-6 9l2 2 4-4" />
                                </svg>
                                <span class="text-sm font-medium text-gray-900">Checkouts</span>
                            </Link>
                            <Link :href="route('locations.vendors.index', location.id)" class="flex flex-col items-center p-4 min-h-[100px] rounded-lg border border-gray-200 hover:border-brand-500 hover:bg-brand-50 active:bg-brand-100 transition-colors">
                                <svg class="h-8 w-8 text-link mb-2" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M19 21V5a2 2 0 00-2-2H7a2 2 0 00-2 2v16m14 0h2m-2 0h-5m-9 0H3m2 0h5M9 7h1m-1 4h1m4-4h1m-1 4h1m-5 10v-5a1 1 0 011-1h2a1 1 0 011 1v5m-4 0h4" />
                                </svg>
                                <span class="text-sm font-medium text-gray-900">Vendors</span>
                            </Link>
                            <Link v-if="can.viewShoppingList" :href="route('locations.shopping-list.index', location.id)" class="flex flex-col items-center p-4 min-h-[100px] rounded-lg border border-gray-200 hover:border-brand-500 hover:bg-brand-50 active:bg-brand-100 transition-colors">
                                <svg class="h-8 w-8 text-link mb-2" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 5H7a2 2 0 00-2 2v12a2 2 0 002 2h10a2 2 0 002-2V7a2 2 0 00-2-2h-2M9 5a2 2 0 002 2h2a2 2 0 002-2M9 5a2 2 0 012-2h2a2 2 0 012 2m-3 7h3m-3 4h3m-6-4h.01M9 16h.01" />
                                </svg>
                                <span class="text-sm font-medium text-gray-900">Shopping List</span>
                            </Link>
                            <Link v-if="can.viewPurchaseOrders" :href="route('locations.purchase-orders.index', location.id)" class="flex flex-col items-center p-4 min-h-[100px] rounded-lg border border-gray-200 hover:border-brand-500 hover:bg-brand-50 active:bg-brand-100 transition-colors">
                                <svg class="h-8 w-8 text-link mb-2" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 12h6m-6 4h6m2 5H7a2 2 0 01-2-2V5a2 2 0 012-2h5.586a1 1 0 01.707.293l5.414 5.414a1 1 0 01.293.707V19a2 2 0 01-2 2z" />
                                </svg>
                                <span class="text-sm font-medium text-gray-900">Purchase Orders</span>
                            </Link>
                            <Link v-if="can.viewFinances" :href="route('locations.finances.index', location.id)" class="flex flex-col items-center p-4 min-h-[100px] rounded-lg border border-gray-200 hover:border-brand-500 hover:bg-brand-50 active:bg-brand-100 transition-colors">
                                <svg class="h-8 w-8 text-link mb-2" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 8c-1.657 0-3 .895-3 2s1.343 2 3 2 3 .895 3 2-1.343 2-3 2m0-8c1.11 0 2.08.402 2.599 1M12 8V7m0 1v8m0 0v1m0-1c-1.11 0-2.08-.402-2.599-1M21 12a9 9 0 11-18 0 9 9 0 0118 0z" />
                                </svg>
                                <span class="text-sm font-medium text-gray-900">Finances</span>
                            </Link>
                        </div>
                    </div>
                </div>

                <!-- Location Settings -->
                <div v-if="hasSettingsAccess" class="overflow-hidden bg-surface shadow-sm sm:rounded-lg">
                    <div class="p-6">
                        <h3 class="text-lg font-medium text-gray-900 mb-4">
                            <span class="flex items-center">
                                <svg class="h-5 w-5 mr-2 text-gray-500" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M10.325 4.317c.426-1.756 2.924-1.756 3.35 0a1.724 1.724 0 002.573 1.066c1.543-.94 3.31.826 2.37 2.37a1.724 1.724 0 001.065 2.572c1.756.426 1.756 2.924 0 3.35a1.724 1.724 0 00-1.066 2.573c.94 1.543-.826 3.31-2.37 2.37a1.724 1.724 0 00-2.572 1.065c-.426 1.756-2.924 1.756-3.35 0a1.724 1.724 0 00-2.573-1.066c-1.543.94-3.31-.826-2.37-2.37a1.724 1.724 0 00-1.065-2.572c-1.756-.426-1.756-2.924 0-3.35a1.724 1.724 0 001.066-2.573c-.94-1.543.826-3.31 2.37-2.37.996.608 2.296.07 2.572-1.065z" />
                                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M15 12a3 3 0 11-6 0 3 3 0 016 0z" />
                                </svg>
                                Location Settings
                            </span>
                        </h3>
                        <div class="grid grid-cols-2 gap-4 sm:grid-cols-4">
                            <Link v-if="can.manageUsers" :href="route('locations.users.index', location.id)" class="flex flex-col items-center p-4 rounded-lg border border-gray-200 hover:border-brand-500 hover:bg-brand-50 transition-colors">
                                <svg class="h-8 w-8 text-link mb-2" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 4.354a4 4 0 110 5.292M15 21H3v-1a6 6 0 0112 0v1zm0 0h6v-1a6 6 0 00-9-5.197M13 7a4 4 0 11-8 0 4 4 0 018 0z" />
                                </svg>
                                <span class="text-sm font-medium text-gray-900">Members</span>
                            </Link>
                            <Link v-if="can.manageCategories" :href="route('locations.categories.index', location.id)" class="flex flex-col items-center p-4 rounded-lg border border-gray-200 hover:border-brand-500 hover:bg-brand-50 transition-colors">
                                <svg class="h-8 w-8 text-link mb-2" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M7 7h.01M7 3h5c.512 0 1.024.195 1.414.586l7 7a2 2 0 010 2.828l-7 7a2 2 0 01-2.828 0l-7-7A1.994 1.994 0 013 12V7a4 4 0 014-4z" />
                                </svg>
                                <span class="text-sm font-medium text-gray-900">Categories</span>
                            </Link>
                            <Link v-if="can.viewTrustRelationships" :href="route('locations.trust-relationships.index', location.id)" class="flex flex-col items-center p-4 rounded-lg border border-gray-200 hover:border-brand-500 hover:bg-brand-50 transition-colors">
                                <svg class="h-8 w-8 text-link mb-2" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 12l2 2 4-4m5.618-4.016A11.955 11.955 0 0112 2.944a11.955 11.955 0 01-8.618 3.04A12.02 12.02 0 003 9c0 5.591 3.824 10.29 9 11.622 5.176-1.332 9-6.03 9-11.622 0-1.042-.133-2.052-.382-3.016z" />
                                </svg>
                                <span class="text-sm font-medium text-gray-900">Trust Relationships</span>
                            </Link>
                            <Link v-if="can.manageStorageLocations" :href="route('locations.storage-locations.index', location.id)" class="flex flex-col items-center p-4 rounded-lg border border-gray-200 hover:border-brand-500 hover:bg-brand-50 transition-colors">
                                <svg class="h-8 w-8 text-link mb-2" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M19 11H5m14 0a2 2 0 012 2v6a2 2 0 01-2 2H5a2 2 0 01-2-2v-6a2 2 0 012-2m14 0V9a2 2 0 00-2-2M5 11V9a2 2 0 012-2m0 0V5a2 2 0 012-2h6a2 2 0 012 2v2M7 7h10" />
                                </svg>
                                <span class="text-sm font-medium text-gray-900">Storage Locations</span>
                            </Link>
                        </div>
                    </div>
                </div>

                <!-- Transaction History - Only visible to inventory_manager+ roles -->
                <div v-if="can.viewTransactionHistory" class="overflow-hidden bg-surface shadow-sm sm:rounded-lg">
                    <div class="p-6">
                        <h3 class="text-lg font-medium text-gray-900 mb-4">Recent Activity</h3>

                        <!-- Filters -->
                        <div class="mb-6 grid grid-cols-1 gap-4 sm:grid-cols-2 lg:grid-cols-5">
                            <div>
                                <label for="date_from" class="block text-sm font-medium text-gray-700 mb-1">From Date</label>
                                <input
                                    id="date_from"
                                    v-model="dateFrom"
                                    type="date"
                                    class="w-full rounded-md border-gray-500 shadow-sm focus:border-brand-500 focus:ring-brand-500 sm:text-sm"
                                />
                            </div>
                            <div>
                                <label for="date_to" class="block text-sm font-medium text-gray-700 mb-1">To Date</label>
                                <input
                                    id="date_to"
                                    v-model="dateTo"
                                    type="date"
                                    class="w-full rounded-md border-gray-500 shadow-sm focus:border-brand-500 focus:ring-brand-500 sm:text-sm"
                                />
                            </div>
                            <div>
                                <label for="transaction_type" class="block text-sm font-medium text-gray-700 mb-1">Type</label>
                                <select
                                    id="transaction_type"
                                    v-model="transactionType"
                                    class="w-full rounded-md border-gray-500 shadow-sm focus:border-brand-500 focus:ring-brand-500 sm:text-sm"
                                >
                                    <option value="">All Types</option>
                                    <option value="stock_adjustments">Stock Adjustments</option>
                                    <option value="transfers">Transfers</option>
                                    <option value="checkouts">Checkouts/Check-ins</option>
                                </select>
                            </div>
                            <div>
                                <label for="item_search" class="block text-sm font-medium text-gray-700 mb-1">Item</label>
                                <input
                                    id="item_search"
                                    v-model="itemSearch"
                                    type="text"
                                    placeholder="Search items..."
                                    class="w-full rounded-md border-gray-500 shadow-sm focus:border-brand-500 focus:ring-brand-500 sm:text-sm"
                                />
                            </div>
                            <div class="flex items-end">
                                <button
                                    @click="dateFrom = ''; dateTo = ''; transactionType = ''; itemSearch = ''; userId = '';"
                                    class="w-full px-4 py-2 text-sm font-medium text-gray-700 bg-surface border border-gray-300 rounded-md hover:bg-gray-50 focus:outline-none focus:ring-2 focus:ring-offset-2 focus:ring-brand-500"
                                >
                                    Clear Filters
                                </button>
                            </div>
                        </div>

                        <div v-if="!transactionHistory || transactionHistory.data.length === 0" class="text-sm text-gray-500">
                            No transaction history available.
                        </div>

                        <div v-else>
                            <!-- Desktop Table View (hidden on mobile) -->
                            <div class="hidden md:block overflow-x-auto">
                                <table class="min-w-full divide-y divide-gray-200">
                                    <thead class="bg-gray-50">
                                        <tr>
                                            <th class="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">Date/Time</th>
                                            <th class="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">Type</th>
                                            <th class="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">Item</th>
                                            <th class="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">User</th>
                                            <th class="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">Quantity</th>
                                            <th class="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">Details</th>
                                        </tr>
                                    </thead>
                                    <tbody class="bg-surface divide-y divide-gray-200">
                                        <tr
                                            v-for="entry in transactionHistory.data"
                                            :key="`${entry.source_type}-${entry.id}`"
                                            @click="handleRowClick(entry, $event)"
                                            :class="[
                                                isRowClickable(entry) ? 'cursor-pointer hover:bg-gray-50 transition-colors' : ''
                                            ]"
                                        >
                                            <td class="px-6 py-4 whitespace-nowrap text-sm text-gray-500">
                                                {{ formatDate(entry.created_at) }}
                                            </td>
                                            <td class="px-6 py-4 whitespace-nowrap">
                                                <span
                                                    class="inline-flex items-center px-2.5 py-0.5 rounded-full text-xs font-medium"
                                                    :class="getTransactionTypeClass(entry.transaction_type)"
                                                >
                                                    {{ formatTransactionType(entry.transaction_type) }}
                                                </span>
                                            </td>
                                            <td class="px-6 py-4 whitespace-nowrap text-sm text-gray-900">
                                                <Link
                                                    v-if="entry.item && !entry.item.deleted_at"
                                                    :href="route('locations.items.show', [location.id, entry.item.id])"
                                                    class="text-link hover:text-brand-900"
                                                >
                                                    {{ entry.item.name }}
                                                </Link>
                                                <span v-else-if="entry.item">{{ entry.item.name }}</span>
                                                <span v-else-if="entry.transfer && entry.transfer.transfer_items.length > 1">
                                                    Multiple items ({{ entry.transfer.transfer_items.length }})
                                                </span>
                                                <span v-else>—</span>
                                            </td>
                                            <td class="px-6 py-4 whitespace-nowrap text-sm text-gray-900">
                                                {{ entry.user?.name || '—' }}
                                            </td>
                                            <td class="px-6 py-4 whitespace-nowrap text-sm font-medium" :class="getQuantityChangeClass(entry.quantity_change)">
                                                <span v-if="entry.source_type === 'item_history'">
                                                    {{ formatQuantityChange(entry.quantity_change) }}
                                                </span>
                                                <span v-else-if="entry.transfer">
                                                    {{ entry.transfer.transfer_items.reduce((sum, item) => sum + item.quantity, 0) }}
                                                </span>
                                                <span v-else>—</span>
                                            </td>
                                            <td class="px-6 py-4 text-sm text-gray-500 max-w-xs truncate" :title="entry.details || ''">
                                                <span v-if="entry.source_type === 'transfer' && entry.transfer">
                                                    <span v-if="entry.transaction_type === 'transfer_out'">
                                                        To: {{ entry.transfer.destination_location?.name || 'Unknown' }}
                                                    </span>
                                                    <span v-else>
                                                        From: {{ entry.transfer.source_location?.name || 'Unknown' }}
                                                    </span>
                                                </span>
                                                <span v-else>
                                                    {{ entry.details || '—' }}
                                                </span>
                                            </td>
                                        </tr>
                                    </tbody>
                                </table>
                            </div>

                            <!-- Mobile Card View (visible only on mobile) -->
                            <div class="md:hidden space-y-4">
                                <div
                                    v-for="entry in transactionHistory.data"
                                    :key="`${entry.source_type}-${entry.id}`"
                                    @click="handleRowClick(entry, $event)"
                                    :class="[
                                        'bg-surface border border-gray-200 rounded-lg p-4',
                                        isRowClickable(entry) ? 'cursor-pointer hover:bg-gray-50 hover:border-gray-300 transition-colors' : ''
                                    ]"
                                >
                                    <!-- Date and Type -->
                                    <div class="flex items-start justify-between mb-3">
                                        <div>
                                            <p class="text-xs text-gray-500">{{ formatDate(entry.created_at) }}</p>
                                            <span
                                                class="inline-flex items-center px-2.5 py-0.5 rounded-full text-xs font-medium mt-1"
                                                :class="getTransactionTypeClass(entry.transaction_type)"
                                            >
                                                {{ formatTransactionType(entry.transaction_type) }}
                                            </span>
                                        </div>
                                        <div class="text-right">
                                            <span class="text-xs text-gray-500">Quantity</span>
                                            <p class="text-sm font-medium" :class="getQuantityChangeClass(entry.quantity_change)">
                                                <span v-if="entry.source_type === 'item_history'">
                                                    {{ formatQuantityChange(entry.quantity_change) }}
                                                </span>
                                                <span v-else-if="entry.transfer">
                                                    {{ entry.transfer.transfer_items.reduce((sum, item) => sum + item.quantity, 0) }}
                                                </span>
                                                <span v-else>—</span>
                                            </p>
                                        </div>
                                    </div>

                                    <!-- Item -->
                                    <div class="mb-2">
                                        <span class="text-xs text-gray-500">Item:</span>
                                        <Link
                                            v-if="entry.item && !entry.item.deleted_at"
                                            :href="route('locations.items.show', [location.id, entry.item.id])"
                                            class="block text-sm font-medium text-link hover:text-brand-900"
                                        >
                                            {{ entry.item.name }}
                                        </Link>
                                        <span v-else-if="entry.item" class="block text-sm font-medium text-gray-900">{{ entry.item.name }}</span>
                                        <span v-else-if="entry.transfer && entry.transfer.transfer_items.length > 1" class="block text-sm text-gray-900">
                                            Multiple items ({{ entry.transfer.transfer_items.length }})
                                        </span>
                                        <span v-else class="block text-sm text-gray-500">—</span>
                                    </div>

                                    <!-- User -->
                                    <div class="mb-2">
                                        <span class="text-xs text-gray-500">User:</span>
                                        <p class="text-sm text-gray-900">{{ entry.user?.name || '—' }}</p>
                                    </div>

                                    <!-- Details -->
                                    <div>
                                        <span class="text-xs text-gray-500">Details:</span>
                                        <p class="text-sm text-gray-900">
                                            <span v-if="entry.source_type === 'transfer' && entry.transfer">
                                                <span v-if="entry.transaction_type === 'transfer_out'">
                                                    To: {{ entry.transfer.destination_location?.name || 'Unknown' }}
                                                </span>
                                                <span v-else>
                                                    From: {{ entry.transfer.source_location?.name || 'Unknown' }}
                                                </span>
                                            </span>
                                            <span v-else>
                                                {{ entry.details || '—' }}
                                            </span>
                                        </p>
                                    </div>
                                </div>
                            </div>

                            <!-- Pagination -->
                            <div v-if="transactionHistory.last_page > 1" class="mt-4 flex items-center justify-between border-t border-gray-200 pt-4">
                                <div class="text-sm text-gray-700">
                                    Showing {{ (transactionHistory.current_page - 1) * transactionHistory.per_page + 1 }} to
                                    {{ Math.min(transactionHistory.current_page * transactionHistory.per_page, transactionHistory.total) }} of
                                    {{ transactionHistory.total }} entries
                                </div>
                                <div class="flex gap-1">
                                    <template v-for="link in transactionHistory.links" :key="link.label">
                                        <Link
                                            v-if="link.url"
                                            :href="link.url"
                                            class="px-3 py-1 text-sm border rounded"
                                            :class="link.active ? 'bg-brand-600 text-white border-brand-600' : 'bg-surface text-gray-700 border-gray-300 hover:bg-gray-50'"
                                            v-html="link.label"
                                            preserve-scroll
                                        />
                                        <span
                                            v-else
                                            class="px-3 py-1 text-sm border rounded bg-gray-100 text-gray-600 border-gray-300"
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
    </AuthenticatedLayout>
</template>
