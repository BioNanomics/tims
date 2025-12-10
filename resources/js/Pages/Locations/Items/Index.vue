<script setup lang="ts">
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import { Head, Link, router } from '@inertiajs/vue3';
import PrimaryButton from '@/Components/PrimaryButton.vue';
import { ref, watch } from 'vue';

interface Item {
    id: number;
    name: string;
    item_number: string;
    quantity_on_hand: number;
    restock_threshold: number;
    price: number;
    consumable: boolean;
}

interface Location {
    id: number;
    name: string;
}

interface PaginatedItems {
    data: Item[];
    links: any[];
    current_page: number;
    last_page: number;
}

const props = defineProps<{
    location: Location;
    items: PaginatedItems;
    filters: {
        search?: string;
        category_id?: number;
        vendor_id?: number;
        consumable?: boolean;
        low_stock?: boolean;
    };
    canManageInventory: boolean;
}>();

const search = ref(props.filters.search || '');
const lowStockOnly = ref(props.filters.low_stock || false);

watch([search, lowStockOnly], () => {
    router.get(route('locations.items.index', props.location.id), {
        search: search.value,
        low_stock: lowStockOnly.value,
    }, {
        preserveState: true,
        replace: true,
    });
}, { debounce: 300 });
</script>

<template>
    <Head :title="`Items - ${location.name}`" />

    <AuthenticatedLayout>
        <template #header>
            <div class="flex items-center justify-between">
                <div class="flex items-center gap-4">
                    <Link :href="route('locations.show', location.id)" class="text-gray-500 hover:text-gray-700">
                        <svg class="h-5 w-5" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M15 19l-7-7 7-7" />
                        </svg>
                    </Link>
                    <h2 class="text-xl font-semibold leading-tight text-gray-800">
                        Items - {{ location.name }}
                    </h2>
                </div>
                <Link v-if="canManageInventory" :href="route('locations.items.create', location.id)">
                    <PrimaryButton>Create Item</PrimaryButton>
                </Link>
            </div>
        </template>

        <div class="py-12">
            <div class="mx-auto max-w-7xl sm:px-6 lg:px-8">
                <div class="mb-6 flex gap-4">
                    <input
                        v-model="search"
                        type="text"
                        placeholder="Search items..."
                        class="flex-1 rounded-md border-gray-300 shadow-sm focus:border-indigo-500 focus:ring-indigo-500"
                    />
                    <label class="flex items-center gap-2">
                        <input v-model="lowStockOnly" type="checkbox" class="rounded border-gray-300 text-indigo-600 shadow-sm focus:ring-indigo-500" />
                        <span class="text-sm text-gray-700">Low Stock Only</span>
                    </label>
                </div>

                <div class="overflow-hidden bg-white shadow-sm sm:rounded-lg">
                    <div class="p-6">
                        <div v-if="items.data.length === 0" class="text-center py-12">
                            <svg class="mx-auto h-12 w-12 text-gray-400" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M20 7l-8-4-8 4m16 0l-8 4m8-4v10l-8 4m0-10L4 7m8 4v10M4 7v10l8 4" />
                            </svg>
                            <h3 class="mt-2 text-sm font-medium text-gray-900">No items</h3>
                            <p class="mt-1 text-sm text-gray-500">
                                {{ canManageInventory ? 'Get started by creating a new item.' : 'No items have been added to this location yet.' }}
                            </p>
                            <div v-if="canManageInventory" class="mt-6">
                                <Link :href="route('locations.items.create', location.id)">
                                    <PrimaryButton>Create Item</PrimaryButton>
                                </Link>
                            </div>
                        </div>

                        <div v-else>
                            <div class="overflow-x-auto">
                                <table class="min-w-full divide-y divide-gray-200">
                                    <thead class="bg-gray-50">
                                        <tr>
                                            <th class="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">Item</th>
                                            <th class="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">Item #</th>
                                            <th class="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">Quantity</th>
                                            <th class="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">Price</th>
                                            <th class="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">Type</th>
                                            <th class="px-6 py-3 text-right text-xs font-medium text-gray-500 uppercase tracking-wider">Actions</th>
                                        </tr>
                                    </thead>
                                    <tbody class="bg-white divide-y divide-gray-200">
                                        <tr v-for="item in items.data" :key="item.id">
                                            <td class="px-6 py-4 whitespace-nowrap">
                                                <Link :href="route('locations.items.show', [location.id, item.id])" class="text-sm font-medium text-indigo-600 hover:text-indigo-900">
                                                    {{ item.name }}
                                                </Link>
                                            </td>
                                            <td class="px-6 py-4 whitespace-nowrap text-sm text-gray-500">{{ item.item_number }}</td>
                                            <td class="px-6 py-4 whitespace-nowrap">
                                                <span :class="['text-sm', item.quantity_on_hand <= item.restock_threshold ? 'text-red-600 font-semibold' : 'text-gray-900']">
                                                    {{ item.quantity_on_hand }}
                                                </span>
                                            </td>
                                            <td class="px-6 py-4 whitespace-nowrap text-sm text-gray-900">${{ Number(item.price).toFixed(2) }}</td>
                                            <td class="px-6 py-4 whitespace-nowrap text-sm text-gray-500">{{ item.consumable ? 'Consumable' : 'Durable' }}</td>
                                            <td class="px-6 py-4 whitespace-nowrap text-right text-sm font-medium">
                                                <Link :href="route('locations.items.edit', [location.id, item.id])" class="text-indigo-600 hover:text-indigo-900">
                                                    Edit
                                                </Link>
                                            </td>
                                        </tr>
                                    </tbody>
                                </table>
                            </div>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    </AuthenticatedLayout>
</template>

