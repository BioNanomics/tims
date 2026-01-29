<script setup lang="ts">
import { ref } from 'vue';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import { Head, useForm } from '@inertiajs/vue3';
import PrimaryButton from '@/Components/PrimaryButton.vue';
import SecondaryButton from '@/Components/SecondaryButton.vue';
import DangerButton from '@/Components/DangerButton.vue';
import InputLabel from '@/Components/InputLabel.vue';
import TextInput from '@/Components/TextInput.vue';
import InputError from '@/Components/InputError.vue';
import VendorSelectWithCreate from '@/Components/VendorSelectWithCreate.vue';
import ItemAutocomplete, { type ItemSuggestion } from '@/Components/ItemAutocomplete.vue';

interface Location {
    id: number;
    name: string;
}

interface Vendor {
    id: number;
    name: string;
    is_global: boolean;
}

interface SelectedItem {
    shopping_list_item_id?: number;
    item_id: number | null;
    item_name: string;
    quantity: number;
    unit_cost?: number | null;
    notes: string | null;
    vendor_id: number | null;
}

const props = defineProps<{
    location: Location;
    vendors: Vendor[];
    selectedItems: SelectedItem[];
}>();

const form = useForm({
    vendor_id: props.selectedItems.length > 0 && props.selectedItems[0].vendor_id
        ? props.selectedItems[0].vendor_id
        : '',
    order_date: new Date().toISOString().split('T')[0],
    vendor_order_number: '',
    tracking_number: '',
    expected_delivery_date: '',
    notes: '',
    confirmation_file: null as File | null,
    items: props.selectedItems.length > 0
        ? props.selectedItems.map(item => ({
            item_id: item.item_id,
            item_name: item.item_name,
            quantity_ordered: item.quantity,
            unit_cost: item.unit_cost ? item.unit_cost.toString() : '',
            notes: item.notes || '',
        }))
        : [{
            item_id: null,
            item_name: '',
            quantity_ordered: 1,
            unit_cost: '',
            notes: '',
        }],
    shopping_list_item_ids: props.selectedItems
        .filter(item => item.shopping_list_item_id)
        .map(item => item.shopping_list_item_id),
});

const addItem = () => {
    form.items.push({
        item_id: null,
        item_name: '',
        quantity_ordered: 1,
        unit_cost: '',
        notes: '',
    });
};

const removeItem = (index: number) => {
    if (form.items.length > 1) {
        form.items.splice(index, 1);
    }
};

const handleItemSelect = (index: number, item: ItemSuggestion | null) => {
    if (item) {
        // Populate item_id to link to database
        form.items[index].item_id = item.id;
        // Pre-fill unit cost if available
        if (item.cost) {
            form.items[index].unit_cost = item.cost.toString();
        }
    } else {
        // Clear item_id when user types freely (not selecting from suggestions)
        form.items[index].item_id = null;
    }
};

const handleFileChange = (event: Event) => {
    const target = event.target as HTMLInputElement;
    if (target.files && target.files.length > 0) {
        form.confirmation_file = target.files[0];
    }
};

const submit = () => {
    form.post(route('locations.purchase-orders.store', props.location.id));
};
</script>

<template>
    <AuthenticatedLayout>
        <Head :title="`Create Purchase Order - ${location.name}`" />

        <template #header>
            <h2 class="text-xl font-semibold leading-tight text-gray-800">
                Create Purchase Order - {{ location.name }}
            </h2>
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
                                        Accepted formats: PDF, PNG, JPG, JPEG (Max 10MB)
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
                                    <div class="hidden md:block overflow-x-auto overflow-y-visible">
                                        <table class="min-w-full divide-y divide-gray-200">
                                            <thead class="bg-gray-50">
                                                <tr>
                                                    <th class="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase" style="width: 35%;">
                                                        Item Name *
                                                    </th>
                                                    <th class="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase" style="width: 12%;">
                                                        Quantity *
                                                    </th>
                                                    <th class="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase" style="width: 12%;">
                                                        Unit Cost
                                                    </th>
                                                    <th class="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase" style="width: 30%;">
                                                        Notes
                                                    </th>
                                                    <th class="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase" style="width: 11%;">
                                                        Actions
                                                    </th>
                                                </tr>
                                            </thead>
                                            <tbody class="bg-white divide-y divide-gray-200">
                                                <tr v-for="(item, index) in form.items" :key="index">
                                                    <td class="px-6 py-4">
                                                        <ItemAutocomplete
                                                            v-model="item.item_name"
                                                            :location-id="location.id"
                                                            :disabled="item.item_id !== null"
                                                            placeholder="Type to search or enter item name..."
                                                            @select="(selectedItem) => handleItemSelect(index, selectedItem)"
                                                            class="w-full"
                                                        />
                                                        <InputError :message="form.errors[`items.${index}.item_name`]" class="mt-1" />
                                                    </td>
                                                    <td class="px-6 py-4">
                                                        <TextInput
                                                            v-model="item.quantity_ordered"
                                                            type="number"
                                                            min="1"
                                                            class="w-24 min-h-[44px]"
                                                            required
                                                        />
                                                        <InputError :message="form.errors[`items.${index}.quantity_ordered`]" class="mt-1" />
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
                                                            v-if="form.items.length > 1"
                                                            type="button"
                                                            @click="removeItem(index)"
                                                            class="text-sm min-h-[44px]"
                                                        >
                                                            Remove
                                                        </DangerButton>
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
                                                    <ItemAutocomplete
                                                        :id="`item_name_${index}`"
                                                        v-model="item.item_name"
                                                        :location-id="location.id"
                                                        :disabled="item.item_id !== null"
                                                        placeholder="Type to search or enter item name..."
                                                        @select="(selectedItem) => handleItemSelect(index, selectedItem)"
                                                        class="w-full mt-1"
                                                    />
                                                    <InputError :message="form.errors[`items.${index}.item_name`]" class="mt-1" />
                                                </div>

                                                <!-- Quantity and Unit Cost (responsive grid) -->
                                                <div class="grid grid-cols-2 gap-4">
                                                    <div>
                                                        <InputLabel :for="`quantity_${index}`" value="Quantity *" />
                                                        <TextInput
                                                            :id="`quantity_${index}`"
                                                            v-model="item.quantity_ordered"
                                                            type="number"
                                                            min="1"
                                                            class="w-full mt-1 min-h-[44px]"
                                                            required
                                                        />
                                                        <InputError :message="form.errors[`items.${index}.quantity_ordered`]" class="mt-1" />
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

                                                <!-- Remove Button -->
                                                <DangerButton
                                                    v-if="form.items.length > 1"
                                                    type="button"
                                                    @click="removeItem(index)"
                                                    class="w-full justify-center min-h-[44px]"
                                                >
                                                    Remove Item
                                                </DangerButton>
                                            </div>
                                        </div>
                                    </div>

                                    <InputError :message="form.errors.items" class="mt-2" />
                                </div>
                            </div>

                            <div class="mt-6 flex flex-col sm:flex-row justify-end gap-3">
                                <SecondaryButton
                                    type="button"
                                    @click="$inertia.visit(route('locations.purchase-orders.index', location.id))"
                                    class="w-full sm:w-auto justify-center min-h-[44px]"
                                >
                                    Cancel
                                </SecondaryButton>
                                <PrimaryButton :disabled="form.processing" class="w-full sm:w-auto justify-center min-h-[44px]">
                                    Create Purchase Order
                                </PrimaryButton>
                            </div>
                        </form>
                    </div>
                </div>
            </div>
        </div>
    </AuthenticatedLayout>
</template>

