<script setup lang="ts">
import { computed, ref, toRef } from 'vue';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import { Head, Link, useForm, router } from '@inertiajs/vue3';
import BackButton from '@/Components/BackButton.vue';
import PrimaryButton from '@/Components/PrimaryButton.vue';
import SecondaryButton from '@/Components/SecondaryButton.vue';
import DangerButton from '@/Components/DangerButton.vue';
import InputLabel from '@/Components/InputLabel.vue';
import TextInput from '@/Components/TextInput.vue';
import InputError from '@/Components/InputError.vue';
import Checkbox from '@/Components/Checkbox.vue';
import CustomFieldInput, { type CustomFieldDefinition } from '@/Components/CustomFieldInput.vue';
import CategoryTreeSelect, { type CategoryWithHierarchy } from '@/Components/CategoryTreeSelect.vue';
import StorageLocationInput, { type StorageLocationNode } from '@/Components/StorageLocationInput.vue';
import VendorAssociationList from '@/Components/VendorAssociationList.vue';
import { decimalToFraction } from '@/Utils/fractionUtils';
import { useItemFormScrapeAndCustomFields, type ItemFormVendorLike } from '@/composables/useItemForm';
import { useVendorAssociations } from '@/composables/useVendorAssociations';

interface Vendor {
    id: number;
    name: string;
    is_global: boolean;
    website?: string | null;
    pivot?: {
        item_number: string | null;
        vendor_sku: string | null;
        product_link: string | null;
        preference: 'preferred' | 'discouraged' | null;
    };
}

interface CustomField {
    name: string;
    type: 'text' | 'number' | 'select' | 'multiselect' | 'date' | 'boolean';
    required: boolean;
    options: string[];
    sort_order?: number;
}

interface Category extends CategoryWithHierarchy {
    custom_fields: CustomField[] | null;
}

interface Item {
    id: number;
    name: string;
    sku: string | null;
    price: number | null;
    cost: number | null;
    quantity_on_hand: number;
    restock_threshold: number | null;
    consumable: boolean;
    notes: string | null;
    storage_location: string | null;
    storage_location_id: number | null;
    categories: Category[];
    vendors: Vendor[];
    custom_field_values: Record<string, any> | null;
}

interface Location {
    id: number;
    name: string;
}

const props = defineProps<{
    location: Location;
    item: Item;
    vendors: ItemFormVendorLike[];
    categories: Category[];
    storageLocations: StorageLocationNode[];
    storageLocationMode: 'freeform' | 'hierarchy' | 'both';
    selectedStorageLocationIds: number[];
    canCreateVendor: boolean;
    returnUrl: string;
}>();

const localVendors = ref<ItemFormVendorLike[]>([...props.vendors]);

// Transform existing vendors to the form format
const initialVendors = (props.item.vendors || []).map(v => ({
    vendor_id: v.id,
    item_number: v.pivot?.item_number || '',
    vendor_sku: v.pivot?.vendor_sku || '',
    product_link: v.pivot?.product_link || '',
    preference: v.pivot?.preference || '',
}));

// Helper function to normalize boolean values (matches backend logic)
const parseBooleanValue = (value: any): boolean => {
    if (typeof value === 'boolean') {
        return value;
    }
    if (value === null || value === undefined) {
        return false;
    }
    if (typeof value === 'string') {
        const lower = value.toLowerCase().trim();
        const falseValues = ['false', '0', 'no', 'n', ''];
        return !falseValues.includes(lower);
    }
    if (typeof value === 'number') {
        return value !== 0;
    }
    return !!value;
};

// Transform custom field values for backward compatibility
// Old imports stored multiselect as comma-separated strings, new imports store as arrays
const transformedCustomFieldValues = () => {
    const values = props.item.custom_field_values || {};
    const transformed: Record<string, any> = {};

    // Get all custom field definitions from all categories
    const allCustomFields = new Map<string, CustomFieldDefinition>();
    props.categories.forEach(cat => {
        if (cat.custom_fields && Array.isArray(cat.custom_fields)) {
            cat.custom_fields.forEach(field => {
                allCustomFields.set(field.name, field);
            });
        }
    });

    // Transform each value based on its field type
    Object.entries(values).forEach(([key, value]) => {
        const fieldDef = allCustomFields.get(key);
        if (fieldDef?.type === 'multiselect' && typeof value === 'string') {
            // Convert old comma-separated string to array
            transformed[key] = value.split(',').map(v => v.trim()).filter(v => v !== '');
        } else if (fieldDef?.type === 'number' && typeof value === 'number') {
            // Convert decimal to fraction for better UX (e.g., 0.75 -> "3/4")
            transformed[key] = decimalToFraction(value);
        } else if (fieldDef?.type === 'boolean') {
            // Normalize boolean values to actual booleans
            transformed[key] = parseBooleanValue(value);
        } else {
            transformed[key] = value;
        }
    });

    return transformed;
};

const form = useForm({
    name: props.item.name,
    sku: props.item.sku || '',
    price: props.item.price ?? '',
    cost: props.item.cost ?? '',
    quantity_on_hand: props.item.quantity_on_hand,
    restock_threshold: props.item.restock_threshold ?? '',
    consumable: props.item.consumable,
    notes: props.item.notes || '',
    storage_location: props.item.storage_location || '',
    storage_location_ids: props.selectedStorageLocationIds || [] as number[],
    category_ids: props.item.categories?.map(c => c.id) || [] as number[],
    vendors: initialVendors,
    custom_field_values: transformedCustomFieldValues(),
});

const categoriesRef = toRef(props, 'categories');

const { mergedCustomFields, scrapingProduct, handleProductLinkInput } = useItemFormScrapeAndCustomFields({
    form,
    categories: categoriesRef,
    localVendors,
    locationId: props.location.id,
});

const { addVendor, removeVendor, getAvailableVendors, handleVendorCreated } = useVendorAssociations(form, localVendors);

const maxVendorRows = computed(() => localVendors.value.length);

const submit = () => {
    form.patch(route('locations.items.update', [props.location.id, props.item.id]) + `?returnUrl=${encodeURIComponent(props.returnUrl)}`);
};

const deleteItem = () => {
    if (confirm('Are you sure you want to delete this item?')) {
        router.delete(route('locations.items.destroy', [props.location.id, props.item.id]));
    }
};
</script>

<template>
    <Head :title="`Edit ${item.name} - ${location.name}`" />

    <AuthenticatedLayout>
        <template #header>
            <div class="flex items-center gap-4">
                <BackButton :href="returnUrl" aria-label="Back to item details" />
                <h2 class="text-xl font-semibold leading-tight text-gray-800">Edit {{ item.name }}</h2>
            </div>
        </template>

        <div class="py-12">
            <div class="mx-auto max-w-2xl sm:px-6 lg:px-8">
                <div class="overflow-hidden bg-white shadow-sm sm:rounded-lg">
                    <form @submit.prevent="submit" class="p-6 space-y-6">
                        <div class="grid grid-cols-1 gap-6 sm:grid-cols-2">
                            <div>
                                <InputLabel for="name" value="Name" />
                                <TextInput id="name" v-model="form.name" type="text" class="mt-1 block w-full" required autofocus />
                                <InputError :message="form.errors.name" class="mt-2" />
                            </div>

                            <div>
                                <InputLabel for="sku" value="SKU (Optional)" />
                                <TextInput id="sku" v-model="form.sku" type="text" class="mt-1 block w-full" />
                                <InputError :message="form.errors.sku" class="mt-2" />
                            </div>

                            <div>
                                <InputLabel for="price" value="Price (Optional)" />
                                <TextInput id="price" v-model="form.price" type="number" step="0.01" min="0" class="mt-1 block w-full" placeholder="0.00" />
                                <InputError :message="form.errors.price" class="mt-2" />
                                <p class="mt-1 text-xs text-gray-500">Transfer price charged to other locations</p>
                            </div>

                            <div>
                                <InputLabel for="cost" value="Cost (Optional)" />
                                <TextInput id="cost" v-model="form.cost" type="number" step="0.01" min="0" class="mt-1 block w-full" placeholder="0.00" />
                                <InputError :message="form.errors.cost" class="mt-2" />
                                <p class="mt-1 text-xs text-gray-500">Purchase cost from vendors</p>
                            </div>

                            <div>
                                <InputLabel for="quantity_on_hand" value="Quantity on Hand" />
                                <TextInput id="quantity_on_hand" v-model="form.quantity_on_hand" type="number" class="mt-1 block w-full" required />
                                <InputError :message="form.errors.quantity_on_hand" class="mt-2" />
                            </div>

                            <div>
                                <InputLabel for="restock_threshold" value="Restock Threshold (Optional)" />
                                <TextInput id="restock_threshold" v-model="form.restock_threshold" type="number" min="0" class="mt-1 block w-full" placeholder="Leave blank if not tracked" />
                                <InputError :message="form.errors.restock_threshold" class="mt-2" />
                            </div>

                            <div>
                                <StorageLocationInput
                                    :mode="storageLocationMode"
                                    :storage-locations="storageLocations"
                                    v-model:freeform-value="form.storage_location"
                                    v-model:selected-ids="form.storage_location_ids"
                                    :freeform-error="form.errors.storage_location"
                                    :hierarchy-error="form.errors.storage_location_ids"
                                    :cascade-selection="true"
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
                            @add-vendor="addVendor"
                            @remove-vendor="removeVendor"
                            @vendor-created="handleVendorCreated"
                            @product-link-input="handleProductLinkInput"
                        />

                        <CategoryTreeSelect
                            :categories="categories"
                            v-model="form.category_ids"
                            label="Categories (Optional)"
                            :error="form.errors.category_ids"
                            :cascade-selection="true"
                        />

                        <!-- Dynamic Custom Fields from Categories -->
                        <div v-if="mergedCustomFields.length > 0" class="border-t pt-6">
                            <h3 class="text-base font-medium text-gray-900 mb-4">Custom Fields</h3>
                            <div class="grid grid-cols-1 gap-4 sm:grid-cols-2">
                                <CustomFieldInput
                                    v-for="field in mergedCustomFields"
                                    :key="field.name"
                                    :field="field"
                                    v-model="form.custom_field_values[field.name]"
                                    :error="(form.errors as any)[`custom_field_values.${field.name}`]"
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
                            <InputError :message="form.errors.notes" class="mt-2" />
                        </div>

                        <div class="flex items-center">
                            <Checkbox id="consumable" v-model:checked="form.consumable" />
                            <InputLabel for="consumable" value="Consumable Item" class="ml-2" />
                        </div>

                        <div class="flex items-center justify-between">
                            <div class="flex items-center gap-4">
                                <Link :href="returnUrl">
                                    <SecondaryButton type="button">Cancel</SecondaryButton>
                                </Link>
                                <PrimaryButton :disabled="form.processing">Update Item</PrimaryButton>
                            </div>
                            <DangerButton type="button" @click="deleteItem">Delete</DangerButton>
                        </div>
                    </form>
                </div>
            </div>
        </div>
    </AuthenticatedLayout>
</template>

