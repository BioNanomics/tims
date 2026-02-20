<script setup lang="ts">
import { ref } from 'vue';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import { Head, Link, router } from '@inertiajs/vue3';
import BackButton from '@/Components/BackButton.vue';
import PrimaryButton from '@/Components/PrimaryButton.vue';
import SecondaryButton from '@/Components/SecondaryButton.vue';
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
    vendor_order_number: string | null;
    vendor: Vendor;
    status: string;
    order_date: string;
    tracking_number: string | null;
    expected_delivery_date: string | null;
    notes: string | null;
    confirmation_file_path: string | null;
    confirmation_file_url: string | null;
    ordered_by: string;
    created_at: string;
    is_subscribed: boolean;
    items: OrderItem[];
}

interface Can {
    managePurchaseOrders: boolean;
}

const props = defineProps<{
    location: Location;
    order: PurchaseOrder;
    can: Can;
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

const markAsOrdered = () => {
    if (confirm('Mark this purchase order as ordered?')) {
        router.patch(route('locations.purchase-orders.update-status', [props.location.id, props.order.id]), {
            status: 'ordered'
        });
    }
};

const cancelOrder = () => {
    if (confirm('Are you sure you want to cancel this purchase order?')) {
        router.post(route('locations.purchase-orders.cancel', [props.location.id, props.order.id]));
    }
};

const toggleSubscription = () => {
    if (props.order.is_subscribed) {
        router.delete(route('locations.purchase-orders.unsubscribe', [props.location.id, props.order.id]));
    } else {
        router.post(route('locations.purchase-orders.subscribe', [props.location.id, props.order.id]));
    }
};
</script>

<template>
    <AuthenticatedLayout>
        <Head :title="`Purchase Order ${order.order_number} - ${location.name}`" />

        <template #header>
            <div class="flex flex-col sm:flex-row sm:items-center sm:justify-between gap-3">
                <div class="flex items-center gap-4">
                    <BackButton :href="route('locations.purchase-orders.index', location.id)" aria-label="Back to purchase orders" />
                    <h2 class="text-xl font-semibold leading-tight text-gray-800">
                        Purchase Order {{ order.order_number }} - {{ location.name }}
                    </h2>
                </div>
                <!-- Desktop action buttons -->
                <div class="hidden sm:flex items-center gap-2">
                    <!-- Subscribe/Unsubscribe button (available to all users) -->
                    <SecondaryButton
                        @click="toggleSubscription"
                        class="min-h-[44px]"
                        :title="order.is_subscribed ? 'Unsubscribe from notifications' : 'Subscribe to receive notifications when items are received'"
                    >
                        <svg v-if="order.is_subscribed" class="w-5 h-5 mr-1.5" fill="currentColor" viewBox="0 0 20 20">
                            <path d="M10 2a6 6 0 00-6 6v3.586l-.707.707A1 1 0 004 14h12a1 1 0 00.707-1.707L16 11.586V8a6 6 0 00-6-6zM10 18a3 3 0 01-3-3h6a3 3 0 01-3 3z" />
                        </svg>
                        <svg v-else class="w-5 h-5 mr-1.5" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M15 17h5l-1.405-1.405A2.032 2.032 0 0118 14.158V11a6.002 6.002 0 00-4-5.659V5a2 2 0 10-4 0v.341C7.67 6.165 6 8.388 6 11v3.159c0 .538-.214 1.055-.595 1.436L4 17h5m6 0v1a3 3 0 11-6 0v-1m6 0H9" />
                        </svg>
                        {{ order.is_subscribed ? 'Unsubscribe' : 'Subscribe' }}
                    </SecondaryButton>

                    <!-- Management buttons (only for users with permission) -->
                    <template v-if="can.managePurchaseOrders">
                        <Link
                            v-if="order.status === 'draft' || order.status === 'ordered'"
                            :href="route('locations.purchase-orders.edit', [location.id, order.id])"
                        >
                            <SecondaryButton class="min-h-[44px]">
                                Edit Order
                            </SecondaryButton>
                        </Link>
                        <SecondaryButton
                            v-if="order.status === 'draft'"
                            @click="markAsOrdered"
                            class="min-h-[44px]"
                        >
                            Mark as Ordered
                        </SecondaryButton>
                        <Link
                            v-if="order.status !== 'received' && order.status !== 'cancelled'"
                            :href="route('locations.purchase-orders.receive', [location.id, order.id])"
                        >
                            <PrimaryButton class="min-h-[44px]">
                                Receive Items
                            </PrimaryButton>
                        </Link>
                        <Link
                            v-if="(order.status === 'partially_received' || order.status === 'received')"
                            :href="route('locations.purchase-orders.unreceive', [location.id, order.id])"
                        >
                            <SecondaryButton class="min-h-[44px]">
                                Un-receive Items
                            </SecondaryButton>
                        </Link>
                        <DangerButton
                            v-if="order.status !== 'received' && order.status !== 'cancelled'"
                            @click="cancelOrder"
                            class="min-h-[44px]"
                        >
                            Cancel Order
                        </DangerButton>
                    </template>
                </div>
                <!-- Mobile action buttons (stacked) -->
                <div class="flex sm:hidden flex-col gap-2">
                    <!-- Subscribe/Unsubscribe button (available to all users) -->
                    <SecondaryButton
                        @click="toggleSubscription"
                        class="w-full min-h-[44px]"
                        :title="order.is_subscribed ? 'Unsubscribe from notifications' : 'Subscribe to receive notifications when items are received'"
                    >
                        <svg v-if="order.is_subscribed" class="w-5 h-5 mr-1.5" fill="currentColor" viewBox="0 0 20 20">
                            <path d="M10 2a6 6 0 00-6 6v3.586l-.707.707A1 1 0 004 14h12a1 1 0 00.707-1.707L16 11.586V8a6 6 0 00-6-6zM10 18a3 3 0 01-3-3h6a3 3 0 01-3 3z" />
                        </svg>
                        <svg v-else class="w-5 h-5 mr-1.5" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M15 17h5l-1.405-1.405A2.032 2.032 0 0118 14.158V11a6.002 6.002 0 00-4-5.659V5a2 2 0 10-4 0v.341C7.67 6.165 6 8.388 6 11v3.159c0 .538-.214 1.055-.595 1.436L4 17h5m6 0v1a3 3 0 11-6 0v-1m6 0H9" />
                        </svg>
                        {{ order.is_subscribed ? 'Unsubscribe' : 'Subscribe' }}
                    </SecondaryButton>

                    <!-- Management buttons (only for users with permission) -->
                    <template v-if="can.managePurchaseOrders">
                        <Link
                            v-if="order.status === 'draft' || order.status === 'ordered'"
                            :href="route('locations.purchase-orders.edit', [location.id, order.id])"
                        >
                            <SecondaryButton class="w-full min-h-[44px]">
                                Edit Order
                            </SecondaryButton>
                        </Link>
                        <SecondaryButton
                            v-if="order.status === 'draft'"
                            @click="markAsOrdered"
                            class="w-full min-h-[44px]"
                        >
                            Mark as Ordered
                        </SecondaryButton>
                        <Link
                            v-if="order.status !== 'received' && order.status !== 'cancelled'"
                            :href="route('locations.purchase-orders.receive', [location.id, order.id])"
                        >
                            <PrimaryButton class="w-full min-h-[44px]">
                                Receive Items
                            </PrimaryButton>
                        </Link>
                        <Link
                            v-if="(order.status === 'partially_received' || order.status === 'received')"
                            :href="route('locations.purchase-orders.unreceive', [location.id, order.id])"
                        >
                            <SecondaryButton class="w-full min-h-[44px]">
                                Un-receive Items
                            </SecondaryButton>
                        </Link>
                        <DangerButton
                            v-if="order.status !== 'received' && order.status !== 'cancelled'"
                            @click="cancelOrder"
                            class="w-full min-h-[44px]"
                        >
                            Cancel Order
                        </DangerButton>
                    </template>
                </div>
            </div>
        </template>

        <div class="py-12">
            <div class="mx-auto max-w-7xl sm:px-6 lg:px-8">
                <div class="overflow-hidden bg-white shadow-sm sm:rounded-lg">
                    <div class="p-4 md:p-6">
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
                                        class="mt-1 inline-flex items-center rounded-full px-2.5 py-0.5 text-xs font-medium"
                                    >
                                        {{ getStatusLabel(order.status) }}
                                    </span>
                                </div>
                                <div v-if="order.vendor_order_number">
                                    <h3 class="text-sm font-medium text-gray-500">Vendor Order Number</h3>
                                    <p class="mt-1">{{ order.vendor_order_number }}</p>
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
                                    <p class="mt-1">
                                        <a
                                            :href="`https://www.google.com/search?q=${encodeURIComponent(order.tracking_number)}`"
                                            target="_blank"
                                            rel="noopener noreferrer"
                                            class="text-indigo-600 hover:text-indigo-900 underline"
                                        >
                                            {{ order.tracking_number }}
                                        </a>
                                    </p>
                                </div>
                                <div v-if="order.expected_delivery_date">
                                    <h3 class="text-sm font-medium text-gray-500">Expected Delivery</h3>
                                    <p class="mt-1">{{ order.expected_delivery_date }}</p>
                                </div>
                                <div>
                                    <h3 class="text-sm font-medium text-gray-500">Ordered By</h3>
                                    <p class="mt-1">{{ order.ordered_by }}</p>
                                </div>
                                <div v-if="order.confirmation_file_url">
                                    <h3 class="text-sm font-medium text-gray-500">Order Confirmation/Receipt</h3>
                                    <a
                                        :href="order.confirmation_file_url"
                                        target="_blank"
                                        class="mt-1 inline-flex items-center text-indigo-600 hover:text-indigo-900"
                                    >
                                        <svg class="w-5 h-5 mr-1" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 10v6m0 0l-3-3m3 3l3-3m2 8H7a2 2 0 01-2-2V5a2 2 0 012-2h5.586a1 1 0 01.707.293l5.414 5.414a1 1 0 01.293.707V19a2 2 0 01-2 2z" />
                                        </svg>
                                        View Receipt
                                    </a>
                                </div>
                            </div>
                            <div v-if="order.notes" class="mt-4">
                                <h3 class="text-sm font-medium text-gray-500">Notes</h3>
                                <p class="mt-1">{{ order.notes }}</p>
                            </div>
                        </div>

                        <!-- Order Items -->
                        <div>
                            <h3 class="text-lg font-medium mb-4">Order Items</h3>

                            <!-- Desktop Table View (hidden on mobile) -->
                            <div class="hidden md:block overflow-x-auto">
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

                            <!-- Mobile Card View (visible only on mobile) -->
                            <div class="md:hidden space-y-4">
                                <div
                                    v-for="item in order.items"
                                    :key="item.id"
                                    class="bg-white border border-gray-200 rounded-lg p-4"
                                >
                                    <div class="space-y-3">
                                        <!-- Item Name -->
                                        <div>
                                            <h4 class="font-medium text-gray-900">{{ item.item_name }}</h4>
                                        </div>

                                        <!-- Quantities Grid -->
                                        <div class="grid grid-cols-3 gap-3">
                                            <div>
                                                <p class="text-xs text-gray-500">Ordered</p>
                                                <p class="text-sm font-medium">{{ item.quantity_ordered }}</p>
                                            </div>
                                            <div>
                                                <p class="text-xs text-gray-500">Received</p>
                                                <p class="text-sm font-medium">{{ item.quantity_received }}</p>
                                            </div>
                                            <div>
                                                <p class="text-xs text-gray-500">Remaining</p>
                                                <p class="text-sm font-medium" :class="item.remaining_quantity > 0 ? 'text-yellow-600' : 'text-green-600'">
                                                    {{ item.remaining_quantity }}
                                                </p>
                                            </div>
                                        </div>

                                        <!-- Unit Cost -->
                                        <div v-if="item.unit_cost">
                                            <p class="text-xs text-gray-500">Unit Cost</p>
                                            <p class="text-sm font-medium">${{ item.unit_cost }}</p>
                                        </div>

                                        <!-- Notes -->
                                        <div v-if="item.notes">
                                            <p class="text-xs text-gray-500">Notes</p>
                                            <p class="text-sm">{{ item.notes }}</p>
                                        </div>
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

