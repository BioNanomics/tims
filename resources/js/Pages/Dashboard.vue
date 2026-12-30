<script setup lang="ts">
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import { Head, Link, router } from '@inertiajs/vue3';
import { ref } from 'vue';
import { formatDate } from '@/Utils/dateUtils';

interface Location {
    id: number;
    name: string;
    items_count: number;
    pivot: { role: string; is_favorite: boolean; is_member: boolean };
}

interface Checkout {
    id: number;
    item_id: number;
    location_id: number;
    item_name: string;
    user_name: string;
    location_name: string;
    checked_out_at: string;
    checked_in_at: string | null;
    is_overdue: boolean;
}

interface OverdueCheckout {
    id: number;
    item_id: number;
    item_name: string;
    user_name?: string;
    location_id: number;
    location_name: string;
    quantity: number;
    expected_return_at: string;
    days_overdue: number;
}

interface Transfer {
    id: number;
    item_name: string;
    quantity: number;
    source_location_id: number | null;
    destination_location_id: number | null;
    source_location: string;
    destination_location: string;
    requested_by: string;
    created_at: string;
    type: string;
}

interface LowStockItem {
    id: number;
    name: string;
    sku: string;
    quantity_on_hand: number;
    /** Null when only a storage location is low, not the item's total. */
    reorder_point: number | null;
    low_storage_locations: Array<{ id: number; path: string; quantity: number; restock_threshold: number }>;
    location_id: number;
    location_name: string;
}

interface Stats {
    total_locations: number;
    total_items: number;
    low_stock_items: number;
    active_checkouts: number;
    pending_transfers: number;
}

const props = defineProps<{
    stats: Stats;
    dashboardLocations: Location[];
    recentCheckouts: Checkout[];
    pendingTransfers: Transfer[];
    lowStockItems: LowStockItem[];
    unreadNotifications: number;
    isGlobalAdmin: boolean;
    isManager: boolean;
    myOverdueCheckouts: OverdueCheckout[];
    locationOverdueCheckouts: OverdueCheckout[];
}>();

const formatDateWithTime = (dateString: string) => formatDate(dateString, 'withTime');
const formatShortDate = (dateString: string) => formatDate(dateString, 'shortNoYear');

/**
 * Determine which location ID to use for the transfer link.
 * Returns a location ID that the current user has access to.
 * Prefers the destination location if the user has access to it,
 * otherwise falls back to the source location.
 */
function getAccessibleLocationId(transfer: Transfer): number {
    const userLocationIds = props.dashboardLocations.map(loc => loc.id);

    // If user has access to destination location, use it
    if (transfer.destination_location_id && userLocationIds.includes(transfer.destination_location_id)) {
        return transfer.destination_location_id;
    }

    // If user has access to source location, use it
    if (transfer.source_location_id && userLocationIds.includes(transfer.source_location_id)) {
        return transfer.source_location_id;
    }

    // Fallback to source location (shouldn't happen if backend filtering is correct)
    return transfer.source_location_id ?? transfer.destination_location_id ?? 0;
}

// Track optimistic favorite states
const optimisticFavorites = ref<Record<number, boolean>>({});

function canFavorite(location: Location): boolean {
    // Global admins can only favorite locations where they are actual members
    if (props.isGlobalAdmin) {
        return location.pivot.is_member;
    }
    // Regular users can favorite all their locations
    return true;
}

function toggleFavorite(location: Location, event: Event) {
    event.preventDefault();
    event.stopPropagation();

    // Don't allow favoriting if user is not a member
    if (!canFavorite(location)) {
        return;
    }

    const currentState = optimisticFavorites.value[location.id] ?? location.pivot.is_favorite;
    const newState = !currentState;

    // Optimistically update UI
    optimisticFavorites.value[location.id] = newState;

    // Make the request
    const method = newState ? 'post' : 'delete';
    router[method](route(`locations.favorite.${newState ? 'store' : 'destroy'}`, location.id), {}, {
        preserveScroll: true,
        preserveState: true,
        onError: () => {
            // Revert on error
            optimisticFavorites.value[location.id] = currentState;
        },
        onSuccess: () => {
            // Clear optimistic state on success (server state is now correct)
            delete optimisticFavorites.value[location.id];
        },
    });
}

function isFavorite(location: Location): boolean {
    return optimisticFavorites.value[location.id] ?? location.pivot.is_favorite;
}
</script>

<template>
    <Head title="Dashboard" />

    <AuthenticatedLayout>
        <template #header>
            <div class="flex items-center justify-between">
                <h2 class="text-xl font-semibold leading-tight text-gray-800">Dashboard</h2>
                <Link
                    v-if="unreadNotifications > 0"
                    :href="route('notifications.index')"
                    class="inline-flex items-center gap-2 rounded-lg bg-brand-50 px-3 py-1.5 text-sm font-medium text-brand-fg hover:bg-brand-100"
                >
                    <svg class="h-4 w-4" fill="none" viewBox="0 0 24 24" stroke-width="1.5" stroke="currentColor">
                        <path stroke-linecap="round" stroke-linejoin="round" d="M14.857 17.082a23.848 23.848 0 005.454-1.31A8.967 8.967 0 0118 9.75v-.7V9A6 6 0 006 9v.75a8.967 8.967 0 01-2.312 6.022c1.733.64 3.56 1.085 5.455 1.31m5.714 0a24.255 24.255 0 01-5.714 0m5.714 0a3 3 0 11-5.714 0" />
                    </svg>
                    {{ unreadNotifications }} new notification{{ unreadNotifications > 1 ? 's' : '' }}
                </Link>
            </div>
        </template>

        <div class="py-8">
            <div class="mx-auto max-w-7xl px-4 sm:px-6 lg:px-8">
                <!-- Stats Cards -->
                <div class="grid gap-4 sm:grid-cols-2 lg:grid-cols-5">
                    <div class="rounded-lg bg-surface p-6 shadow-sm ring-1 ring-gray-200">
                        <div class="text-sm font-medium text-gray-500">Locations</div>
                        <div class="mt-2 text-3xl font-bold text-gray-900">{{ stats.total_locations }}</div>
                    </div>
                    <div class="rounded-lg bg-surface p-6 shadow-sm ring-1 ring-gray-200">
                        <div class="text-sm font-medium text-gray-500">Total Items</div>
                        <div class="mt-2 text-3xl font-bold text-gray-900">{{ stats.total_items }}</div>
                    </div>
                    <div class="rounded-lg bg-surface p-6 shadow-sm ring-1 ring-gray-200">
                        <div class="text-sm font-medium text-gray-500">Low Stock</div>
                        <div class="mt-2 text-3xl font-bold" :class="stats.low_stock_items > 0 ? 'text-amber-fg' : 'text-gray-900'">
                            {{ stats.low_stock_items }}
                        </div>
                    </div>
                    <div class="rounded-lg bg-surface p-6 shadow-sm ring-1 ring-gray-200">
                        <div class="text-sm font-medium text-gray-500">Active Checkouts</div>
                        <div class="mt-2 text-3xl font-bold text-gray-900">{{ stats.active_checkouts }}</div>
                    </div>
                    <div class="rounded-lg bg-surface p-6 shadow-sm ring-1 ring-gray-200">
                        <div class="text-sm font-medium text-gray-500">Pending Transfers</div>
                        <div class="mt-2 text-3xl font-bold" :class="stats.pending_transfers > 0 ? 'text-link' : 'text-gray-900'">
                            {{ stats.pending_transfers }}
                        </div>
                    </div>
                </div>

                <!-- Quick Actions & Your Locations -->
                <div class="mt-8 grid gap-8 lg:grid-cols-3">
                    <!-- Your Locations -->
                    <div class="lg:col-span-2">
                        <div class="rounded-lg bg-surface shadow-sm ring-1 ring-gray-200">
                            <div class="border-b border-gray-200 px-6 py-4">
                                <div class="flex items-center justify-between">
                                    <h3 class="text-lg font-semibold text-gray-900">Your Locations</h3>
                                    <Link :href="route('locations.create')" class="text-sm font-medium text-link hover:text-brand-800">
                                        + Add Location
                                    </Link>
                                </div>
                            </div>
                            <div v-if="dashboardLocations.length === 0" class="p-6 text-center text-gray-500">
                                <p>You don't have any locations yet.</p>
                                <Link :href="route('locations.create')" class="mt-2 inline-block text-link hover:text-brand-800">
                                    Create your first location
                                </Link>
                            </div>
                            <ul v-else class="divide-y divide-gray-200">
                                <li v-for="location in dashboardLocations" :key="location.id" class="group">
                                    <div class="flex items-center justify-between px-6 py-4 min-h-[60px] hover:bg-gray-50">
                                        <Link :href="route('locations.show', location.id)" class="flex-1 flex items-center gap-3 min-w-0">
                                            <!-- Favorite Star Button - only show for members -->
                                            <button
                                                v-if="canFavorite(location)"
                                                @click="(e) => toggleFavorite(location, e)"
                                                type="button"
                                                class="flex-shrink-0 p-1 rounded hover:bg-gray-100 transition-colors"
                                                :aria-label="isFavorite(location) ? 'Remove from favorites' : 'Add to favorites'"
                                                :title="isFavorite(location) ? 'Remove from favorites' : 'Add to favorites'"
                                            >
                                                <!-- Filled star for favorites -->
                                                <svg v-if="isFavorite(location)" class="h-5 w-5 text-yellow-800" fill="currentColor" viewBox="0 0 24 24">
                                                    <path d="M12 2l3.09 6.26L22 9.27l-5 4.87 1.18 6.88L12 17.77l-6.18 3.25L7 14.14 2 9.27l6.91-1.01L12 2z" />
                                                </svg>
                                                <!-- Outline star for non-favorites -->
                                                <svg v-else class="h-5 w-5 text-gray-500 group-hover:text-gray-600" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M11.049 2.927c.3-.921 1.603-.921 1.902 0l1.519 4.674a1 1 0 00.95.69h4.915c.969 0 1.371 1.24.588 1.81l-3.976 2.888a1 1 0 00-.363 1.118l1.518 4.674c.3.922-.755 1.688-1.538 1.118l-3.976-2.888a1 1 0 00-1.176 0l-3.976 2.888c-.783.57-1.838-.197-1.538-1.118l1.518-4.674a1 1 0 00-.363-1.118l-3.976-2.888c-.784-.57-.38-1.81.588-1.81h4.914a1 1 0 00.951-.69l1.519-4.674z" />
                                                </svg>
                                            </button>
                                            <!-- Spacer for non-members to maintain alignment -->
                                            <div v-else class="flex-shrink-0 w-7"></div>

                                            <div class="flex-1 min-w-0">
                                                <div class="font-medium text-gray-900">{{ location.name }}</div>
                                                <div class="text-sm text-gray-500">{{ location.items_count }} items</div>
                                            </div>
                                        </Link>
                                        <span class="flex-shrink-0 inline-flex items-center rounded-full px-2.5 py-0.5 text-xs font-medium capitalize"
                                            :class="{
                                                'bg-brand-100 text-brand-800': location.pivot.role === 'system_admin',
                                                'bg-green-100 text-green-800': location.pivot.role === 'admin',
                                                'bg-yellow-100 text-yellow-800': location.pivot.role === 'inventory_manager',
                                                'bg-gray-100 text-gray-800': location.pivot.role === 'member',
                                            }">
                                            {{ location.pivot.role === 'system_admin' ? 'System Admin' : location.pivot.role.replace('_', ' ') }}
                                        </span>
                                    </div>
                                </li>
                            </ul>
                        </div>
                    </div>

                    <!-- Quick Actions -->
                    <div>
                        <div class="rounded-lg bg-surface shadow-sm ring-1 ring-gray-200">
                            <div class="border-b border-gray-200 px-6 py-4">
                                <h3 class="text-lg font-semibold text-gray-900">Quick Actions</h3>
                            </div>
                            <div class="p-4 space-y-2">
                                <Link :href="route('locations.create')" class="flex items-center gap-3 rounded-lg px-4 py-3 min-h-[44px] text-gray-700 hover:bg-gray-50 active:bg-gray-100">
                                    <svg class="h-5 w-5 text-gray-500" fill="none" viewBox="0 0 24 24" stroke-width="1.5" stroke="currentColor">
                                        <path stroke-linecap="round" stroke-linejoin="round" d="M12 4.5v15m7.5-7.5h-15" />
                                    </svg>
                                    Create New Location
                                </Link>
                                <Link :href="route('notifications.index')" class="flex items-center gap-3 rounded-lg px-4 py-3 min-h-[44px] text-gray-700 hover:bg-gray-50 active:bg-gray-100">
                                    <svg class="h-5 w-5 text-gray-500" fill="none" viewBox="0 0 24 24" stroke-width="1.5" stroke="currentColor">
                                        <path stroke-linecap="round" stroke-linejoin="round" d="M14.857 17.082a23.848 23.848 0 005.454-1.31A8.967 8.967 0 0118 9.75v-.7V9A6 6 0 006 9v.75a8.967 8.967 0 01-2.312 6.022c1.733.64 3.56 1.085 5.455 1.31m5.714 0a24.255 24.255 0 01-5.714 0m5.714 0a3 3 0 11-5.714 0" />
                                    </svg>
                                    View Notifications
                                </Link>
                                <Link :href="route('notification-preferences.index')" class="flex items-center gap-3 rounded-lg px-4 py-3 min-h-[44px] text-gray-700 hover:bg-gray-50 active:bg-gray-100">
                                    <svg class="h-5 w-5 text-gray-500" fill="none" viewBox="0 0 24 24" stroke-width="1.5" stroke="currentColor">
                                        <path stroke-linecap="round" stroke-linejoin="round" d="M9.594 3.94c.09-.542.56-.94 1.11-.94h2.593c.55 0 1.02.398 1.11.94l.213 1.281c.063.374.313.686.645.87.074.04.147.083.22.127.324.196.72.257 1.075.124l1.217-.456a1.125 1.125 0 011.37.49l1.296 2.247a1.125 1.125 0 01-.26 1.431l-1.003.827c-.293.24-.438.613-.431.992a6.759 6.759 0 010 .255c-.007.378.138.75.43.99l1.005.828c.424.35.534.954.26 1.43l-1.298 2.247a1.125 1.125 0 01-1.369.491l-1.217-.456c-.355-.133-.75-.072-1.076.124a6.57 6.57 0 01-.22.128c-.331.183-.581.495-.644.869l-.213 1.28c-.09.543-.56.941-1.11.941h-2.594c-.55 0-1.02-.398-1.11-.94l-.213-1.281c-.062-.374-.312-.686-.644-.87a6.52 6.52 0 01-.22-.127c-.325-.196-.72-.257-1.076-.124l-1.217.456a1.125 1.125 0 01-1.369-.49l-1.297-2.247a1.125 1.125 0 01.26-1.431l1.004-.827c.292-.24.437-.613.43-.992a6.932 6.932 0 010-.255c.007-.378-.138-.75-.43-.99l-1.004-.828a1.125 1.125 0 01-.26-1.43l1.297-2.247a1.125 1.125 0 011.37-.491l1.216.456c.356.133.751.072 1.076-.124.072-.044.146-.087.22-.128.332-.183.582-.495.644-.869l.214-1.281z" />
                                        <path stroke-linecap="round" stroke-linejoin="round" d="M15 12a3 3 0 11-6 0 3 3 0 016 0z" />
                                    </svg>
                                    Notification Settings
                                </Link>
                            </div>
                        </div>
                    </div>
                </div>

                <!-- Overdue Checkouts (only visible to inventory managers and admins) -->
                <div v-if="isManager && (myOverdueCheckouts.length > 0 || locationOverdueCheckouts.length > 0)" class="mt-8 grid gap-8 lg:grid-cols-2">
                    <!-- My Overdue Checkouts -->
                    <div v-if="myOverdueCheckouts.length > 0" class="rounded-lg bg-surface shadow-sm ring-1 ring-red-200">
                        <div class="border-b border-red-200 bg-red-50 px-6 py-4 rounded-t-lg">
                            <div class="flex items-center gap-2">
                                <svg class="h-5 w-5 text-red-fg" fill="none" viewBox="0 0 24 24" stroke-width="1.5" stroke="currentColor">
                                    <path stroke-linecap="round" stroke-linejoin="round" d="M12 9v3.75m-9.303 3.376c-.866 1.5.217 3.374 1.948 3.374h14.71c1.73 0 2.813-1.874 1.948-3.374L13.949 3.378c-.866-1.5-3.032-1.5-3.898 0L2.697 16.126zM12 15.75h.007v.008H12v-.008z" />
                                </svg>
                                <h3 class="text-lg font-semibold text-red-800">Items I've Borrowed (Overdue)</h3>
                            </div>
                        </div>
                        <ul class="divide-y divide-gray-200">
                            <li v-for="checkout in myOverdueCheckouts" :key="checkout.id">
                                <Link :href="route('locations.items.show', [checkout.location_id, checkout.item_id])" class="flex items-center justify-between px-6 py-4 hover:bg-red-50">
                                    <div>
                                        <div class="font-medium text-gray-900">{{ checkout.item_name }}</div>
                                        <div class="text-sm text-gray-500">{{ checkout.location_name }} · Qty: {{ checkout.quantity }}</div>
                                    </div>
                                    <div class="text-right">
                                        <div class="text-sm font-semibold text-red-fg">{{ checkout.days_overdue }} days overdue</div>
                                        <div class="text-xs text-gray-500">Due {{ formatShortDate(checkout.expected_return_at) }}</div>
                                    </div>
                                </Link>
                            </li>
                        </ul>
                    </div>

                    <!-- Overdue Items from Managed Locations -->
                    <div v-if="locationOverdueCheckouts.length > 0" class="rounded-lg bg-surface shadow-sm ring-1 ring-amber-200">
                        <div class="border-b border-amber-200 bg-amber-50 px-6 py-4 rounded-t-lg">
                            <div class="flex items-center gap-2">
                                <svg class="h-5 w-5 text-amber-fg" fill="none" viewBox="0 0 24 24" stroke-width="1.5" stroke="currentColor">
                                    <path stroke-linecap="round" stroke-linejoin="round" d="M12 9v3.75m9-.75a9 9 0 11-18 0 9 9 0 0118 0zm-9 3.75h.008v.008H12v-.008z" />
                                </svg>
                                <h3 class="text-lg font-semibold text-amber-800">Overdue Items from My Locations</h3>
                            </div>
                        </div>
                        <ul class="divide-y divide-gray-200">
                            <li v-for="checkout in locationOverdueCheckouts" :key="checkout.id">
                                <Link :href="route('locations.items.show', [checkout.location_id, checkout.item_id])" class="flex items-center justify-between px-6 py-4 hover:bg-amber-50">
                                    <div>
                                        <div class="font-medium text-gray-900">{{ checkout.item_name }}</div>
                                        <div class="text-sm text-gray-500">{{ checkout.user_name }} · {{ checkout.location_name }}</div>
                                    </div>
                                    <div class="text-right">
                                        <div class="text-sm font-semibold text-amber-fg">{{ checkout.days_overdue }} days overdue</div>
                                        <div class="text-xs text-gray-500">Due {{ formatShortDate(checkout.expected_return_at) }}</div>
                                    </div>
                                </Link>
                            </li>
                        </ul>
                    </div>
                </div>

                <!-- Pending Transfers & Low Stock -->
                <div class="mt-8 grid gap-8 lg:grid-cols-2">
                    <!-- Pending Transfers -->
                    <div class="rounded-lg bg-surface shadow-sm ring-1 ring-gray-200">
                        <div class="border-b border-gray-200 px-6 py-4">
                            <h3 class="text-lg font-semibold text-gray-900">Pending Transfers</h3>
                        </div>
                        <div v-if="pendingTransfers.length === 0" class="p-6 text-center text-gray-500">
                            No pending transfers
                        </div>
                        <ul v-else class="divide-y divide-gray-200">
                            <li v-for="transfer in pendingTransfers" :key="transfer.id">
                                <Link
                                    :href="route('locations.transfers.show', [getAccessibleLocationId(transfer), transfer.id])"
                                    class="flex items-center justify-between px-6 py-4 hover:bg-gray-50 active:bg-gray-100"
                                >
                                    <div>
                                        <div class="font-medium text-gray-900">{{ transfer.item_name }}</div>
                                        <div class="text-sm text-gray-500">
                                            {{ transfer.quantity }} units · {{ transfer.source_location }} → {{ transfer.destination_location }}
                                        </div>
                                        <div class="text-xs text-gray-500 mt-1">
                                            Requested by {{ transfer.requested_by }} · {{ formatDateWithTime(transfer.created_at) }}
                                        </div>
                                    </div>
                                    <span class="inline-flex items-center rounded-full bg-amber-100 px-2.5 py-0.5 text-xs font-medium text-amber-800 capitalize">
                                        {{ transfer.type }}
                                    </span>
                                </Link>
                            </li>
                        </ul>
                    </div>

                    <!-- Low Stock Items -->
                    <div class="rounded-lg bg-surface shadow-sm ring-1 ring-gray-200">
                        <div class="border-b border-gray-200 px-6 py-4">
                            <h3 class="text-lg font-semibold text-gray-900">Low Stock Items</h3>
                        </div>
                        <div v-if="lowStockItems.length === 0" class="p-6 text-center text-gray-500">
                            All items are well stocked
                        </div>
                        <ul v-else class="divide-y divide-gray-200 max-h-96 overflow-y-auto">
                            <li v-for="item in lowStockItems" :key="item.id">
                                <Link :href="route('locations.items.show', [item.location_id, item.id])" class="flex items-center justify-between px-6 py-4 hover:bg-gray-50">
                                    <div>
                                        <div class="font-medium text-gray-900">{{ item.name }}</div>
                                        <div class="text-sm text-gray-500">{{ item.sku }} · {{ item.location_name }}</div>
                                    </div>
                                    <div class="text-right">
                                        <div class="text-lg font-semibold text-amber-fg">{{ item.quantity_on_hand }}</div>
                                        <div v-if="item.reorder_point !== null" class="text-xs text-gray-500">Reorder at {{ item.reorder_point }}</div>
                                        <div v-for="place in item.low_storage_locations" :key="place.id" class="text-xs text-gray-500">
                                            {{ place.path }}: {{ place.quantity }} left, restock at {{ place.restock_threshold }}
                                        </div>
                                    </div>
                                </Link>
                            </li>
                        </ul>
                    </div>
                </div>

                <!-- Recent Checkouts -->
                <div class="mt-8">
                    <div class="rounded-lg bg-surface shadow-sm ring-1 ring-gray-200">
                        <div class="border-b border-gray-200 px-6 py-4">
                            <h3 class="text-lg font-semibold text-gray-900">Recent Checkouts</h3>
                        </div>
                        <div v-if="recentCheckouts.length === 0" class="p-6 text-center text-gray-500">
                            No recent checkouts
                        </div>
                        <!-- Desktop Table View (hidden on mobile) -->
                        <div v-else class="hidden md:block overflow-x-auto">
                            <table class="min-w-full divide-y divide-gray-200">
                                <thead class="bg-gray-50">
                                    <tr>
                                        <th class="px-6 py-3 text-left text-xs font-medium uppercase tracking-wider text-gray-500">Item</th>
                                        <th class="px-6 py-3 text-left text-xs font-medium uppercase tracking-wider text-gray-500">User</th>
                                        <th class="px-6 py-3 text-left text-xs font-medium uppercase tracking-wider text-gray-500">Location</th>
                                        <th class="px-6 py-3 text-left text-xs font-medium uppercase tracking-wider text-gray-500">Checked Out</th>
                                        <th class="px-6 py-3 text-left text-xs font-medium uppercase tracking-wider text-gray-500">Status</th>
                                    </tr>
                                </thead>
                                <tbody class="divide-y divide-gray-200 bg-surface">
                                    <tr
                                        v-for="checkout in recentCheckouts"
                                        :key="checkout.id"
                                        class="cursor-pointer hover:bg-gray-50 active:bg-gray-100"
                                        @click="router.visit(route('locations.items.show', [checkout.location_id, checkout.item_id]))"
                                    >
                                        <td class="whitespace-nowrap px-6 py-4 text-sm font-medium text-gray-900">{{ checkout.item_name }}</td>
                                        <td class="whitespace-nowrap px-6 py-4 text-sm text-gray-500">{{ checkout.user_name }}</td>
                                        <td class="whitespace-nowrap px-6 py-4 text-sm text-gray-500">{{ checkout.location_name }}</td>
                                        <td class="whitespace-nowrap px-6 py-4 text-sm text-gray-500">{{ formatDateWithTime(checkout.checked_out_at) }}</td>
                                        <td class="whitespace-nowrap px-6 py-4">
                                            <span v-if="checkout.checked_in_at" class="inline-flex items-center rounded-full bg-green-100 px-2.5 py-0.5 text-xs font-medium text-green-800">
                                                Returned
                                            </span>
                                            <span v-else-if="checkout.is_overdue" class="inline-flex items-center rounded-full bg-red-100 px-2.5 py-0.5 text-xs font-medium text-red-800">
                                                Overdue
                                            </span>
                                            <span v-else class="inline-flex items-center rounded-full bg-blue-100 px-2.5 py-0.5 text-xs font-medium text-blue-800">
                                                Checked Out
                                            </span>
                                        </td>
                                    </tr>
                                </tbody>
                            </table>
                        </div>

                        <!-- Mobile Card View (visible only on mobile) -->
                        <div v-if="recentCheckouts.length > 0" class="md:hidden space-y-4 p-4">
                            <Link
                                v-for="checkout in recentCheckouts"
                                :key="checkout.id"
                                :href="route('locations.items.show', [checkout.location_id, checkout.item_id])"
                                class="block bg-surface border border-gray-200 rounded-lg p-4 hover:bg-gray-50 active:bg-gray-100"
                            >
                                <!-- Header with Item and Status -->
                                <div class="flex items-start justify-between mb-3">
                                    <div class="flex-1 min-w-0">
                                        <h3 class="text-sm font-semibold text-gray-900">
                                            {{ checkout.item_name }}
                                        </h3>
                                        <p class="text-xs text-gray-500 mt-1">
                                            {{ checkout.location_name }}
                                        </p>
                                    </div>
                                    <span v-if="checkout.checked_in_at" class="inline-flex items-center rounded-full bg-green-100 px-2.5 py-0.5 text-xs font-medium text-green-800 ml-2 flex-shrink-0">
                                        Returned
                                    </span>
                                    <span v-else-if="checkout.is_overdue" class="inline-flex items-center rounded-full bg-red-100 px-2.5 py-0.5 text-xs font-medium text-red-800 ml-2 flex-shrink-0">
                                        Overdue
                                    </span>
                                    <span v-else class="inline-flex items-center rounded-full bg-blue-100 px-2.5 py-0.5 text-xs font-medium text-blue-800 ml-2 flex-shrink-0">
                                        Checked Out
                                    </span>
                                </div>

                                <!-- Details Grid -->
                                <div class="grid grid-cols-2 gap-3 text-sm">
                                    <div>
                                        <span class="text-gray-500 text-xs">User</span>
                                        <p class="font-medium text-gray-900">{{ checkout.user_name }}</p>
                                    </div>
                                    <div class="text-right">
                                        <span class="text-gray-500 text-xs">Checked Out</span>
                                        <p class="font-medium text-gray-900">{{ formatDateWithTime(checkout.checked_out_at) }}</p>
                                    </div>
                                </div>
                            </Link>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    </AuthenticatedLayout>
</template>
