<script setup lang="ts">
import { computed, watch } from 'vue';
import InputLabel from '@/Components/InputLabel.vue';
import TextInput from '@/Components/TextInput.vue';
import InputError from '@/Components/InputError.vue';
import Checkbox from '@/Components/Checkbox.vue';
import CustomFieldInput, { type CustomFieldDefinition } from '@/Components/CustomFieldInput.vue';
import CategoryTreeSelect, { type CategoryWithHierarchy } from '@/Components/CategoryTreeSelect.vue';
import StorageLocationInput, { type StorageLocationNode } from '@/Components/StorageLocationInput.vue';
import VendorAssociationList from '@/Components/VendorAssociationList.vue';
import type { ItemFormVendorAssociation, ItemFormVendorLike } from '@/composables/useItemForm';

export type ItemFormBodyForm = {
    name: string;
    sku: string;
    price: string | number | '';
    cost: string | number | '';
    quantity_on_hand: string | number;
    restock_threshold: string | number | '';
    consumable: boolean;
    notes: string;
    storage_location: string;
    storage_location_ids: number[];
    quantity_split_by_location: boolean;
    storage_location_quantities: Record<number, number>;
    storage_location_thresholds: Record<number, number | null>;
    category_ids: number[];
    vendors: ItemFormVendorAssociation[];
    custom_field_values: Record<string, unknown>;
    errors: Record<string, unknown>;
    processing?: boolean;
};

const props = defineProps<{
    form: ItemFormBodyForm;
    location: { id: number; name: string };
    categories: CategoryWithHierarchy[];
    storageLocations: StorageLocationNode[];
    storageLocationMode: 'freeform' | 'hierarchy' | 'both';
    canCreateVendor: boolean;
    mergedCustomFields: CustomFieldDefinition[];
    scrapingProduct: boolean;
    maxVendorRows: number;
    getAvailableVendors: (currentIndex: number) => ItemFormVendorLike[];
    onAddVendor: () => void;
    onRemoveVendor: (index: number) => void;
    onVendorCreated: (vendor: ItemFormVendorLike) => void;
    onProductLinkInput: (index: number) => void;
}>();

function formError(key: string): string | undefined {
    const v = (props.form.errors as Record<string, unknown>)[key];
    return typeof v === 'string' ? v : undefined;
}

function flattenStorageLocations(nodes: StorageLocationNode[]): StorageLocationNode[] {
    const result: StorageLocationNode[] = [];
    const walk = (list: StorageLocationNode[]) => {
        for (const node of list) {
            result.push(node);
            if (node.children && node.children.length > 0) walk(node.children);
        }
    };
    walk(nodes);
    return result;
}

const flattenedStorageLocations = computed(() => flattenStorageLocations(props.storageLocations));
const isLocationRobot = (locationId: number) => flattenedStorageLocations.value.find(l => l.id === locationId)?.type === 'robot';

// Splitting is required (not just triggered by 2+ locations) whenever a robot is tagged,
// since stock on a robot is tracked separately: it's on hand but not available.
const isSplitByLocation = computed(() =>
    props.form.storage_location_ids.length >= 2 || props.form.storage_location_ids.some(isLocationRobot)
);

// Keep quantity_split_by_location and the total quantity_on_hand (the sum of every location,
// robots included) in sync with the per-location quantity inputs. Runs immediately (not just
// on change) so that opening Edit on an already-split item recomputes the authoritative on-hand
// figure from the current per-location quantities right away.
let wasSplit: boolean | null = null;
watch(
    () => [props.form.storage_location_ids, props.form.storage_location_quantities] as const,
    ([ids, quantities]) => {
        const split = ids.length >= 2 || ids.some(isLocationRobot);
        props.form.quantity_split_by_location = split;

        // When an unsplit item starts being split (a second location or a robot is tagged),
        // its per-location quantities are all still 0. Seed the stock it already has into
        // one location first, so the computed total doesn't wipe it to 0. Prefer a
        // location that was already tagged, and a non-robot one.
        if (split && wasSplit === false) {
            const current = Number(props.form.quantity_on_hand) || 0;
            const perLocation = quantities as Record<number, number>;
            const allZero = ids.every(id => !(Number(perLocation[id]) || 0));
            if (current > 0 && allZero && ids.length > 0) {
                const seedId = ids.find(id => !isLocationRobot(id)) ?? ids[0];
                perLocation[seedId] = current;
            }
        }
        wasSplit = split;

        if (split) {
            const sum = ids
                .reduce((total, id) => total + (Number((quantities as Record<number, number>)[id]) || 0), 0);
            props.form.quantity_on_hand = sum;
        }
    },
    { deep: true, immediate: true },
);
</script>

<template>
    <div class="p-6 space-y-6">
        <div class="grid grid-cols-1 gap-6 sm:grid-cols-2">
            <div>
                <InputLabel for="name" value="Name" />
                <TextInput id="name" v-model="form.name" type="text" class="mt-1 block w-full" required autofocus />
                <InputError :message="formError('name')" class="mt-2" />
            </div>

            <div>
                <InputLabel for="sku" value="SKU (Optional)" />
                <TextInput id="sku" v-model="form.sku" type="text" class="mt-1 block w-full" />
                <InputError :message="formError('sku')" class="mt-2" />
            </div>

            <div>
                <InputLabel for="price" value="Price (Optional)" />
                <TextInput id="price" v-model="form.price" type="number" step="0.01" min="0" class="mt-1 block w-full" placeholder="0.00" />
                <InputError :message="formError('price')" class="mt-2" />
                <p class="mt-1 text-xs text-gray-500">Transfer price charged to other locations</p>
            </div>

            <div>
                <InputLabel for="cost" value="Cost (Optional)" />
                <TextInput id="cost" v-model="form.cost" type="number" step="0.01" min="0" class="mt-1 block w-full" placeholder="0.00" />
                <InputError :message="formError('cost')" class="mt-2" />
                <p class="mt-1 text-xs text-gray-500">Purchase cost from vendors</p>
            </div>

            <div>
                <InputLabel for="quantity_on_hand" value="Quantity on Hand" />
                <TextInput
                    id="quantity_on_hand"
                    v-model="form.quantity_on_hand"
                    type="number"
                    class="mt-1 block w-full"
                    :disabled="isSplitByLocation"
                    required
                />
                <p v-if="isSplitByLocation" class="mt-1 text-xs text-gray-500">
                    Computed automatically from the quantities entered per storage location below. Quantity on robots counts as on hand but isn't available.
                </p>
                <InputError :message="formError('quantity_on_hand')" class="mt-2" />
            </div>

            <div>
                <InputLabel for="restock_threshold" value="Restock Threshold (Optional)" />
                <TextInput
                    id="restock_threshold"
                    v-model="form.restock_threshold"
                    type="number"
                    min="0"
                    class="mt-1 block w-full"
                    placeholder="Leave blank if not tracked"
                />
                <InputError :message="formError('restock_threshold')" class="mt-2" />
            </div>

            <div>
                <StorageLocationInput
                    :mode="storageLocationMode"
                    :storage-locations="storageLocations"
                    v-model:freeform-value="form.storage_location"
                    v-model:selected-ids="form.storage_location_ids"
                    v-model:quantities="form.storage_location_quantities"
                    v-model:thresholds="form.storage_location_thresholds"
                    :freeform-error="formError('storage_location')"
                    :hierarchy-error="formError('storage_location_ids')"
                    :quantities-error="formError('storage_location_quantities')"
                    :thresholds-error="formError('storage_location_thresholds')"
                    :cascade-selection="false"
                    :show-quantities="true"
                />
            </div>
        </div>

        <VendorAssociationList
            :associations="form.vendors"
            :form-errors="form.errors"
            :get-available-vendors="getAvailableVendors"
            :location-id="location.id"
            :can-create-vendor="canCreateVendor"
            :scraping-product="scrapingProduct"
            :max-vendor-rows="maxVendorRows"
            @add-vendor="onAddVendor"
            @remove-vendor="onRemoveVendor"
            @vendor-created="onVendorCreated"
            @product-link-input="onProductLinkInput"
        />

        <CategoryTreeSelect
            :categories="categories"
            v-model="form.category_ids"
            label="Categories (Optional)"
            :error="formError('category_ids')"
            :cascade-selection="true"
        />

        <div v-if="mergedCustomFields.length > 0" class="border-t pt-6">
            <h3 class="text-base font-medium text-gray-900 mb-4">Custom Fields</h3>
            <div class="grid grid-cols-1 gap-4 sm:grid-cols-2">
                <CustomFieldInput
                    v-for="field in mergedCustomFields"
                    :key="field.name"
                    :field="field"
                    v-model="form.custom_field_values[field.name]"
                    :error="formError(`custom_field_values.${field.name}`)"
                />
            </div>
        </div>

        <div>
            <InputLabel for="notes" value="Notes (Optional)" />
            <textarea
                id="notes"
                v-model="form.notes"
                class="mt-1 block w-full border-gray-300 focus:border-indigo-500 focus:ring-indigo-500 rounded-md shadow-sm"
                rows="3"
            ></textarea>
            <InputError :message="formError('notes')" class="mt-2" />
        </div>

        <div class="flex items-center">
            <Checkbox id="consumable" v-model:checked="form.consumable" />
            <InputLabel for="consumable" value="Consumable Item" class="ml-2" />
        </div>

        <slot name="actions" />
    </div>
</template>
