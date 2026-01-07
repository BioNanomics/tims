<script setup lang="ts">
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import { Head, Link, router } from '@inertiajs/vue3';
import BackButton from '@/Components/BackButton.vue';

interface Item {
    id: number;
    name: string;
    item_number: string;
}

interface User {
    id: number;
    name: string;
}

interface Checkout {
    id: number;
    item: Item;
    user: User;
    quantity: number;
    checked_out_at: string;
    expected_return_at: string | null;
    notes: string | null;
    can_checkin: boolean;
    is_overdue: boolean;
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
}>();

const checkin = (itemId: number, checkoutId: number) => {
    if (confirm('Check in this item?')) {
        router.post(route('locations.items.checkin', [props.location.id, itemId, checkoutId]));
    }
};

const formatDate = (date: string) => {
    return new Date(date).toLocaleDateString();
};

const toggleFilter = (overdueOnly: boolean) => {
    router.get(route('locations.checkouts.index', props.location.id),
        { overdue_only: overdueOnly ? 1 : undefined },
        { preserveState: true }
    );
};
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
                                ? 'bg-indigo-600 text-white'
                                : 'bg-white text-gray-700 hover:bg-gray-50'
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
                                : 'bg-white text-gray-700 hover:bg-gray-50'
                        ]"
                    >
                        Overdue Only
                        <span
                            v-if="overdueCount > 0"
                            :class="[
                                'inline-flex items-center justify-center px-2 py-0.5 text-xs font-bold rounded-full',
                                overdueOnly ? 'bg-white text-red-600' : 'bg-red-100 text-red-800'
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
                <div class="overflow-hidden bg-white shadow-sm sm:rounded-lg">
                    <div class="p-6">
                        <div v-if="checkouts.data.length === 0" class="text-center py-12">
                            <p class="text-gray-600">
                                {{ overdueOnly ? 'No overdue checkouts.' : 'No active checkouts.' }}
                            </p>
                        </div>

                        <div v-else>
                            <!-- Desktop Table View (hidden on mobile) -->
                            <div class="hidden md:block overflow-x-auto">
                                <table class="min-w-full divide-y divide-gray-200">
                                    <thead class="bg-gray-50">
                                        <tr>
                                            <th class="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">Item</th>
                                            <th class="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">User</th>
                                            <th class="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">Quantity</th>
                                            <th class="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">Checked Out</th>
                                            <th class="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">Expected Return</th>
                                            <th class="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">Actions</th>
                                        </tr>
                                    </thead>
                                    <tbody class="bg-white divide-y divide-gray-200">
                                        <tr v-for="checkout in checkouts.data" :key="checkout.id">
                                            <td class="px-6 py-4 whitespace-nowrap">
                                                <Link :href="route('locations.items.show', [location.id, checkout.item.id])" class="text-indigo-600 hover:text-indigo-900">
                                                    {{ checkout.item.name }}
                                                </Link>
                                                <div class="text-sm text-gray-500">{{ checkout.item.item_number }}</div>
                                            </td>
                                            <td class="px-6 py-4 whitespace-nowrap text-sm text-gray-900">
                                                {{ checkout.user.name }}
                                            </td>
                                            <td class="px-6 py-4 whitespace-nowrap text-sm text-gray-900">
                                                {{ checkout.quantity }}
                                            </td>
                                            <td class="px-6 py-4 whitespace-nowrap text-sm text-gray-900">
                                                {{ formatDate(checkout.checked_out_at) }}
                                            </td>
                                            <td class="px-6 py-4 whitespace-nowrap text-sm">
                                                <span v-if="checkout.expected_return_at" :class="checkout.is_overdue ? 'text-red-600 font-medium' : 'text-gray-900'">
                                                    {{ formatDate(checkout.expected_return_at) }}
                                                    <span v-if="checkout.is_overdue" class="ml-2 inline-flex items-center rounded-full bg-red-100 px-2 py-0.5 text-xs font-medium text-red-800">
                                                        Overdue
                                                    </span>
                                                </span>
                                                <span v-else class="text-gray-400">-</span>
                                            </td>
                                            <td class="px-6 py-4 whitespace-nowrap text-sm">
                                                <button
                                                    v-if="checkout.can_checkin"
                                                    @click="checkin(checkout.item.id, checkout.id)"
                                                    class="text-indigo-600 hover:text-indigo-900"
                                                >
                                                    Check In
                                                </button>
                                                <span v-else class="text-gray-400 text-sm">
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
                                    v-for="checkout in checkouts.data"
                                    :key="checkout.id"
                                    class="bg-white border border-gray-200 rounded-lg p-4"
                                >
                                    <!-- Header with Item Name -->
                                    <div class="mb-3">
                                        <Link :href="route('locations.items.show', [location.id, checkout.item.id])" class="text-sm font-semibold text-indigo-600 hover:text-indigo-900">
                                            {{ checkout.item.name }}
                                        </Link>
                                        <p v-if="checkout.item.item_number" class="text-xs text-gray-500 mt-1">
                                            {{ checkout.item.item_number }}
                                        </p>
                                    </div>

                                    <!-- Details Grid -->
                                    <div class="grid grid-cols-2 gap-3 text-sm mb-4">
                                        <div>
                                            <span class="text-gray-500 text-xs">User</span>
                                            <p class="font-medium text-gray-900">{{ checkout.user.name }}</p>
                                        </div>
                                        <div>
                                            <span class="text-gray-500 text-xs">Quantity</span>
                                            <p class="font-medium text-gray-900">{{ checkout.quantity }}</p>
                                        </div>
                                        <div>
                                            <span class="text-gray-500 text-xs">Checked Out</span>
                                            <p class="font-medium text-gray-900">{{ formatDate(checkout.checked_out_at) }}</p>
                                        </div>
                                        <div>
                                            <span class="text-gray-500 text-xs">Expected Return</span>
                                            <p v-if="checkout.expected_return_at" :class="['font-medium', checkout.is_overdue ? 'text-red-600' : 'text-gray-900']">
                                                {{ formatDate(checkout.expected_return_at) }}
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
                                    <button
                                        v-if="checkout.can_checkin"
                                        @click="checkin(checkout.item.id, checkout.id)"
                                        class="w-full min-h-[44px] px-4 py-2 bg-indigo-600 text-white rounded-md hover:bg-indigo-700 active:bg-indigo-800 font-medium"
                                    >
                                        Check In
                                    </button>
                                    <div v-else class="w-full min-h-[44px] px-4 py-2 bg-gray-100 text-gray-500 rounded-md font-medium flex items-center justify-center">
                                        No permission to check in
                                    </div>
                                </div>
                            </div>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    </AuthenticatedLayout>
</template>
