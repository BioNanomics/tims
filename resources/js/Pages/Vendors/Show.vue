<script setup lang="ts">
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import { Head, Link } from '@inertiajs/vue3';
import PrimaryButton from '@/Components/PrimaryButton.vue';

interface Location {
    id: number;
    name: string;
}

interface Item {
    id: number;
    name: string;
    price: number;
    quantity_on_hand: number;
    location: Location;
    pivot?: {
        item_number: string | null;
        product_link: string | null;
    };
}

interface Vendor {
    id: number;
    name: string;
    contact_name: string | null;
    email: string | null;
    phone: string | null;
    website: string | null;
    is_global: boolean;
    location: Location | null;
}

defineProps<{
    vendor: Vendor;
    items: Item[];
}>();
</script>

<template>
    <Head :title="vendor.name" />

    <AuthenticatedLayout>
        <template #header>
            <div class="flex items-center justify-between">
                <div class="flex items-center gap-4">
                    <Link :href="route('vendors.index')" class="text-gray-500 hover:text-gray-700">
                        <svg class="h-5 w-5" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M15 19l-7-7 7-7" />
                        </svg>
                    </Link>
                    <h2 class="text-xl font-semibold leading-tight text-gray-800">
                        {{ vendor.name }}
                        <span v-if="vendor.is_global" class="ml-2 text-sm font-normal text-gray-500">(Global)</span>
                        <span v-else class="ml-2 text-sm font-normal text-gray-500">({{ vendor.location?.name }})</span>
                    </h2>
                </div>
                <Link :href="route('vendors.edit', vendor.id)">
                    <PrimaryButton>Edit</PrimaryButton>
                </Link>
            </div>
        </template>

        <div class="py-12">
            <div class="mx-auto max-w-7xl sm:px-6 lg:px-8 space-y-6">
                <!-- Vendor Details -->
                <div class="overflow-hidden bg-white shadow-sm sm:rounded-lg">
                    <div class="p-6">
                        <h3 class="text-lg font-medium text-gray-900 mb-4">Vendor Details</h3>
                        <dl class="grid grid-cols-1 gap-4 sm:grid-cols-2">
                            <div v-if="vendor.contact_name">
                                <dt class="text-sm font-medium text-gray-500">Contact Name</dt>
                                <dd class="mt-1 text-sm text-gray-900">{{ vendor.contact_name }}</dd>
                            </div>
                            <div v-if="vendor.email">
                                <dt class="text-sm font-medium text-gray-500">Email</dt>
                                <dd class="mt-1 text-sm">
                                    <a :href="`mailto:${vendor.email}`" class="text-indigo-600 hover:text-indigo-900">{{ vendor.email }}</a>
                                </dd>
                            </div>
                            <div v-if="vendor.phone">
                                <dt class="text-sm font-medium text-gray-500">Phone</dt>
                                <dd class="mt-1 text-sm text-gray-900">{{ vendor.phone }}</dd>
                            </div>
                            <div v-if="vendor.website">
                                <dt class="text-sm font-medium text-gray-500">Website</dt>
                                <dd class="mt-1 text-sm">
                                    <a :href="vendor.website" target="_blank" class="text-indigo-600 hover:text-indigo-900">{{ vendor.website }}</a>
                                </dd>
                            </div>
                        </dl>
                    </div>
                </div>

                <!-- Items from this Vendor -->
                <div class="overflow-hidden bg-white shadow-sm sm:rounded-lg">
                    <div class="p-6">
                        <h3 class="text-lg font-medium text-gray-900 mb-4">
                            Items from {{ vendor.name }}
                            <span class="ml-2 text-sm font-normal text-gray-500">({{ items.length }} items)</span>
                        </h3>

                        <div v-if="items.length === 0" class="text-gray-500 text-sm">
                            No items found from this vendor.
                        </div>

                        <div v-else class="overflow-x-auto">
                            <table class="min-w-full divide-y divide-gray-200">
                                <thead class="bg-gray-50">
                                    <tr>
                                        <th class="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">Item</th>
                                        <th class="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">Item #</th>
                                        <th class="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">Location</th>
                                        <th class="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">Price</th>
                                        <th class="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">Qty</th>
                                    </tr>
                                </thead>
                                <tbody class="bg-white divide-y divide-gray-200">
                                    <tr v-for="item in items" :key="item.id">
                                        <td class="px-6 py-4 whitespace-nowrap text-sm font-medium text-gray-900">
                                            <Link :href="route('locations.items.show', [item.location.id, item.id])" class="text-indigo-600 hover:text-indigo-900">
                                                {{ item.name }}
                                            </Link>
                                        </td>
                                        <td class="px-6 py-4 whitespace-nowrap text-sm text-gray-500">{{ item.pivot?.item_number || '—' }}</td>
                                        <td class="px-6 py-4 whitespace-nowrap text-sm text-gray-500">
                                            <Link :href="route('locations.show', item.location.id)" class="text-indigo-600 hover:text-indigo-900">
                                                {{ item.location.name }}
                                            </Link>
                                        </td>
                                        <td class="px-6 py-4 whitespace-nowrap text-sm text-gray-500">${{ Number(item.price).toFixed(2) }}</td>
                                        <td class="px-6 py-4 whitespace-nowrap text-sm text-gray-500">{{ item.quantity_on_hand }}</td>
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

