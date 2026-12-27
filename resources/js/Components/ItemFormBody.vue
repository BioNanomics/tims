<script setup lang="ts">
import { toRef } from 'vue';
import InputLabel from '@/Components/InputLabel.vue';
import TextInput from '@/Components/TextInput.vue';
import InputError from '@/Components/InputError.vue';
import Checkbox from '@/Components/Checkbox.vue';
import CustomFieldInput, { type CustomFieldDefinition } from '@/Components/CustomFieldInput.vue';
import CategoryTreeSelect, { type CategoryWithHierarchy } from '@/Components/CategoryTreeSelect.vue';
import StorageLocationInput, { type StorageLocationNode } from '@/Components/StorageLocationInput.vue';
import VendorAssociationList from '@/Components/VendorAssociationList.vue';
import type { ItemFormVendorAssociation, ItemFormVendorLike } from '@/composables/useItemForm';
import { useStorageLocationSplit } from '@/composables/useStorageLocationSplit';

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

const { isSplitByLocation, seededLocationPath } = useStorageLocationSplit(props.form, toRef(props, 'storageLocations'));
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
                <TextInput id="price" v-model="form.price" type="number" step="0.0001" min="0" class="mt-1 block w-full" placeholder="0.00" />
                <InputError :message="formError('price')" class="mt-2" />
                <p class="mt-1 text-xs text-gray-500">Transfer price charged to other locations</p>
            </div>

            <div>
                <InputLabel for="cost" value="Cost (Optional)" />
                <TextInput id="cost" v-model="form.cost" type="number" step="0.0001" min="0" class="mt-1 block w-full" placeholder="0.00" />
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
                <p v-if="seededLocationPath" class="mt-1 text-xs text-amber-700" data-testid="seeded-location-notice">
                    This item is tagged at {{ form.storage_location_ids.length }} storage locations, so its quantity is now tracked per location. All of its stock was put in {{ seededLocationPath }}. Change the quantities below, or untick locations it isn't in.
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
                class="mt-1 block w-full border-gray-500 focus:border-brand-500 focus:ring-brand-500 rounded-md shadow-sm"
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
