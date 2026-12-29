<script setup lang="ts">
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import { Head, useForm } from '@inertiajs/vue3';
import PrimaryButton from '@/Components/PrimaryButton.vue';
import SecondaryButton from '@/Components/SecondaryButton.vue';
import InputLabel from '@/Components/InputLabel.vue';
import TextInput from '@/Components/TextInput.vue';
import InputError from '@/Components/InputError.vue';
import { describeUnitsInPacks, splitIntoPacks } from '@/Utils/packUtils';
import { formatUnitPrice } from '@/Utils/currencyUtils';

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
    /** Units per vendor pack, saved on the line. Above 1, un-receiving is entered in packs. */
    pack_size: number;
    unit_cost: number | null;
    quantity_to_unreceive: number;
}

interface PurchaseOrder {
    id: number;
    order_number: string;
    vendor: Vendor;
    order_date: string;
    tracking_number: string | null;
    status: string;
    items: OrderItem[];
}

const props = defineProps<{
    location: Location;
    order: PurchaseOrder;
}>();

const form = useForm({
    items: props.order.items.map(item => ({
        id: item.id,
        quantity_to_unreceive: item.quantity_to_unreceive as number | string,
        // Lines ordered in packs: whole packs plus loose units, turned into units on the
        // server with the pack size saved on the line (not the item's current one).
        packs_to_unreceive: (item.pack_size > 1 ? 0 : null) as number | string | null,
        loose_units: (item.pack_size > 1 ? 0 : null) as number | string | null,
    })),
});

const submit = () => {
    form.post(route('locations.purchase-orders.process-unreceive', [props.location.id, props.order.id]));
};

const isPacked = (index: number) => props.order.items[index].pack_size > 1;

/** Units this line will un-receive, from packs + loose units or the plain quantity. */
const unitsToUnreceive = (index: number): number => {
    const line = form.items[index];
    if (isPacked(index)) {
        return (Number(line.packs_to_unreceive) || 0) * props.order.items[index].pack_size + (Number(line.loose_units) || 0);
    }
    return Number(line.quantity_to_unreceive) || 0;
};

const setUnitsToUnreceive = (index: number, units: number) => {
    if (isPacked(index)) {
        const { packs, loose } = splitIntoPacks(units, props.order.items[index].pack_size);
        form.items[index].packs_to_unreceive = packs;
        form.items[index].loose_units = loose;
    } else {
        form.items[index].quantity_to_unreceive = units;
    }
};

// Quick action: Set all to max unreceivable
const unreceiveAll = () => {
    props.order.items.forEach((item, index) => setUnitsToUnreceive(index, item.quantity_received));
};

// Quick action: Clear all
const clearAll = () => {
    props.order.items.forEach((item, index) => setUnitsToUnreceive(index, 0));
};
</script>

<template>
    <AuthenticatedLayout>
        <Head :title="`Un-receive Order ${order.order_number} - ${location.name}`" />

        <template #header>
            <h2 class="text-xl font-semibold leading-tight text-gray-800">
                Un-receive Order {{ order.order_number }} - {{ location.name }}
            </h2>
        </template>

        <div class="py-12">
            <div class="mx-auto max-w-7xl sm:px-6 lg:px-8">
                <div class="overflow-hidden bg-surface shadow-sm sm:rounded-lg">
                    <div class="p-4 md:p-6">
                        <!-- Warning Banner -->
                        <div class="mb-6 rounded-md bg-yellow-50 border border-yellow-200 p-4">
                            <div class="flex">
                                <div class="flex-shrink-0">
                                    <svg class="h-5 w-5 text-yellow-400" viewBox="0 0 20 20" fill="currentColor">
                                        <path fill-rule="evenodd" d="M8.257 3.099c.765-1.36 2.722-1.36 3.486 0l5.58 9.92c.75 1.334-.213 2.98-1.742 2.98H4.42c-1.53 0-2.493-1.646-1.743-2.98l5.58-9.92zM11 13a1 1 0 11-2 0 1 1 0 012 0zm-1-8a1 1 0 00-1 1v3a1 1 0 002 0V6a1 1 0 00-1-1z" clip-rule="evenodd" />
                                    </svg>
                                </div>
                                <div class="ml-3">
                                    <h3 class="text-sm font-medium text-yellow-800">
                                        Warning: Un-receiving Items
                                    </h3>
                                    <div class="mt-2 text-sm text-yellow-fg">
                                        <p>
                                            Un-receiving items will decrease inventory quantities and update the purchase order status.
                                            This action should only be used to correct receiving errors.
                                        </p>
                                    </div>
                                </div>
                            </div>
                        </div>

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

                        <!-- Unreceive Form -->
                        <form @submit.prevent="submit">
                            <!-- Quick Action Buttons -->
                            <div class="mb-4 flex flex-col sm:flex-row justify-end gap-2">
                                <SecondaryButton
                                    type="button"
                                    @click="unreceiveAll"
                                    class="w-full sm:w-auto justify-center min-h-[44px]"
                                >
                                    Un-receive All
                                </SecondaryButton>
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
                                                Currently Received
                                            </th>
                                            <th class="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase">
                                                Quantity to Un-receive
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
                                                {{ describeUnitsInPacks(item.quantity_ordered, item.pack_size) }}
                                            </td>
                                            <td class="px-6 py-4 whitespace-nowrap">
                                                {{ describeUnitsInPacks(item.quantity_received, item.pack_size) }}
                                            </td>
                                            <td class="px-6 py-4">
                                                <div v-if="isPacked(index)" class="flex items-start gap-2">
                                                    <div>
                                                        <label :for="`packs_to_unreceive_${index}`" class="block text-xs text-gray-500">Packs of {{ item.pack_size }}</label>
                                                        <TextInput
                                                            :id="`packs_to_unreceive_${index}`"
                                                            v-model="form.items[index].packs_to_unreceive"
                                                            type="number"
                                                            min="0"
                                                            class="w-20 min-h-[44px]"
                                                        />
                                                    </div>
                                                    <div>
                                                        <label :for="`unreceive_loose_units_${index}`" class="block text-xs text-gray-500">Loose units</label>
                                                        <TextInput
                                                            :id="`unreceive_loose_units_${index}`"
                                                            v-model="form.items[index].loose_units"
                                                            type="number"
                                                            min="0"
                                                            class="w-20 min-h-[44px]"
                                                        />
                                                    </div>
                                                </div>
                                                <p v-if="isPacked(index)" class="mt-1 text-xs text-gray-500">= {{ unitsToUnreceive(index) }} units</p>
                                                <TextInput
                                                    v-else
                                                    v-model="form.items[index].quantity_to_unreceive"
                                                    type="number"
                                                    min="0"
                                                    :max="item.quantity_received"
                                                    class="w-24 min-h-[44px]"
                                                />
                                                <InputError :message="form.errors[`items.${index}.quantity_to_unreceive`]" class="mt-1" />
                                            </td>
                                            <td class="px-6 py-4 whitespace-nowrap">
                                                {{ item.unit_cost ? formatUnitPrice(item.unit_cost) : '-' }}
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
                                        <div class="grid grid-cols-2 gap-3">
                                            <div>
                                                <p class="text-xs text-gray-500">Ordered</p>
                                                <p class="text-sm font-medium">{{ describeUnitsInPacks(item.quantity_ordered, item.pack_size) }}</p>
                                            </div>
                                            <div>
                                                <p class="text-xs text-gray-500">Received</p>
                                                <p class="text-sm font-medium text-green-fg">{{ describeUnitsInPacks(item.quantity_received, item.pack_size) }}</p>
                                            </div>
                                        </div>

                                        <!-- Unit Cost -->
                                        <div v-if="item.unit_cost">
                                            <p class="text-xs text-gray-500">Unit Cost</p>
                                            <p class="text-sm font-medium">{{ formatUnitPrice(item.unit_cost) }}</p>
                                        </div>

                                        <!-- Quantity to Un-receive -->
                                        <div v-if="isPacked(index)">
                                            <div class="grid grid-cols-2 gap-3">
                                                <div>
                                                    <InputLabel :for="`packs_to_unreceive_mobile_${index}`" :value="`Packs of ${item.pack_size}`" />
                                                    <TextInput
                                                        :id="`packs_to_unreceive_mobile_${index}`"
                                                        v-model="form.items[index].packs_to_unreceive"
                                                        type="number"
                                                        min="0"
                                                        class="w-full mt-1 min-h-[44px]"
                                                    />
                                                </div>
                                                <div>
                                                    <InputLabel :for="`unreceive_loose_units_mobile_${index}`" value="Loose units" />
                                                    <TextInput
                                                        :id="`unreceive_loose_units_mobile_${index}`"
                                                        v-model="form.items[index].loose_units"
                                                        type="number"
                                                        min="0"
                                                        class="w-full mt-1 min-h-[44px]"
                                                    />
                                                </div>
                                            </div>
                                            <p class="mt-1 text-xs text-gray-500">= {{ unitsToUnreceive(index) }} units</p>
                                            <InputError :message="form.errors[`items.${index}.quantity_to_unreceive`]" class="mt-1" />
                                        </div>
                                        <div v-else>
                                            <InputLabel :for="`quantity_to_unreceive_${index}`" value="Quantity to Un-receive *" />
                                            <TextInput
                                                :id="`quantity_to_unreceive_${index}`"
                                                v-model="form.items[index].quantity_to_unreceive"
                                                type="number"
                                                min="0"
                                                :max="item.quantity_received"
                                                class="w-full mt-1 min-h-[44px]"
                                            />
                                            <InputError :message="form.errors[`items.${index}.quantity_to_unreceive`]" class="mt-1" />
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
                                    Process Un-receive
                                </PrimaryButton>
                            </div>
                        </form>
                    </div>
                </div>
            </div>
        </div>
    </AuthenticatedLayout>
</template>

