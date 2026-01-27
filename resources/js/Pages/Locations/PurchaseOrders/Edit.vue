<script setup lang="ts">
import { ref } from 'vue';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import { Head, useForm } from '@inertiajs/vue3';
import BackButton from '@/Components/BackButton.vue';
import PrimaryButton from '@/Components/PrimaryButton.vue';
import SecondaryButton from '@/Components/SecondaryButton.vue';
import DangerButton from '@/Components/DangerButton.vue';
import InputLabel from '@/Components/InputLabel.vue';
import TextInput from '@/Components/TextInput.vue';
import InputError from '@/Components/InputError.vue';
import VendorSelectWithCreate from '@/Components/VendorSelectWithCreate.vue';

interface Location {
    id: number;
    name: string;
}

interface Vendor {
    id: number;
    name: string;
    is_global: boolean;
}

interface OrderItem {
    id?: number;
    item_id: number | null;
    item_name: string;
    quantity_ordered: number;
    quantity_received: number;
    unit_cost: number | null;
    notes: string | null;
}

interface PurchaseOrder {
    id: number;
    order_number: string;
    vendor_id: number;
    vendor_order_number: string | null;
    order_date: string;
    tracking_number: string | null;
    expected_delivery_date: string | null;
    notes: string | null;
    confirmation_file_path: string | null;
    items: OrderItem[];
}

const props = defineProps<{
    location: Location;
    vendors: Vendor[];
    order: PurchaseOrder;
}>();

const form = useForm({
    vendor_id: props.order.vendor_id,
    order_date: props.order.order_date,
    vendor_order_number: props.order.vendor_order_number || '',
    tracking_number: props.order.tracking_number || '',
    expected_delivery_date: props.order.expected_delivery_date || '',
    notes: props.order.notes || '',
    confirmation_file: null as File | null,
    items: props.order.items.map(item => ({
        id: item.id,
        item_id: item.item_id,
        item_name: item.item_name,
        quantity_ordered: item.quantity_ordered,
        quantity_received: item.quantity_received,
        unit_cost: item.unit_cost || '',
        notes: item.notes || '',
    })),
});

const addItem = () => {
    form.items.push({
        id: undefined,
        item_id: null,
        item_name: '',
        quantity_ordered: 1,
        quantity_received: 0,
        unit_cost: '',
        notes: '',
    });
};

const removeItem = (index: number) => {
    // Only allow removing items that haven't been received
    if (form.items[index].quantity_received === 0 && form.items.length > 1) {
        form.items.splice(index, 1);
    }
};

const handleFileChange = (event: Event) => {
    const target = event.target as HTMLInputElement;
    if (target.files && target.files.length > 0) {
        form.confirmation_file = target.files[0];
    }
};

const submit = () => {
    form.patch(route('locations.purchase-orders.update', [props.location.id, props.order.id]));
};
</script>

<template>
    <AuthenticatedLayout>
        <Head :title="`Edit Purchase Order ${order.order_number} - ${location.name}`" />

        <template #header>
            <div class="flex items-center gap-4">
                <BackButton :href="route('locations.purchase-orders.show', [location.id, order.id])" aria-label="Back to purchase order" />
                <h2 class="text-xl font-semibold leading-tight text-gray-800">
                    Edit Purchase Order {{ order.order_number }} - {{ location.name }}
                </h2>
            </div>
        </template>

        <div class="py-12">
            <div class="mx-auto max-w-7xl sm:px-6 lg:px-8">
                <div class="overflow-hidden bg-white shadow-sm sm:rounded-lg">
                    <div class="p-4 md:p-6">
                        <form @submit.prevent="submit">
                            <div class="space-y-6">
                                <!-- Vendor -->
                                <div>
                                    <InputLabel for="vendor_id" value="Vendor *" />
                                    <VendorSelectWithCreate
                                        v-model="form.vendor_id"
                                        :vendors="vendors"
                                        :location-id="location.id"
                                        :can-create-vendor="true"
                                        id="vendor_id"
                                        required
                                    />
                                    <InputError :message="form.errors.vendor_id" class="mt-2" />
                                </div>

                                <!-- Order Date and Expected Delivery (responsive grid) -->
                                <div class="grid grid-cols-1 md:grid-cols-2 gap-6">
                                    <div>
                                        <InputLabel for="order_date" value="Order Date *" />
                                        <TextInput
                                            id="order_date"
                                            v-model="form.order_date"
                                            type="date"
                                            class="mt-1 block w-full min-h-[44px]"
                                            required
                                        />
                                        <InputError :message="form.errors.order_date" class="mt-2" />
                                    </div>

                                    <div>
                                        <InputLabel for="expected_delivery_date" value="Expected Delivery Date (Optional)" />
                                        <TextInput
                                            id="expected_delivery_date"
                                            v-model="form.expected_delivery_date"
                                            type="date"
                                            class="mt-1 block w-full min-h-[44px]"
                                        />
                                        <InputError :message="form.errors.expected_delivery_date" class="mt-2" />
                                    </div>
                                </div>

                                <!-- Vendor Order Number and Tracking Number (responsive grid) -->
                                <div class="grid grid-cols-1 md:grid-cols-2 gap-6">
                                    <div>
                                        <InputLabel for="vendor_order_number" value="Order Number (Optional)" />
                                        <TextInput
                                            id="vendor_order_number"
                                            v-model="form.vendor_order_number"
                                            type="text"
                                            class="mt-1 block w-full min-h-[44px]"
                                            placeholder="Vendor's order reference number"
                                        />
                                        <InputError :message="form.errors.vendor_order_number" class="mt-2" />
                                    </div>

                                    <div>
                                        <InputLabel for="tracking_number" value="Tracking Number (Optional)" />
                                        <TextInput
                                            id="tracking_number"
                                            v-model="form.tracking_number"
                                            type="text"
                                            class="mt-1 block w-full min-h-[44px]"
                                        />
                                        <InputError :message="form.errors.tracking_number" class="mt-2" />
                                    </div>
                                </div>

                                <!-- Notes -->
                                <div>
                                    <InputLabel for="notes" value="Notes (Optional)" />
                                    <textarea
                                        id="notes"
                                        v-model="form.notes"
                                        class="mt-1 block w-full min-h-[88px] border-gray-300 focus:border-indigo-500 focus:ring-indigo-500 rounded-md shadow-sm"
                                        rows="3"
                                    ></textarea>
                                    <InputError :message="form.errors.notes" class="mt-2" />
                                </div>

                                <!-- Order Confirmation/Receipt Upload -->
                                <div>
                                    <InputLabel for="confirmation_file" value="Order Confirmation/Receipt (Optional)" />
                                    <div v-if="order.confirmation_file_path" class="mb-2 text-sm text-gray-600">
                                        Current file: {{ order.confirmation_file_path.split('/').pop() }}
                                    </div>
                                    <input
                                        id="confirmation_file"
                                        type="file"
                                        accept=".pdf,.png,.jpg,.jpeg"
                                        @change="handleFileChange"
                                        class="mt-1 block w-full text-sm text-gray-500
                                            file:mr-4 file:py-2 file:px-4
                                            file:rounded-md file:border-0
                                            file:text-sm file:font-semibold
                                            file:bg-indigo-50 file:text-indigo-700
                                            hover:file:bg-indigo-100
                                            file:min-h-[44px]"
                                    />
                                    <p class="mt-1 text-sm text-gray-500">
                                        Accepted formats: PDF, PNG, JPG, JPEG (Max 10MB). Upload a new file to replace the existing one.
                                    </p>
                                    <InputError :message="form.errors.confirmation_file" class="mt-2" />
                                </div>

                                <!-- Items -->
                                <div>
                                    <div class="flex justify-between items-center mb-4">
                                        <InputLabel value="Order Items *" />
                                        <SecondaryButton type="button" @click="addItem" class="min-h-[44px]">
                                            Add Item
                                        </SecondaryButton>
                                    </div>

                                    <!-- Desktop Table View (hidden on mobile) -->
                                    <div class="hidden md:block overflow-x-auto">
                                        <table class="min-w-full divide-y divide-gray-200">
                                            <thead class="bg-gray-50">
                                                <tr>
                                                    <th class="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase">
                                                        Item Name *
                                                    </th>
                                                    <th class="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase">
                                                        Quantity *
                                                    </th>
                                                    <th class="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase">
                                                        Received
                                                    </th>
                                                    <th class="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase">
                                                        Unit Cost
                                                    </th>
                                                    <th class="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase">
                                                        Notes
                                                    </th>
                                                    <th class="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase">
                                                        Actions
                                                    </th>
                                                </tr>
                                            </thead>
                                            <tbody class="bg-white divide-y divide-gray-200">
                                                <tr v-for="(item, index) in form.items" :key="index">
                                                    <td class="px-6 py-4">
                                                        <TextInput
                                                            v-model="item.item_name"
                                                            type="text"
                                                            class="w-full min-h-[44px]"
                                                            :disabled="item.quantity_received > 0 || item.item_id !== null"
                                                            required
                                                        />
                                                        <InputError :message="form.errors[`items.${index}.item_name`]" class="mt-1" />
                                                    </td>
                                                    <td class="px-6 py-4">
                                                        <TextInput
                                                            v-model="item.quantity_ordered"
                                                            type="number"
                                                            :min="item.quantity_received"
                                                            class="w-24 min-h-[44px]"
                                                            required
                                                        />
                                                        <InputError :message="form.errors[`items.${index}.quantity_ordered`]" class="mt-1" />
                                                    </td>
                                                    <td class="px-6 py-4">
                                                        <span class="text-sm text-gray-600">{{ item.quantity_received }}</span>
                                                    </td>
                                                    <td class="px-6 py-4">
                                                        <TextInput
                                                            v-model="item.unit_cost"
                                                            type="number"
                                                            step="0.01"
                                                            min="0"
                                                            class="w-24 min-h-[44px]"
                                                        />
                                                        <InputError :message="form.errors[`items.${index}.unit_cost`]" class="mt-1" />
                                                    </td>
                                                    <td class="px-6 py-4">
                                                        <TextInput
                                                            v-model="item.notes"
                                                            type="text"
                                                            class="w-full min-h-[44px]"
                                                        />
                                                    </td>
                                                    <td class="px-6 py-4">
                                                        <DangerButton
                                                            v-if="item.quantity_received === 0 && form.items.length > 1"
                                                            type="button"
                                                            @click="removeItem(index)"
                                                            class="text-sm min-h-[44px]"
                                                        >
                                                            Remove
                                                        </DangerButton>
                                                        <span v-else-if="item.quantity_received > 0" class="text-xs text-gray-500">
                                                            Cannot remove (received)
                                                        </span>
                                                    </td>
                                                </tr>
                                            </tbody>
                                        </table>
                                    </div>

                                    <!-- Mobile Card View (visible only on mobile) -->
                                    <div class="md:hidden space-y-4">
                                        <div
                                            v-for="(item, index) in form.items"
                                            :key="index"
                                            class="bg-gray-50 border border-gray-200 rounded-lg p-4"
                                        >
                                            <div class="space-y-4">
                                                <!-- Item Name -->
                                                <div>
                                                    <InputLabel :for="`item_name_${index}`" value="Item Name *" />
                                                    <TextInput
                                                        :id="`item_name_${index}`"
                                                        v-model="item.item_name"
                                                        type="text"
                                                        class="w-full mt-1 min-h-[44px]"
                                                        :disabled="item.quantity_received > 0 || item.item_id !== null"
                                                        required
                                                    />
                                                    <InputError :message="form.errors[`items.${index}.item_name`]" class="mt-1" />
                                                </div>

                                                <!-- Quantity, Received, and Unit Cost (responsive grid) -->
                                                <div class="grid grid-cols-3 gap-3">
                                                    <div>
                                                        <InputLabel :for="`quantity_${index}`" value="Quantity *" />
                                                        <TextInput
                                                            :id="`quantity_${index}`"
                                                            v-model="item.quantity_ordered"
                                                            type="number"
                                                            :min="item.quantity_received"
                                                            class="w-full mt-1 min-h-[44px]"
                                                            required
                                                        />
                                                        <InputError :message="form.errors[`items.${index}.quantity_ordered`]" class="mt-1" />
                                                    </div>
                                                    <div>
                                                        <InputLabel value="Received" />
                                                        <div class="mt-1 min-h-[44px] flex items-center">
                                                            <span class="text-sm text-gray-600">{{ item.quantity_received }}</span>
                                                        </div>
                                                    </div>
                                                    <div>
                                                        <InputLabel :for="`unit_cost_${index}`" value="Unit Cost" />
                                                        <TextInput
                                                            :id="`unit_cost_${index}`"
                                                            v-model="item.unit_cost"
                                                            type="number"
                                                            step="0.01"
                                                            min="0"
                                                            class="w-full mt-1 min-h-[44px]"
                                                        />
                                                        <InputError :message="form.errors[`items.${index}.unit_cost`]" class="mt-1" />
                                                    </div>
                                                </div>

                                                <!-- Notes -->
                                                <div>
                                                    <InputLabel :for="`notes_${index}`" value="Notes" />
                                                    <TextInput
                                                        :id="`notes_${index}`"
                                                        v-model="item.notes"
                                                        type="text"
                                                        class="w-full mt-1 min-h-[44px]"
                                                    />
                                                </div>

                                                <!-- Remove Button or Message -->
                                                <DangerButton
                                                    v-if="item.quantity_received === 0 && form.items.length > 1"
                                                    type="button"
                                                    @click="removeItem(index)"
                                                    class="w-full justify-center min-h-[44px]"
                                                >
                                                    Remove Item
                                                </DangerButton>
                                                <div v-else-if="item.quantity_received > 0" class="text-xs text-gray-500 text-center p-2 bg-gray-100 rounded">
                                                    Cannot remove (items have been received)
                                                </div>
                                            </div>
                                        </div>
                                    </div>

                                    <InputError :message="form.errors.items" class="mt-2" />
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
                                    Update Purchase Order
                                </PrimaryButton>
                            </div>
                        </form>
                    </div>
                </div>
            </div>
        </div>
    </AuthenticatedLayout>
</template>


