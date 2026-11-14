<script setup lang="ts">
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import { Head, useForm } from '@inertiajs/vue3';
import PrimaryButton from '@/Components/PrimaryButton.vue';
import SecondaryButton from '@/Components/SecondaryButton.vue';
import InputLabel from '@/Components/InputLabel.vue';
import TextInput from '@/Components/TextInput.vue';
import InputError from '@/Components/InputError.vue';
import Checkbox from '@/Components/Checkbox.vue';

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
    // Set for items tracked per storage location: where received stock can go.
    storage_location_choices: StorageLocationChoice[];
    default_storage_location_id: number | null;
}

interface StorageLocationChoice {
    id: number;
    path: string;
    type: 'bin' | 'robot';
    quantity: number;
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
        // Only chosen when there are 2+ locations; otherwise the server decides.
        storage_location_id: (item.storage_location_choices.length > 1
            ? item.default_storage_location_id ?? item.storage_location_choices[0]?.id ?? null
            : null) as number | null,
    })),
});

const submit = () => {
    form.post(route('locations.purchase-orders.process-receive', [props.location.id, props.order.id]));
};

// Quick action: Clear all
const clearAll = () => {
    props.order.items.forEach((item, index) => {
        form.items[index].quantity_to_receive = 0;
    });
};

const isLineFullyReceived = (index: number) => {
    const item = props.order.items[index];
    return item.remaining_quantity > 0 && form.items[index].quantity_to_receive === item.remaining_quantity;
};

const setLineFullyReceived = (index: number, checked: boolean) => {
    form.items[index].quantity_to_receive = checked ? props.order.items[index].remaining_quantity : 0;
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
                <div class="overflow-hidden bg-surface shadow-sm sm:rounded-lg">
                    <div class="p-4 md:p-6">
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
                            <!-- Quick Action Buttons -->
                            <div class="mb-4 flex flex-col sm:flex-row justify-end gap-2">
                                <SecondaryButton
                                    type="button"
                                    @click="clearAll"
                                    class="w-full sm:w-auto justify-center min-h-[44px]"
                                >
                                    Clear All
                                </SecondaryButton>
                            </div>

                            <!-- Desktop Table View (hidden on mobile) -->
                            <div class="hidden md:block overflow-x-auto">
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
                                                Received
                                            </th>
                                            <th class="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase">
                                                Quantity to Receive
                                            </th>
                                            <th class="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase">
                                                Unit Cost
                                            </th>
                                        </tr>
                                    </thead>
                                    <tbody class="bg-surface divide-y divide-gray-200">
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
                                            <td class="px-6 py-4 whitespace-nowrap">
                                                <Checkbox
                                                    :checked="isLineFullyReceived(index)"
                                                    :disabled="item.remaining_quantity <= 0"
                                                    @update:checked="(checked) => setLineFullyReceived(index, checked)"
                                                />
                                            </td>
                                            <td class="px-6 py-4">
                                                <TextInput
                                                    v-model="form.items[index].quantity_to_receive"
                                                    type="number"
                                                    min="0"
                                                    :max="item.remaining_quantity"
                                                    class="w-24 min-h-[44px]"
                                                />
                                                <InputError :message="form.errors[`items.${index}.quantity_to_receive`]" class="mt-1" />
                                                <div v-if="item.storage_location_choices.length > 1" class="mt-2">
                                                    <label :for="`receive_location_${index}`" class="block text-xs text-gray-500">Receive into</label>
                                                    <select
                                                        :id="`receive_location_${index}`"
                                                        v-model="form.items[index].storage_location_id"
                                                        class="mt-1 block w-56 min-h-[44px] border-gray-300 focus:border-indigo-500 focus:ring-indigo-500 rounded-md shadow-sm text-sm"
                                                    >
                                                        <option v-for="choice in item.storage_location_choices" :key="choice.id" :value="choice.id">
                                                            {{ choice.type === 'robot' ? '🤖 ' : '' }}{{ choice.path }} ({{ choice.quantity }})
                                                        </option>
                                                    </select>
                                                    <InputError :message="form.errors[`items.${index}.storage_location_id`]" class="mt-1" />
                                                </div>
                                            </td>
                                            <td class="px-6 py-4 whitespace-nowrap">
                                                {{ item.unit_cost ? `$${item.unit_cost}` : '-' }}
                                            </td>
                                        </tr>
                                    </tbody>
                                </table>
                            </div>

                            <!-- Mobile Card View (visible only on mobile) -->
                            <div class="md:hidden space-y-4">
                                <div
                                    v-for="(item, index) in order.items"
                                    :key="item.id"
                                    class="bg-gray-50 border border-gray-200 rounded-lg p-4"
                                >
                                    <div class="space-y-4">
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
                                                <p class="text-sm font-medium text-yellow-800">{{ item.remaining_quantity }}</p>
                                            </div>
                                        </div>

                                        <!-- Unit Cost -->
                                        <div v-if="item.unit_cost">
                                            <p class="text-xs text-gray-500">Unit Cost</p>
                                            <p class="text-sm font-medium">${{ item.unit_cost }}</p>
                                        </div>

                                        <!-- Fully Received -->
                                        <label class="flex items-center gap-2" :for="`received_${index}`">
                                            <Checkbox
                                                :id="`received_${index}`"
                                                :checked="isLineFullyReceived(index)"
                                                :disabled="item.remaining_quantity <= 0"
                                                @update:checked="(checked) => setLineFullyReceived(index, checked)"
                                            />
                                            <span class="text-sm text-gray-700">Mark fully received</span>
                                        </label>

                                        <!-- Quantity to Receive -->
                                        <div>
                                            <InputLabel :for="`quantity_to_receive_${index}`" value="Quantity to Receive *" />
                                            <TextInput
                                                :id="`quantity_to_receive_${index}`"
                                                v-model="form.items[index].quantity_to_receive"
                                                type="number"
                                                min="0"
                                                :max="item.remaining_quantity"
                                                class="w-full mt-1 min-h-[44px]"
                                            />
                                            <InputError :message="form.errors[`items.${index}.quantity_to_receive`]" class="mt-1" />
                                        </div>

                                        <!-- Destination (items tracked per storage location) -->
                                        <div v-if="item.storage_location_choices.length > 1">
                                            <InputLabel :for="`receive_location_mobile_${index}`" value="Receive Into" />
                                            <select
                                                :id="`receive_location_mobile_${index}`"
                                                v-model="form.items[index].storage_location_id"
                                                class="mt-1 block w-full min-h-[44px] border-gray-300 focus:border-indigo-500 focus:ring-indigo-500 rounded-md shadow-sm"
                                            >
                                                <option v-for="choice in item.storage_location_choices" :key="choice.id" :value="choice.id">
                                                    {{ choice.type === 'robot' ? '🤖 ' : '' }}{{ choice.path }} ({{ choice.quantity }})
                                                </option>
                                            </select>
                                            <InputError :message="form.errors[`items.${index}.storage_location_id`]" class="mt-1" />
                                        </div>
                                    </div>
                                </div>
                            </div>

                            <div class="mt-6 flex flex-col sm:flex-row justify-end gap-3">
                                <SecondaryButton
                                    type="button"
                                    @click="$inertia.visit(route('locations.purchase-orders.show', [location.id, order.id]))"
                                    class="w-full sm:w-auto justify-center min-h-[44px]"
                                >
                                    Cancel
                                </SecondaryButton>
                                <PrimaryButton :disabled="form.processing" class="w-full sm:w-auto justify-center min-h-[44px]">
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

