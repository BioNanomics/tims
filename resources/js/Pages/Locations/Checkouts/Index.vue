<script setup lang="ts">
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import { Head, Link, router } from '@inertiajs/vue3';
import PrimaryButton from '@/Components/PrimaryButton.vue';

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
}>();

const checkin = (itemId: number, checkoutId: number) => {
    if (confirm('Check in this item?')) {
        router.post(route('locations.items.checkin', [props.location.id, itemId, checkoutId]));
    }
};

const formatDate = (date: string) => {
    return new Date(date).toLocaleDateString();
};

const isOverdue = (expectedReturn: string | null) => {
    if (!expectedReturn) return false;
    return new Date(expectedReturn) < new Date();
};
</script>

<template>
    <Head :title="`Active Checkouts - ${location.name}`" />
    <AuthenticatedLayout>
        <template #header>
            <div class="flex items-center justify-between">
                <div class="flex items-center gap-4">
                    <Link :href="route('locations.show', location.id)">
                        <svg class="h-6 w-6 text-gray-600" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M15 19l-7-7 7-7" />
                        </svg>
                    </Link>
                    <h2 class="text-xl font-semibold leading-tight text-gray-800">Active Checkouts</h2>
                </div>
                <Link :href="route('locations.checkouts.overdue', location.id)">
                    <PrimaryButton>View Overdue</PrimaryButton>
                </Link>
            </div>
        </template>
        <div class="py-12">
            <div class="mx-auto max-w-7xl sm:px-6 lg:px-8">
                <div class="overflow-hidden bg-white shadow-sm sm:rounded-lg">
                    <div class="p-6">
                        <div v-if="checkouts.data.length === 0" class="text-center py-12">
                            <p class="text-gray-600">No active checkouts.</p>
                        </div>
                        <div v-else class="overflow-x-auto">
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
                                            <span v-if="checkout.expected_return_at" :class="isOverdue(checkout.expected_return_at) ? 'text-red-600 font-medium' : 'text-gray-900'">
                                                {{ formatDate(checkout.expected_return_at) }}
                                            </span>
                                            <span v-else class="text-gray-400">-</span>
                                        </td>
                                        <td class="px-6 py-4 whitespace-nowrap text-sm">
                                            <button
                                                @click="checkin(checkout.item.id, checkout.id)"
                                                class="text-indigo-600 hover:text-indigo-900"
                                            >
                                                Check In
                                            </button>
                                        </td>
                                    </tr>
                                </tbody>
                            </table>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    </AuthenticatedLayout>
</template>
