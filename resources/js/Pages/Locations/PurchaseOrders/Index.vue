<script setup lang="ts">
import { ref } from 'vue';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import { Head, Link, router } from '@inertiajs/vue3';
import PrimaryButton from '@/Components/PrimaryButton.vue';
import TextInput from '@/Components/TextInput.vue';
import InputLabel from '@/Components/InputLabel.vue';

interface Location {
    id: number;
    name: string;
}

interface Vendor {
    id: number;
    name: string;
}

interface PurchaseOrder {
    id: number;
    order_number: string;
    vendor: Vendor;
    status: string;
    order_date: string;
    tracking_number: string | null;
    total_items: number;
    ordered_by: string;
    created_at: string;
}

interface PaginatedOrders {
    data: PurchaseOrder[];
    links: any[];
    current_page: number;
    last_page: number;
}

const props = defineProps<{
    location: Location;
    orders: PaginatedOrders;
    filters: {
        status?: string;
        search?: string;
    };
}>();

const searchQuery = ref(props.filters.search || '');
const statusFilter = ref(props.filters.status || '');

const applyFilters = () => {
    router.get(route('locations.purchase-orders.index', props.location.id), {
        status: statusFilter.value,
        search: searchQuery.value,
    }, {
        preserveState: true,
        preserveScroll: true,
    });
};

const getStatusBadgeClass = (status: string) => {
    const classes = {
        'draft': 'bg-gray-100 text-gray-800',
        'ordered': 'bg-blue-100 text-blue-800',
        'partially_received': 'bg-yellow-100 text-yellow-800',
        'received': 'bg-green-100 text-green-800',
        'cancelled': 'bg-red-100 text-red-800',
    };
    return classes[status as keyof typeof classes] || 'bg-gray-100 text-gray-800';
};

const getStatusLabel = (status: string) => {
    const labels = {
        'draft': 'Draft',
        'ordered': 'Ordered',
        'partially_received': 'Partially Received',
        'received': 'Received',
        'cancelled': 'Cancelled',
    };
    return labels[status as keyof typeof labels] || status;
};
</script>

<template>
    <AuthenticatedLayout>
        <Head :title="`Purchase Orders - ${location.name}`" />

        <template #header>
            <h2 class="text-xl font-semibold leading-tight text-gray-800">
                Purchase Orders - {{ location.name }}
            </h2>
        </template>

        <div class="py-12">
            <div class="mx-auto max-w-7xl sm:px-6 lg:px-8">
                <div class="overflow-hidden bg-white shadow-sm sm:rounded-lg">
                    <div class="p-6">
                        <!-- Actions and Filters -->
                        <div class="mb-6 flex flex-col sm:flex-row justify-between items-start sm:items-center gap-4">
                            <Link :href="route('locations.purchase-orders.create', location.id)">
                                <PrimaryButton>
                                    Create Purchase Order
                                </PrimaryButton>
                            </Link>

                            <div class="flex gap-4 w-full sm:w-auto">
                                <div>
                                    <InputLabel for="status" value="Status" class="sr-only" />
                                    <select
                                        id="status"
                                        v-model="statusFilter"
                                        @change="applyFilters"
                                        class="rounded-md border-gray-300 shadow-sm focus:border-indigo-500 focus:ring-indigo-500"
                                    >
                                        <option value="">All Statuses</option>
                                        <option value="draft">Draft</option>
                                        <option value="ordered">Ordered</option>
                                        <option value="partially_received">Partially Received</option>
                                        <option value="received">Received</option>
                                        <option value="cancelled">Cancelled</option>
                                    </select>
                                </div>

                                <div>
                                    <InputLabel for="search" value="Search" class="sr-only" />
                                    <TextInput
                                        id="search"
                                        v-model="searchQuery"
                                        @keyup.enter="applyFilters"
                                        type="text"
                                        placeholder="Search orders..."
                                        class="w-full sm:w-64"
                                    />
                                </div>
                            </div>
                        </div>

                        <!-- Orders Table -->
                        <div v-if="orders.data.length > 0" class="overflow-x-auto">
                            <table class="min-w-full divide-y divide-gray-200">
                                <thead class="bg-gray-50">
                                    <tr>
                                        <th class="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase">
                                            Order Number
                                        </th>
                                        <th class="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase">
                                            Vendor
                                        </th>
                                        <th class="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase">
                                            Status
                                        </th>
                                        <th class="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase">
                                            Order Date
                                        </th>
                                        <th class="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase">
                                            Tracking
                                        </th>
                                        <th class="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase">
                                            Items
                                        </th>
                                        <th class="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase">
                                            Actions
                                        </th>
                                    </tr>
                                </thead>
                                <tbody class="bg-white divide-y divide-gray-200">
                                    <tr v-for="order in orders.data" :key="order.id">
                                        <td class="px-6 py-4 whitespace-nowrap">
                                            <Link
                                                :href="route('locations.purchase-orders.show', [location.id, order.id])"
                                                class="text-indigo-600 hover:text-indigo-900"
                                            >
                                                {{ order.order_number }}
                                            </Link>
                                        </td>
                                        <td class="px-6 py-4 whitespace-nowrap">
                                            {{ order.vendor.name }}
                                        </td>
                                        <td class="px-6 py-4 whitespace-nowrap">
                                            <span
                                                :class="getStatusBadgeClass(order.status)"
                                                class="px-2 py-1 text-xs font-semibold rounded-full"
                                            >
                                                {{ getStatusLabel(order.status) }}
                                            </span>
                                        </td>
                                        <td class="px-6 py-4 whitespace-nowrap">
                                            {{ order.order_date }}
                                        </td>
                                        <td class="px-6 py-4 whitespace-nowrap">
                                            {{ order.tracking_number || '-' }}
                                        </td>
                                        <td class="px-6 py-4 whitespace-nowrap">
                                            {{ order.total_items }}
                                        </td>
                                        <td class="px-6 py-4 whitespace-nowrap text-sm">
                                            <Link
                                                :href="route('locations.purchase-orders.show', [location.id, order.id])"
                                                class="text-indigo-600 hover:text-indigo-900 mr-3"
                                            >
                                                View
                                            </Link>
                                            <Link
                                                v-if="order.status !== 'received' && order.status !== 'cancelled'"
                                                :href="route('locations.purchase-orders.receive', [location.id, order.id])"
                                                class="text-green-600 hover:text-green-900"
                                            >
                                                Receive
                                            </Link>
                                        </td>
                                    </tr>
                                </tbody>
                            </table>
                        </div>

                        <div v-else class="text-center py-12 text-gray-500">
                            No purchase orders found. Click "Create Purchase Order" to get started.
                        </div>
                    </div>
                </div>
            </div>
        </div>
    </AuthenticatedLayout>
</template>

