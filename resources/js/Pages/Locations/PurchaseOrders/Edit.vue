<script setup lang="ts">
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import { Head, useForm } from '@inertiajs/vue3';
import BackButton from '@/Components/BackButton.vue';
import PrimaryButton from '@/Components/PrimaryButton.vue';
import SecondaryButton from '@/Components/SecondaryButton.vue';
import PurchaseOrderFormFields from '@/Components/PurchaseOrderFormFields.vue';
import PurchaseOrderLineItemsEditor from '@/Components/PurchaseOrderLineItemsEditor.vue';
import { unitPriceInput } from '@/Utils/currencyUtils';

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
    /** Units per vendor pack, saved when the line was added. */
    pack_size: number;
    packs_ordered: number | null;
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
        pack_size: item.pack_size ?? 1,
        packs_ordered: (item.packs_ordered ?? item.quantity_ordered) as number | string,
        unit_cost: unitPriceInput(item.unit_cost),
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
        pack_size: 1,
        packs_ordered: 1,
        unit_cost: '',
        notes: '',
    });
};

const removeItem = (index: number) => {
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
                <div class="overflow-hidden bg-surface shadow-sm sm:rounded-lg">
                    <div class="p-4 md:p-6">
                        <form @submit.prevent="submit">
                            <div class="space-y-6">
                                <PurchaseOrderFormFields
                                    :form="form"
                                    :location-id="location.id"
                                    :vendors="vendors"
                                    :existing-confirmation-file-path="order.confirmation_file_path"
                                    :on-confirmation-file-change="handleFileChange"
                                />
                                <PurchaseOrderLineItemsEditor
                                    mode="edit"
                                    :form="form"
                                    :on-add-item="addItem"
                                    :on-remove-item="removeItem"
                                />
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
