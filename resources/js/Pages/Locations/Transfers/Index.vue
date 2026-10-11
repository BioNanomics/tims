<script setup lang="ts">
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import { Head, Link, router } from '@inertiajs/vue3';
import { ref, computed, watch } from 'vue';
import PrimaryButton from '@/Components/PrimaryButton.vue';
import PullToRefresh from '@/Components/PullToRefresh.vue';
import { formatDate } from '@/Utils/dateUtils';
import { formatCurrency } from '@/Utils/currencyUtils';
import { getTransferStatusBadgeClass } from '@/Utils/statusColors';

interface TransferItem {
    id: number;
    quantity: number;
    quantity_approved?: number | null;
    transfer_type: string;
    source_item: { name: string; price: number | null } | null;
}

interface Transfer {
    id: number;
    transfer_items: TransferItem[];
    source_location: { id: number; name: string } | null;
    destination_location: { id: number; name: string } | null;
    status: string;
    effective_transfer_type: string;
    requested_by: { name: string };
    created_at: string;
    quantity_requested: number;
    quantity_approved: number | null;
    // Charge amount fields
    charge_amount?: number | null;
    override_charge_amount?: number | null;
    calculated_charge_amount?: number | null;
    // Price override fields
    awaiting_price_override_approval?: boolean;
    price_overridden?: boolean;
    price_override_approved?: boolean | null;
    action_required?: boolean;
}

interface PaginationLink {
    url: string | null;
    label: string;
    active: boolean;
}

interface PaginatedTransfers {
    data: Transfer[];
    current_page: number;
    last_page: number;
    per_page: number;
    total: number;
    from: number | null;
    to: number | null;
    links: PaginationLink[];
}

function getTransferId(transfer: Transfer): string {
    return `#${transfer.id}`;
}

function getTotalQuantity(transfer: Transfer): number {
    return transfer.transfer_items?.reduce((sum, item) => sum + (item.quantity || 0), 0) ?? 0;
}

function getTransferValue(transfer: Transfer): number {
    // Match backend logic: getEffectiveChargeAmount() method
    // Priority: charge_amount > override_charge_amount > calculated_charge_amount > calculate from items

    // First priority: final charge_amount (set after price approval or confirmation)
    if (transfer.charge_amount !== null && transfer.charge_amount !== undefined) {
        return transfer.charge_amount;
    }

    // Second priority: override amount if price was overridden
    if (transfer.price_overridden && transfer.override_charge_amount !== null && transfer.override_charge_amount !== undefined) {
        return transfer.override_charge_amount;
    }

    // Third priority: calculated amount
    if (transfer.calculated_charge_amount !== null && transfer.calculated_charge_amount !== undefined) {
        return transfer.calculated_charge_amount;
    }

    // Fourth priority: calculate from items (matching calculateTotalValue() method)
    let total = 0;
    for (const item of transfer.transfer_items ?? []) {
        // Skip loan items - they are not charged since they will be returned
        if (item.transfer_type === 'loan') {
            continue;
        }
        // Use item-level quantity, not transfer-level quantity
        const quantity = item.quantity_approved ?? item.quantity;
        const price = item.source_item?.price ?? 0;
        total += price * quantity;
    }
    return total;
}

interface Location {
    id: number;
    name: string;
}

const props = defineProps<{
    location: Location;
    transfers: PaginatedTransfers;
    filters: any;
    partnerLocations: Location[];
    availableStatuses: string[];
    availableDirections: string[];
    canManageInventory: boolean;
}>();

function formatDateDisplay(dateString: string): string {
    return formatDate(dateString, 'short');
}

// Navigate to transfer details
// Pass the current URL (with all filter query parameters) so the Show page can use it for the back button
function navigateToTransfer(transfer: Transfer): void {
    const currentUrl = window.location.pathname + window.location.search;
    router.visit(route('locations.transfers.show', [props.location.id, transfer.id]), {
        data: { returnUrl: currentUrl },
    });
}

// Handle pull-to-refresh
const handleRefresh = () => {
    router.reload({ only: ['transfers'] });
};

// Filter state
const showFilters = ref(false);
const directionFilter = ref(props.filters?.direction || 'all');

function initialStatusFilter(): string {
    const actionRequired =
        props.filters?.action_required === true ||
        props.filters?.action_required === 1 ||
        props.filters?.action_required === '1';
    if (props.canManageInventory && actionRequired) {
        return '__action_required__';
    }
    return props.filters?.status || 'all';
}
const statusFilter = ref(initialStatusFilter());

const partnerLocationFilter = ref(props.filters?.partner_location || 'all');

// Check if any filters are available
const hasAvailableFilters = computed(() => {
    return props.canManageInventory ||
           props.availableDirections.length > 0 ||
           props.availableStatuses.length > 0 ||
           props.partnerLocations.length > 0;
});

// Check if any filters are active
const hasActiveFilters = computed(() => {
    return directionFilter.value !== 'all' ||
           statusFilter.value !== 'all' ||
           partnerLocationFilter.value !== 'all';
});

// Apply filters
const applyFilters = () => {
    const params: Record<string, string> = {};

    if (directionFilter.value !== 'all') {
        params.direction = directionFilter.value;
    }
    if (statusFilter.value === '__action_required__') {
        params.action_required = '1';
    } else if (statusFilter.value !== 'all') {
        params.status = statusFilter.value;
    }
    if (partnerLocationFilter.value !== 'all') {
        params.partner_location = partnerLocationFilter.value;
    }

    router.get(route('locations.transfers.index', props.location.id), params, {
        preserveState: true,
        preserveScroll: true,
    });
};

// Clear all filters
const clearFilters = () => {
    directionFilter.value = 'all';
    statusFilter.value = 'all';
    partnerLocationFilter.value = 'all';
    router.get(route('locations.transfers.index', props.location.id), {}, {
        preserveState: true,
        preserveScroll: true,
    });
};

// Watch for filter changes and apply them
watch([directionFilter, statusFilter, partnerLocationFilter], () => {
    applyFilters();
});

// Pagination
const goToPage = (url: string | null) => {
    if (!url) return;
    router.visit(url, {
        preserveState: true,
        preserveScroll: true,
    });
};
</script>

<template>
    <Head :title="`Transfers - ${location.name}`" />
    <AuthenticatedLayout>
        <template #header>
            <div class="flex items-center justify-between">
                <div class="flex items-center gap-4">
                    <Link aria-label="Back to location" :href="route('locations.show', location.id)" class="text-gray-500 hover:text-gray-700">
                        <svg class="h-5 w-5" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M15 19l-7-7 7-7" />
                        </svg>
                    </Link>
                    <h2 class="text-xl font-semibold leading-tight text-gray-800">Transfers - {{ location.name }}</h2>
                </div>
                <!-- Desktop button (hidden on mobile) -->
                <Link :href="route('locations.transfers.create', location.id)" class="hidden md:block">
                    <PrimaryButton>Create Transfer</PrimaryButton>
                </Link>
            </div>
        </template>
        <PullToRefresh @refresh="handleRefresh">
            <div class="py-12">
                <div class="mx-auto max-w-7xl sm:px-6 lg:px-8">
                <!-- Mobile Action Button (visible only on mobile) -->
                <div class="md:hidden mb-4 px-4">
                    <Link :href="route('locations.transfers.create', location.id)" class="block">
                        <PrimaryButton class="w-full justify-center min-h-[44px]">Create Transfer</PrimaryButton>
                    </Link>
                </div>

                <!-- Filter Controls -->
                <div v-if="hasAvailableFilters" class="mb-4 px-4 sm:px-0">
                    <div class="flex flex-col sm:flex-row gap-3">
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

                    <!-- Filter Panel -->
                    <div v-if="showFilters" class="mt-4 bg-surface rounded-lg shadow-sm border border-gray-200 p-4">
                        <div class="grid grid-cols-1 md:grid-cols-2 lg:grid-cols-3 gap-4">
                            <!-- Direction Filter -->
                            <div v-if="availableDirections.length > 0">
                                <label class="block text-sm font-medium text-gray-700 mb-1">Direction</label>
                                <select
                                    v-model="directionFilter"
                                    class="w-full rounded-md border-gray-500 shadow-sm focus:border-brand-500 focus:ring-brand-500 min-h-[44px]"
                                >
                                    <option value="all">All Transfers</option>
                                    <option v-if="availableDirections.includes('incoming')" value="incoming">Incoming</option>
                                    <option v-if="availableDirections.includes('outgoing')" value="outgoing">Outgoing</option>
                                </select>
                            </div>

                            <!-- Status Filter (includes Action required for inventory managers) -->
                            <div v-if="availableStatuses.length > 0 || canManageInventory">
                                <label class="block text-sm font-medium text-gray-700 mb-1">Status</label>
                                <select
                                    v-model="statusFilter"
                                    class="w-full rounded-md border-gray-500 shadow-sm focus:border-brand-500 focus:ring-brand-500 min-h-[44px]"
                                >
                                    <option value="all">All Statuses</option>
                                    <option v-if="canManageInventory" value="__action_required__">Action required</option>
                                    <option v-if="availableStatuses.includes('pending')" value="pending">Pending</option>
                                    <option v-if="availableStatuses.includes('approved')" value="approved">Approved</option>
                                    <option v-if="availableStatuses.includes('completed')" value="completed">Completed</option>
                                    <option v-if="availableStatuses.includes('rejected')" value="rejected">Rejected</option>
                                    <option v-if="availableStatuses.includes('cancelled')" value="cancelled">Cancelled</option>
                                </select>
                            </div>

                            <!-- Partner Location Filter -->
                            <div v-if="partnerLocations.length > 0">
                                <label class="block text-sm font-medium text-gray-700 mb-1">Partner Location</label>
                                <select
                                    v-model="partnerLocationFilter"
                                    class="w-full rounded-md border-gray-500 shadow-sm focus:border-brand-500 focus:ring-brand-500 min-h-[44px]"
                                >
                                    <option value="all">All Locations</option>
                                    <option v-for="partnerLocation in partnerLocations" :key="partnerLocation.id" :value="partnerLocation.id">
                                        {{ partnerLocation.name }}
                                    </option>
                                </select>
                            </div>
                        </div>

                        <!-- Clear Filters Button -->
                        <div v-if="hasActiveFilters" class="mt-4 flex justify-end">
                            <button
                                @click="clearFilters"
                                class="inline-flex items-center gap-2 px-4 py-2 min-h-[44px] text-sm font-medium text-gray-700 bg-surface border border-gray-300 rounded-md hover:bg-gray-50 active:bg-gray-100"
                            >
                                <svg class="h-4 w-4" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M6 18L18 6M6 6l12 12" />
                                </svg>
                                Clear Filters
                            </button>
                        </div>
                    </div>
                </div>

                <!-- Transfer Count -->
                <div class="mb-3 px-4 sm:px-0 text-sm text-gray-600">
                    <span v-if="transfers.from && transfers.to">
                        Showing {{ transfers.from }} to {{ transfers.to }} of {{ transfers.total }} transfers
                    </span>
                    <span v-else-if="transfers.total > 0">
                        {{ transfers.total }} transfer{{ transfers.total !== 1 ? 's' : '' }}
                    </span>
                    <span v-else>
                        No transfers found
                    </span>
                </div>

                <div class="overflow-hidden bg-surface shadow-sm sm:rounded-lg">
                    <div class="p-6">
                        <div v-if="transfers.data.length === 0" class="text-center py-12">
                            <svg class="mx-auto h-12 w-12 text-gray-500" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M8 7h12m0 0l-4-4m4 4l-4 4m0 6H4m0 0l4 4m-4-4l4-4" />
                            </svg>
                            <h3 class="mt-2 text-sm font-medium text-gray-900">No transfers</h3>
                            <p class="mt-1 text-sm text-gray-500">Get started by creating a new transfer request.</p>
                            <div class="mt-6">
                                <Link :href="route('locations.transfers.create', location.id)">
                                    <PrimaryButton>Create Transfer</PrimaryButton>
                                </Link>
                            </div>
                        </div>
                        <!-- Desktop Table View (hidden on mobile) -->
                        <div v-else class="hidden md:block overflow-x-auto">
                            <table class="min-w-full divide-y divide-gray-200">
                                <thead class="bg-gray-50">
                                    <tr>
                                        <th class="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">Transfer ID</th>
                                        <th class="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">From → To</th>
                                        <th class="px-6 py-3 text-right text-xs font-medium text-gray-500 uppercase tracking-wider">Items</th>
                                        <th class="px-6 py-3 text-right text-xs font-medium text-gray-500 uppercase tracking-wider">Value</th>
                                        <th class="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">Status</th>
                                        <th class="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">Date</th>
                                    </tr>
                                </thead>
                                <tbody class="bg-surface divide-y divide-gray-200">
                                    <tr
                                        v-for="transfer in transfers.data"
                                        :key="transfer.id"
                                        @click="navigateToTransfer(transfer)"
                                        class="cursor-pointer hover:bg-gray-50 transition-colors"
                                    >
                                        <td class="px-6 py-4 whitespace-nowrap text-sm font-medium text-gray-900">{{ getTransferId(transfer) }}</td>
                                        <td class="px-6 py-4 whitespace-nowrap text-sm text-gray-500">
                                            {{ transfer.source_location?.name ?? 'Awaiting pairing' }} → {{ transfer.destination_location?.name ?? 'Awaiting pairing' }}
                                        </td>
                                        <td class="px-6 py-4 whitespace-nowrap text-sm text-right text-gray-900">{{ getTotalQuantity(transfer) }}</td>
                                        <td class="px-6 py-4 whitespace-nowrap text-sm text-right" :class="transfer.source_location?.id === location.id ? 'text-green-700' : 'text-red-700'">
                                            <span v-if="transfer.source_location?.id === location.id">+</span>
                                            <span v-else>-</span>
                                            {{ formatCurrency(getTransferValue(transfer)) }}
                                        </td>
                                        <td class="px-6 py-4 whitespace-nowrap">
                                            <div class="flex flex-col gap-1">
                                                <div class="flex flex-row flex-wrap items-center gap-1">
                                                    <span :class="['inline-flex items-center rounded-full px-2.5 py-0.5 text-xs font-medium capitalize', getTransferStatusBadgeClass(transfer.status)]">
                                                        {{ transfer.status }}
                                                    </span>
                                                    <span
                                                        v-if="transfer.action_required"
                                                        class="inline-flex items-center rounded-full px-2.5 py-0.5 text-xs font-medium bg-emerald-100 text-emerald-800"
                                                    >
                                                        Action required
                                                    </span>
                                                </div>
                                                <span v-if="transfer.awaiting_price_override_approval" class="inline-flex items-center rounded-full px-2 py-0.5 text-xs font-medium bg-amber-100 text-amber-800">
                                                    <svg class="h-3 w-3 mr-1 animate-pulse" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 8c-1.657 0-3 .895-3 2s1.343 2 3 2 3 .895 3 2-1.343 2-3 2m0-8c1.11 0 2.08.402 2.599 1M12 8V7m0 1v8m0 0v1m0-1c-1.11 0-2.08-.402-2.599-1M21 12a9 9 0 11-18 0 9 9 0 0118 0z" />
                                                    </svg>
                                                    Price Review
                                                </span>
                                            </div>
                                        </td>
                                        <td class="px-6 py-4 whitespace-nowrap text-sm text-gray-500">{{ formatDateDisplay(transfer.created_at) }}</td>
                                    </tr>
                                </tbody>
                            </table>
                        </div>

                        <!-- Mobile Card View (visible only on mobile) -->
                        <div v-if="transfers.data.length > 0" class="md:hidden space-y-4">
                            <div
                                v-for="transfer in transfers.data"
                                :key="transfer.id"
                                @click="navigateToTransfer(transfer)"
                                class="bg-surface border border-gray-200 rounded-lg p-4 cursor-pointer hover:shadow-md transition-shadow active:bg-gray-50"
                            >
                                <!-- Header with Transfer ID and Status -->
                                <div class="flex items-start justify-between mb-3">
                                    <div class="flex-1 min-w-0">
                                        <h3 class="text-sm font-semibold text-gray-900">
                                            {{ getTransferId(transfer) }}
                                        </h3>
                                        <p class="text-xs text-gray-500 mt-1">
                                            {{ transfer.source_location?.name ?? 'Awaiting pairing' }} → {{ transfer.destination_location?.name ?? 'Awaiting pairing' }}
                                        </p>
                                    </div>
                                    <div class="flex flex-col items-end gap-1 ml-2 flex-shrink-0">
                                        <div class="flex flex-row flex-wrap justify-end gap-1">
                                            <span :class="['inline-flex items-center rounded-full px-2.5 py-0.5 text-xs font-medium capitalize', getTransferStatusBadgeClass(transfer.status)]">
                                                {{ transfer.status }}
                                            </span>
                                            <span
                                                v-if="transfer.action_required"
                                                class="inline-flex items-center rounded-full px-2.5 py-0.5 text-xs font-medium bg-emerald-100 text-emerald-800"
                                            >
                                                Action required
                                            </span>
                                        </div>
                                        <span v-if="transfer.awaiting_price_override_approval" class="inline-flex items-center rounded-full px-2 py-0.5 text-xs font-medium bg-amber-100 text-amber-800">
                                            <svg class="h-3 w-3 mr-1 animate-pulse" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 8c-1.657 0-3 .895-3 2s1.343 2 3 2 3 .895 3 2-1.343 2-3 2m0-8c1.11 0 2.08.402 2.599 1M12 8V7m0 1v8m0 0v1m0-1c-1.11 0-2.08-.402-2.599-1M21 12a9 9 0 11-18 0 9 9 0 0118 0z" />
                                            </svg>
                                            Price Review
                                        </span>
                                    </div>
                                </div>

                                <!-- Details Grid -->
                                <div class="grid grid-cols-3 gap-3 text-sm">
                                    <div>
                                        <span class="text-gray-500 text-xs">Items</span>
                                        <p class="font-medium text-gray-900">{{ getTotalQuantity(transfer) }}</p>
                                    </div>
                                    <div>
                                        <span class="text-gray-500 text-xs">Value</span>
                                        <p class="font-medium" :class="transfer.source_location?.id === location.id ? 'text-green-700' : 'text-red-700'">
                                            <span v-if="transfer.source_location?.id === location.id">+</span>
                                            <span v-else>-</span>
                                            {{ formatCurrency(getTransferValue(transfer)) }}
                                        </p>
                                    </div>
                                    <div class="text-right">
                                        <span class="text-gray-500 text-xs">Date</span>
                                        <p class="font-medium text-gray-900">{{ formatDateDisplay(transfer.created_at) }}</p>
                                    </div>
                                </div>

                                <!-- Chevron indicator -->
                                <div class="flex justify-end mt-2">
                                    <svg class="h-5 w-5 text-gray-500" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 5l7 7-7 7" />
                                    </svg>
                                </div>
                            </div>
                        </div>

                        <!-- Pagination Controls -->
                        <div v-if="transfers.last_page > 1" class="mt-6 flex items-center justify-between border-t border-gray-200 pt-4">
                            <!-- Mobile Pagination -->
                            <div class="flex flex-1 justify-between sm:hidden">
                                <button
                                    @click="goToPage(transfers.links[0]?.url)"
                                    :disabled="!transfers.links[0]?.url"
                                    class="relative inline-flex items-center rounded-md border border-gray-300 bg-surface px-4 py-2 min-h-[44px] text-sm font-medium text-gray-700 hover:bg-gray-50 disabled:opacity-50 disabled:cursor-not-allowed"
                                >
                                    Previous
                                </button>
                                <button
                                    @click="goToPage(transfers.links[transfers.links.length - 1]?.url)"
                                    :disabled="!transfers.links[transfers.links.length - 1]?.url"
                                    class="relative ml-3 inline-flex items-center rounded-md border border-gray-300 bg-surface px-4 py-2 min-h-[44px] text-sm font-medium text-gray-700 hover:bg-gray-50 disabled:opacity-50 disabled:cursor-not-allowed"
                                >
                                    Next
                                </button>
                            </div>

                            <!-- Desktop Pagination -->
                            <div class="hidden sm:flex sm:flex-1 sm:items-center sm:justify-between">
                                <div>
                                    <p class="text-sm text-gray-700">
                                        Showing
                                        <span class="font-medium">{{ transfers.from }}</span>
                                        to
                                        <span class="font-medium">{{ transfers.to }}</span>
                                        of
                                        <span class="font-medium">{{ transfers.total }}</span>
                                        results
                                    </p>
                                </div>
                                <div>
                                    <nav class="isolate inline-flex -space-x-px rounded-md shadow-sm" aria-label="Pagination">
                                        <!-- Previous Button -->
                                        <button
                                            @click="goToPage(transfers.links[0]?.url)"
                                            :disabled="!transfers.links[0]?.url"
                                            class="relative inline-flex items-center rounded-l-md px-2 py-2 text-gray-500 ring-1 ring-inset ring-gray-300 hover:bg-gray-50 focus:z-20 focus:outline-offset-0 disabled:opacity-50 disabled:cursor-not-allowed"
                                        >
                                            <span class="sr-only">Previous</span>
                                            <svg class="h-5 w-5" viewBox="0 0 20 20" fill="currentColor">
                                                <path fill-rule="evenodd" d="M12.79 5.23a.75.75 0 01-.02 1.06L8.832 10l3.938 3.71a.75.75 0 11-1.04 1.08l-4.5-4.25a.75.75 0 010-1.08l4.5-4.25a.75.75 0 011.06.02z" clip-rule="evenodd" />
                                            </svg>
                                        </button>

                                        <!-- Page Numbers -->
                                        <template v-for="(link, index) in transfers.links" :key="index">
                                            <button
                                                v-if="index > 0 && index < transfers.links.length - 1"
                                                @click="goToPage(link.url)"
                                                :class="[
                                                    'relative inline-flex items-center px-4 py-2 text-sm font-semibold',
                                                    link.active
                                                        ? 'z-10 bg-brand-600 text-white focus:z-20 focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-brand-600'
                                                        : 'text-gray-900 ring-1 ring-inset ring-gray-300 hover:bg-gray-50 focus:z-20 focus:outline-offset-0'
                                                ]"
                                                v-html="link.label"
                                            ></button>
                                        </template>

                                        <!-- Next Button -->
                                        <button
                                            @click="goToPage(transfers.links[transfers.links.length - 1]?.url)"
                                            :disabled="!transfers.links[transfers.links.length - 1]?.url"
                                            class="relative inline-flex items-center rounded-r-md px-2 py-2 text-gray-500 ring-1 ring-inset ring-gray-300 hover:bg-gray-50 focus:z-20 focus:outline-offset-0 disabled:opacity-50 disabled:cursor-not-allowed"
                                        >
                                            <span class="sr-only">Next</span>
                                            <svg class="h-5 w-5" viewBox="0 0 20 20" fill="currentColor">
                                                <path fill-rule="evenodd" d="M7.21 14.77a.75.75 0 01.02-1.06L11.168 10 7.23 6.29a.75.75 0 111.04-1.08l4.5 4.25a.75.75 0 010 1.08l-4.5 4.25a.75.75 0 01-1.06-.02z" clip-rule="evenodd" />
                                            </svg>
                                        </button>
                                    </nav>
                                </div>
                            </div>
                        </div>
                    </div>
                </div>
                </div>
            </div>
        </PullToRefresh>
    </AuthenticatedLayout>
</template>

