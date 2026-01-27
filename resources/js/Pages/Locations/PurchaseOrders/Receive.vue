<script setup lang="ts">
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import { Head, useForm } from '@inertiajs/vue3';
import PrimaryButton from '@/Components/PrimaryButton.vue';
import SecondaryButton from '@/Components/SecondaryButton.vue';
import InputLabel from '@/Components/InputLabel.vue';
import TextInput from '@/Components/TextInput.vue';
import InputError from '@/Components/InputError.vue';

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
    quantity_to_receive: number;
}

interface PurchaseOrder {
    id: number;
    order_number: string;
    vendor: Vendor;
    order_date: string;
    tracking_number: string | null;
    items: OrderItem[];
}

const props = defineProps<{
    location: Location;
    order: PurchaseOrder;
}>();

const form = useForm({
    items: props.order.items.map(item => ({
        id: item.id,
        quantity_to_receive: item.quantity_to_receive,
    })),
});

const submit = () => {
    form.post(route('locations.purchase-orders.process-receive', [props.location.id, props.order.id]));
};
</script>

<template>
    <AuthenticatedLayout>
        <Head :title="`Receive Order ${order.order_number} - ${location.name}`" />

        <template #header>
            <h2 class="text-xl font-semibold leading-tight text-gray-800">
                Receive Order {{ order.order_number }} - {{ location.name }}
            </h2>
        </template>

        <div class="py-12">
            <div class="mx-auto max-w-7xl sm:px-6 lg:px-8">
                <div class="overflow-hidden bg-white shadow-sm sm:rounded-lg">
                    <div class="p-6">
                        <!-- Order Info -->
                        <div class="mb-6 grid grid-cols-1 md:grid-cols-3 gap-4">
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
                        </div>

                        <!-- Receive Form -->
                        <form @submit.prevent="submit">
                            <div class="overflow-x-auto">
                                <table class="min-w-full divide-y divide-gray-200">
                                    <thead class="bg-gray-50">
                                        <tr>
                                            <th class="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase">
                                                Item Name
                                            </th>
                                            <th class="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase">
                                                Ordered
                                            </th>
                                            <th class="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase">
                                                Previously Received
                                            </th>
                                            <th class="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase">
                                                Remaining
                                            </th>
                                            <th class="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase">
                                                Quantity to Receive
                                            </th>
                                            <th class="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase">
                                                Unit Cost
                                            </th>
                                        </tr>
                                    </thead>
                                    <tbody class="bg-white divide-y divide-gray-200">
                                        <tr v-for="(item, index) in order.items" :key="item.id">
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
                                                {{ item.remaining_quantity }}
                                            </td>
                                            <td class="px-6 py-4">
                                                <TextInput
                                                    v-model="form.items[index].quantity_to_receive"
                                                    type="number"
                                                    min="0"
                                                    :max="item.remaining_quantity"
                                                    class="w-24"
                                                />
                                                <InputError :message="form.errors[`items.${index}.quantity_to_receive`]" class="mt-1" />
                                            </td>
                                            <td class="px-6 py-4 whitespace-nowrap">
                                                {{ item.unit_cost ? `$${item.unit_cost}` : '-' }}
                                            </td>
                                        </tr>
                                    </tbody>
                                </table>
                            </div>

                            <div class="mt-6 flex justify-end space-x-3">
                                <SecondaryButton
                                    type="button"
                                    @click="$inertia.visit(route('locations.purchase-orders.show', [location.id, order.id]))"
                                >
                                    Cancel
                                </SecondaryButton>
                                <PrimaryButton :disabled="form.processing">
                                    Process Receipt
                                </PrimaryButton>
                            </div>
                        </form>
                    </div>
                </div>
            </div>
        </div>
    </AuthenticatedLayout>
</template>

