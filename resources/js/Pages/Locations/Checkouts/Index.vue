<script setup lang="ts">
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import { Head, Link, router } from '@inertiajs/vue3';
import BackButton from '@/Components/BackButton.vue';
import { ref, watch } from 'vue';
import { formatDate } from '@/Utils/dateUtils';

interface Item {
    id: number;
    name: string;
    item_number: string;
}

interface User {
    id: number;
    name: string;
}

interface BorrowingLocation {
    id: number;
    name: string;
}

interface TransferItem {
    id: number;
    transfer: {
        id: number;
    };
}

interface Checkout {
    id: number;
    item: Item;
    user: User;
    borrowing_location: BorrowingLocation | null;
    transfer_item: TransferItem | null;
    quantity: number;
    checked_out_at: string;
    expected_return_at: string | null;
    notes: string | null;
    can_checkin: boolean;
    is_overdue: boolean;
    is_loan_transfer: boolean;
    is_location_loan: boolean;
}

interface PaginatedCheckouts {
    data: Checkout[];
    links: any[];
    current_page: number;
    last_page: number;
}

const props = defineProps<{
    location: any;
    checkouts: PaginatedCheckouts;
    overdueOnly: boolean;
    overdueCount: number;
    filters: {
        search?: string;
    };
}>();

// Initialize search from props
const searchQuery = ref(props.filters.search || '');

// Debounce timer
let debounceTimer: ReturnType<typeof setTimeout> | null = null;

const checkin = (itemId: number, checkoutId: number) => {
    if (confirm('Check in this item?')) {
        router.post(route('locations.items.checkin', [props.location.id, itemId, checkoutId]));
    }
};

const formatDateDisplay = (date: string | null) => formatDate(date, 'short');

const toggleFilter = (overdueOnly: boolean) => {
    const params: Record<string, any> = {};
    if (overdueOnly) params.overdue_only = 1;
    if (searchQuery.value.trim()) params.search = searchQuery.value.trim();

    router.get(route('locations.checkouts.index', props.location.id), params, {
        preserveState: true,
        preserveScroll: true,
    });
};

// Apply filters with debouncing for search
const applyFilters = (immediate = false) => {
    if (debounceTimer) clearTimeout(debounceTimer);

    const doApply = () => {
        const params: Record<string, any> = {};
        if (props.overdueOnly) params.overdue_only = 1;

        const trimmedSearch = searchQuery.value.trim();
        if (trimmedSearch) params.search = trimmedSearch;

        router.get(route('locations.checkouts.index', props.location.id), params, {
            preserveState: true,
            preserveScroll: true,
            replace: true,
        });
    };

    if (immediate) {
        doApply();
    } else {
        debounceTimer = setTimeout(doApply, 400);
    }
};

// Watch search with debouncing
watch(searchQuery, () => {
    applyFilters(false);
});
</script>

<template>
    <Head :title="`${overdueOnly ? 'Overdue' : 'Active'} Checkouts - ${location.name}`" />
    <AuthenticatedLayout>
        <template #header>
            <div class="flex flex-col sm:flex-row sm:items-center sm:justify-between gap-3">
                <div class="flex items-center gap-4">
                    <BackButton :href="route('locations.show', location.id)" aria-label="Back to location" />
                    <h2 class="text-xl font-semibold leading-tight text-gray-800">
                        {{ overdueOnly ? 'Overdue Checkouts' : 'Active Checkouts' }}
                    </h2>
                </div>
                <!-- Toggle buttons -->
                <div class="flex rounded-lg overflow-hidden border border-gray-300">
                    <button
                        @click="toggleFilter(false)"
                        :class="[
                            'px-4 py-2 text-sm font-medium min-h-[44px] transition-colors',
                            !overdueOnly
                                ? 'bg-brand-600 text-white'
                                : 'bg-surface text-gray-700 hover:bg-gray-50'
                        ]"
                    >
                        All Active
                    </button>
                    <button
                        @click="toggleFilter(true)"
                        :class="[
                            'px-4 py-2 text-sm font-medium min-h-[44px] transition-colors flex items-center gap-2',
                            overdueOnly
                                ? 'bg-red-600 text-white'
                                : 'bg-surface text-gray-700 hover:bg-gray-50'
                        ]"
                    >
                        Overdue Only
                        <span
                            v-if="overdueCount > 0"
                            :class="[
                                'inline-flex items-center justify-center px-2 py-0.5 text-xs font-bold rounded-full',
                                overdueOnly ? 'bg-surface text-red-600' : 'bg-red-100 text-red-800'
                            ]"
                        >
                            {{ overdueCount }}
                        </span>
                    </button>
                </div>
            </div>
        </template>
        <div class="py-12">
            <div class="mx-auto max-w-7xl sm:px-6 lg:px-8">
                <!-- Search Bar -->
                <div class="mb-4 px-4 sm:px-0">
                    <div class="relative">
                        <div class="absolute inset-y-0 left-0 pl-3 flex items-center pointer-events-none">
                            <svg class="h-5 w-5 text-gray-400" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M21 21l-6-6m2-5a7 7 0 11-14 0 7 7 0 0114 0z" />
                            </svg>
                        </div>
                        <input
                            v-model="searchQuery"
                            type="text"
                            placeholder="Search by item, borrower, or notes..."
                            class="block w-full pl-10 pr-10 py-2 border border-gray-300 rounded-md leading-5 bg-surface placeholder-gray-500 focus:outline-none focus:ring-1 focus:ring-brand-500 focus:border-brand-500 sm:text-sm"
                        />
                        <!-- Clear button -->
                        <button
                            v-if="searchQuery"
                            @click="searchQuery = ''"
                            type="button"
                            class="absolute inset-y-0 right-0 pr-3 flex items-center text-gray-400 hover:text-gray-600"
                            title="Clear search"
                        >
                            <svg class="h-5 w-5" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M6 18L18 6M6 6l12 12" />
                            </svg>
                        </button>
                    </div>
                </div>

                <div class="overflow-hidden bg-surface shadow-sm sm:rounded-lg">
                    <div class="p-6">
                        <div v-if="checkouts.data.length === 0" class="text-center py-12">
                            <p class="text-gray-600">
                                <template v-if="searchQuery">
                                    No checkouts found matching "{{ searchQuery }}".
                                </template>
                                <template v-else>
                                    {{ overdueOnly ? 'No overdue checkouts.' : 'No active checkouts.' }}
                                </template>
                            </p>
                        </div>

                        <div v-else>
                            <!-- Desktop Table View (hidden on mobile) -->
                            <div class="hidden md:block overflow-x-auto">
                                <table class="min-w-full divide-y divide-gray-200">
                                    <thead class="bg-gray-50">
                                        <tr>
                                            <th class="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">Item</th>
                                            <th class="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">Borrower</th>
                                            <th class="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">Quantity</th>
                                            <th class="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">Checked Out</th>
                                            <th class="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">Expected Return</th>
                                            <th class="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">Actions</th>
                                        </tr>
                                    </thead>
                                    <tbody class="bg-surface divide-y divide-gray-200">
                                        <tr v-for="checkout in checkouts.data" :key="checkout.id">
                                            <td class="px-6 py-4 whitespace-nowrap">
                                                <Link :href="route('locations.items.show', [location.id, checkout.item.id])" class="text-link hover:text-brand-900">
                                                    {{ checkout.item.name }}
                                                </Link>
                                                <div class="text-sm text-gray-500">{{ checkout.item.item_number }}</div>
                                            </td>
                                            <td class="px-6 py-4 whitespace-nowrap text-sm text-gray-900">
                                                <!-- Location-to-location loan (via transfer) -->
                                                <template v-if="checkout.is_loan_transfer && checkout.borrowing_location">
                                                    <div>
                                                        {{ checkout.user.name }} <span class="text-gray-500">({{ checkout.borrowing_location.name }})</span>
                                                    </div>
                                                    <div class="text-xs text-gray-500 mt-0.5">
                                                        <Link
                                                            v-if="checkout.transfer_item?.transfer"
                                                            :href="route('locations.transfers.show', [location.id, checkout.transfer_item.transfer.id])"
                                                            class="text-link hover:text-brand-900"
                                                        >
                                                            Transfer #{{ checkout.transfer_item.transfer.id }}
                                                        </Link>
                                                    </div>
                                                </template>
                                                <!-- Regular user checkout -->
                                                <template v-else>
                                                    {{ checkout.user.name }}
                                                </template>
                                            </td>
                                            <td class="px-6 py-4 whitespace-nowrap text-sm text-gray-900">
                                                {{ checkout.quantity }}
                                            </td>
                                            <td class="px-6 py-4 whitespace-nowrap text-sm text-gray-900">
                                                {{ formatDateDisplay(checkout.checked_out_at) }}
                                            </td>
                                            <td class="px-6 py-4 whitespace-nowrap text-sm">
                                                <span v-if="checkout.expected_return_at" :class="checkout.is_overdue ? 'text-red-600 font-medium' : 'text-gray-900'">
                                                    {{ formatDateDisplay(checkout.expected_return_at) }}
                                                    <span v-if="checkout.is_overdue" class="ml-2 inline-flex items-center rounded-full bg-red-100 px-2 py-0.5 text-xs font-medium text-red-800">
                                                        Overdue
                                                    </span>
                                                </span>
                                                <span v-else class="text-gray-400">-</span>
                                            </td>
                                            <td class="px-6 py-4 whitespace-nowrap text-sm">
                                                <!-- For loan transfers, link to transfer page for return -->
                                                <template v-if="checkout.is_loan_transfer && checkout.transfer_item?.transfer">
                                                    <Link
                                                        :href="route('locations.transfers.show', [location.id, checkout.transfer_item.transfer.id])"
                                                        class="text-link hover:text-brand-900"
                                                    >
                                                        View Transfer
                                                    </Link>
                                                </template>
                                                <!-- Regular checkout - show check in button -->
                                                <template v-else>
                                                    <button
                                                        v-if="checkout.can_checkin"
                                                        @click="checkin(checkout.item.id, checkout.id)"
                                                        class="text-link hover:text-brand-900"
                                                    >
                                                        Check In
                                                    </button>
                                                    <span v-else class="text-gray-400 text-sm">
                                                        No permission
                                                    </span>
                                                </template>
                                            </td>
                                        </tr>
                                    </tbody>
                                </table>
                            </div>

                            <!-- Mobile Card View (visible only on mobile) -->
                            <div class="md:hidden space-y-4">
                                <div
                                    v-for="checkout in checkouts.data"
                                    :key="checkout.id"
                                    class="bg-surface border border-gray-200 rounded-lg p-4"
                                >
                                    <!-- Header with Item Name -->
                                    <div class="mb-3">
                                        <Link :href="route('locations.items.show', [location.id, checkout.item.id])" class="text-sm font-semibold text-link hover:text-brand-900">
                                            {{ checkout.item.name }}
                                        </Link>
                                        <p v-if="checkout.item.item_number" class="text-xs text-gray-500 mt-1">
                                            {{ checkout.item.item_number }}
                                        </p>
                                    </div>

                                    <!-- Location Loan Badge -->
                                    <div v-if="checkout.is_location_loan && checkout.borrowing_location" class="mb-3">
                                        <div class="flex items-center gap-1.5 text-sm">
                                            <svg class="w-4 h-4 text-blue-500" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M19 21V5a2 2 0 00-2-2H7a2 2 0 00-2 2v16m14 0h2m-2 0h-5m-9 0H3m2 0h5M9 7h1m-1 4h1m4-4h1m-1 4h1m-5 10v-5a1 1 0 011-1h2a1 1 0 011 1v5m-4 0h4" />
                                            </svg>
                                            <span class="font-medium text-blue-700">Loaned to {{ checkout.borrowing_location.name }}</span>
                                        </div>
                                        <Link
                                            v-if="checkout.transfer_item?.transfer"
                                            :href="route('locations.transfers.show', [location.id, checkout.transfer_item.transfer.id])"
                                            class="text-xs text-link hover:text-brand-900 mt-1 inline-block"
                                        >
                                            Transfer #{{ checkout.transfer_item.transfer.id }}
                                        </Link>
                                    </div>

                                    <!-- Details Grid -->
                                    <div class="grid grid-cols-2 gap-3 text-sm mb-4">
                                        <div>
                                            <span class="text-gray-500 text-xs">Borrower</span>
                                            <p class="font-medium text-gray-900">
                                                {{ checkout.user.name }}
                                                <span v-if="checkout.is_loan_transfer && checkout.borrowing_location" class="text-gray-500">({{ checkout.borrowing_location.name }})</span>
                                            </p>
                                        </div>
                                        <div>
                                            <span class="text-gray-500 text-xs">Quantity</span>
                                            <p class="font-medium text-gray-900">{{ checkout.quantity }}</p>
                                        </div>
                                        <div>
                                            <span class="text-gray-500 text-xs">Checked Out</span>
                                            <p class="font-medium text-gray-900">{{ formatDateDisplay(checkout.checked_out_at) }}</p>
                                        </div>
                                        <div>
                                            <span class="text-gray-500 text-xs">Expected Return</span>
                                            <p v-if="checkout.expected_return_at" :class="['font-medium', checkout.is_overdue ? 'text-red-600' : 'text-gray-900']">
                                                {{ formatDateDisplay(checkout.expected_return_at) }}
                                            </p>
                                            <p v-else class="text-gray-400">-</p>
                                        </div>
                                    </div>

                                    <!-- Overdue Badge -->
                                    <div v-if="checkout.is_overdue" class="mb-3">
                                        <span class="inline-flex items-center rounded-full bg-red-100 px-2.5 py-0.5 text-xs font-medium text-red-800">
                                            Overdue
                                        </span>
                                    </div>

                                    <!-- Action Button -->
                                    <template v-if="checkout.is_loan_transfer && checkout.transfer_item?.transfer">
                                        <Link
                                            :href="route('locations.transfers.show', [location.id, checkout.transfer_item.transfer.id])"
                                            class="w-full min-h-[44px] px-4 py-2 bg-brand-600 text-white rounded-md hover:bg-brand-700 active:bg-brand-700 dark:hover:bg-brand-600 dark:active:bg-brand-600 font-medium flex items-center justify-center"
                                        >
                                            View Transfer
                                        </Link>
                                    </template>
                                    <template v-else>
                                        <button
                                            v-if="checkout.can_checkin"
                                            @click="checkin(checkout.item.id, checkout.id)"
                                            class="w-full min-h-[44px] px-4 py-2 bg-brand-600 text-white rounded-md hover:bg-brand-700 active:bg-brand-700 dark:hover:bg-brand-600 dark:active:bg-brand-600 font-medium"
                                        >
                                            Check In
                                        </button>
                                        <div v-else class="w-full min-h-[44px] px-4 py-2 bg-gray-100 text-gray-500 rounded-md font-medium flex items-center justify-center">
                                            No permission to check in
                                        </div>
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
