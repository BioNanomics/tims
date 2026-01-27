<script setup lang="ts">
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import { Head, Link, router } from '@inertiajs/vue3';
import PrimaryButton from '@/Components/PrimaryButton.vue';
import DangerButton from '@/Components/DangerButton.vue';

interface Location {
    id: number;
    name: string;
}

interface Vendor {
    id: number;
    name: string;
}

interface OrderItem {
    id: number;
    item_id: number | null;
    item_name: string;
    quantity_ordered: number;
    quantity_received: number;
    remaining_quantity: number;
    unit_cost: number | null;
    notes: string | null;
}

interface PurchaseOrder {
    id: number;
    order_number: string;
    vendor: Vendor;
    status: string;
    order_date: string;
    tracking_number: string | null;
    expected_delivery_date: string | null;
    notes: string | null;
    ordered_by: string;
    created_at: string;
    items: OrderItem[];
}

const props = defineProps<{
    location: Location;
    order: PurchaseOrder;
}>();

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

const cancelOrder = () => {
    if (confirm('Are you sure you want to cancel this purchase order?')) {
        router.post(route('locations.purchase-orders.cancel', [props.location.id, props.order.id]));
    }
};
</script>

<template>
    <AuthenticatedLayout>
        <Head :title="`Purchase Order ${order.order_number} - ${location.name}`" />

        <template #header>
            <h2 class="text-xl font-semibold leading-tight text-gray-800">
                Purchase Order {{ order.order_number }} - {{ location.name }}
            </h2>
        </template>

        <div class="py-12">
            <div class="mx-auto max-w-7xl sm:px-6 lg:px-8">
                <div class="overflow-hidden bg-white shadow-sm sm:rounded-lg">
                    <div class="p-6">
                        <!-- Order Details -->
                        <div class="mb-6">
                            <div class="grid grid-cols-1 md:grid-cols-2 gap-4">
                                <div>
                                    <h3 class="text-sm font-medium text-gray-500">Order Number</h3>
                                    <p class="mt-1 text-lg">{{ order.order_number }}</p>
                                </div>
                                <div>
                                    <h3 class="text-sm font-medium text-gray-500">Status</h3>
                                    <span
                                        :class="getStatusBadgeClass(order.status)"
                                        class="mt-1 inline-block px-3 py-1 text-sm font-semibold rounded-full"
                                    >
                                        {{ getStatusLabel(order.status) }}
                                    </span>
                                </div>
                                <div>
                                    <h3 class="text-sm font-medium text-gray-500">Vendor</h3>
                                    <p class="mt-1">{{ order.vendor.name }}</p>
                                </div>
                                <div>
                                    <h3 class="text-sm font-medium text-gray-500">Order Date</h3>
                                    <p class="mt-1">{{ order.order_date }}</p>
                                </div>
                                <div v-if="order.tracking_number">
                                    <h3 class="text-sm font-medium text-gray-500">Tracking Number</h3>
                                    <p class="mt-1">{{ order.tracking_number }}</p>
                                </div>
                                <div v-if="order.expected_delivery_date">
                                    <h3 class="text-sm font-medium text-gray-500">Expected Delivery</h3>
                                    <p class="mt-1">{{ order.expected_delivery_date }}</p>
                                </div>
                                <div>
                                    <h3 class="text-sm font-medium text-gray-500">Ordered By</h3>
                                    <p class="mt-1">{{ order.ordered_by }}</p>
                                </div>
                            </div>
                            <div v-if="order.notes" class="mt-4">
                                <h3 class="text-sm font-medium text-gray-500">Notes</h3>
                                <p class="mt-1">{{ order.notes }}</p>
                            </div>
                        </div>

                        <!-- Actions -->
                        <div class="mb-6 flex gap-3">
                            <Link
                                v-if="order.status !== 'received' && order.status !== 'cancelled'"
                                :href="route('locations.purchase-orders.receive', [location.id, order.id])"
                            >
                                <PrimaryButton>
                                    Receive Items
                                </PrimaryButton>
                            </Link>
                            <DangerButton
                                v-if="order.status !== 'received' && order.status !== 'cancelled'"
                                @click="cancelOrder"
                            >
                                Cancel Order
                            </DangerButton>
                        </div>

                        <!-- Order Items -->
                        <div>
                            <h3 class="text-lg font-medium mb-4">Order Items</h3>
                            <div class="overflow-x-auto">
                                <table class="min-w-full divide-y divide-gray-200">
                                    <thead class="bg-gray-50">
                                        <tr>
                                            <th class="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase">
                                                Item Name
                                            </th>
                                            <th class="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase">
                                                Quantity Ordered
                                            </th>
                                            <th class="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase">
                                                Quantity Received
                                            </th>
                                            <th class="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase">
                                                Remaining
                                            </th>
                                            <th class="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase">
                                                Unit Cost
                                            </th>
                                            <th class="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase">
                                                Notes
                                            </th>
                                        </tr>
                                    </thead>
                                    <tbody class="bg-white divide-y divide-gray-200">
                                        <tr v-for="item in order.items" :key="item.id">
                                            <td class="px-6 py-4 whitespace-nowrap">
                                                {{ item.item_name }}
                                            </td>
                                            <td class="px-6 py-4 whitespace-nowrap">
                                                {{ item.quantity_ordered }}
                                            </td>
                                            <td class="px-6 py-4 whitespace-nowrap">
                                                {{ item.quantity_received }}
                                            </td>
                                            <td class="px-6 py-4 whitespace-nowrap">
                                                <span :class="item.remaining_quantity > 0 ? 'text-yellow-600' : 'text-green-600'">
                                                    {{ item.remaining_quantity }}
                                                </span>
                                            </td>
                                            <td class="px-6 py-4 whitespace-nowrap">
                                                {{ item.unit_cost ? `$${item.unit_cost}` : '-' }}
                                            </td>
                                            <td class="px-6 py-4">
                                                {{ item.notes || '-' }}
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

