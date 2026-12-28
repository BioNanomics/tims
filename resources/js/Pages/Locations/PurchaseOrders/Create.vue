<script setup lang="ts">
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import { Head, useForm } from '@inertiajs/vue3';
import { watch } from 'vue';
import { packOrder } from '@/Utils/packUtils';
import PrimaryButton from '@/Components/PrimaryButton.vue';
import SecondaryButton from '@/Components/SecondaryButton.vue';
import PurchaseOrderFormFields from '@/Components/PurchaseOrderFormFields.vue';
import PurchaseOrderLineItemsEditor from '@/Components/PurchaseOrderLineItemsEditor.vue';
import type { ItemSuggestion } from '@/Components/ItemAutocomplete.vue';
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

interface SelectedItem {
    shopping_list_item_id?: number;
    item_id: number | null;
    item_name: string;
    /** Units needed, from the shopping list line. */
    quantity: number;
    unit_cost?: number | null;
    notes: string | null;
    vendor_id: number | null;
    /** vendor id => units per pack, for the vendors this item is linked to. */
    pack_sizes?: Record<string, number>;
}

type FormLine = {
    item_id: number | null;
    item_name: string;
    quantity_ordered: number;
    pack_size: number;
    packs_ordered: number | string;
    unit_cost: string;
    notes: string;
    // Kept on the page so the line can be re-packed when the order's vendor changes.
    units_needed?: number;
    pack_sizes?: Record<string, number>;
};

const props = defineProps<{
    location: Location;
    vendors: Vendor[];
    selectedItems: SelectedItem[];
}>();

const initialVendorId = props.selectedItems.length > 0 && props.selectedItems[0].vendor_id
    ? props.selectedItems[0].vendor_id
    : '';

/**
 * A line from the shopping list, rounded up to whole packs of the vendor's pack size.
 * Packs are entered on the form; quantity_ordered stays in single units.
 */
function packedLine(line: FormLine, vendorId: number | string): FormLine {
    const packSize = line.pack_sizes?.[String(vendorId)] ?? 1;
    const order = packOrder(line.units_needed ?? line.quantity_ordered, packSize);

    return { ...line, pack_size: order.packSize, packs_ordered: order.packs, quantity_ordered: order.unitsOrdered };
}

const form = useForm({
    vendor_id: initialVendorId as number | string,
    order_date: new Date().toISOString().split('T')[0],
    vendor_order_number: '',
    tracking_number: '',
    expected_delivery_date: '',
    notes: '',
    confirmation_file: null as File | null,
    items: props.selectedItems.length > 0
        ? props.selectedItems.map(item => packedLine({
              item_id: item.item_id,
              item_name: item.item_name,
              quantity_ordered: item.quantity,
              pack_size: 1,
              packs_ordered: item.quantity,
              unit_cost: unitPriceInput(item.unit_cost),
              notes: item.notes || '',
              units_needed: item.quantity,
              pack_sizes: item.pack_sizes ?? {},
          }, initialVendorId))
        : [
              {
                  item_id: null,
                  item_name: '',
                  quantity_ordered: 1,
                  pack_size: 1,
                  packs_ordered: 1,
                  unit_cost: '',
                  notes: '',
              } as FormLine,
          ],
    shopping_list_item_ids: props.selectedItems
        .filter(item => item.shopping_list_item_id)
        .map(item => item.shopping_list_item_id),
});

// A different vendor may sell the same item in a different pack size.
watch(() => form.vendor_id, (vendorId) => {
    form.items = form.items.map(line => (line.pack_sizes ? packedLine(line, vendorId) : line));
});

const addItem = () => {
    form.items.push({
        item_id: null,
        item_name: '',
        quantity_ordered: 1,
        pack_size: 1,
        packs_ordered: 1,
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
        form.items[index].item_id = item.id;
        if (item.cost) {
            form.items[index].unit_cost = unitPriceInput(item.cost);
        }
    } else {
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
                <div class="overflow-hidden bg-surface shadow-sm sm:rounded-lg">
                    <div class="p-4 md:p-6">
                        <form @submit.prevent="submit">
                            <div class="space-y-6">
                                <PurchaseOrderFormFields
                                    :form="form"
                                    :location-id="location.id"
                                    :vendors="vendors"
                                    :on-confirmation-file-change="handleFileChange"
                                />
                                <PurchaseOrderLineItemsEditor
                                    mode="create"
                                    :location-id="location.id"
                                    :form="form"
                                    :on-add-item="addItem"
                                    :on-remove-item="removeItem"
                                    :on-item-select="handleItemSelect"
                                />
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
