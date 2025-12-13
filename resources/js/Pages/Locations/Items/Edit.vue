<script setup lang="ts">
import { computed } from 'vue';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import { Head, Link, useForm, router } from '@inertiajs/vue3';
import PrimaryButton from '@/Components/PrimaryButton.vue';
import SecondaryButton from '@/Components/SecondaryButton.vue';
import DangerButton from '@/Components/DangerButton.vue';
import InputLabel from '@/Components/InputLabel.vue';
import TextInput from '@/Components/TextInput.vue';
import InputError from '@/Components/InputError.vue';
import Checkbox from '@/Components/Checkbox.vue';
import CustomFieldInput, { type CustomFieldDefinition } from '@/Components/CustomFieldInput.vue';
import CategoryTreeSelect, { type CategoryWithHierarchy } from '@/Components/CategoryTreeSelect.vue';

interface Vendor {
    id: number;
    name: string;
    is_global: boolean;
    pivot?: {
        item_number: string | null;
        product_link: string | null;
        preference: 'preferred' | 'discouraged' | null;
    };
}

interface CustomField {
    name: string;
    type: 'text' | 'number' | 'select' | 'multiselect' | 'date' | 'boolean';
    required: boolean;
    options: string[];
}

interface Category extends CategoryWithHierarchy {
    custom_fields: CustomField[] | null;
}

interface VendorAssociation {
    vendor_id: number | '';
    item_number: string;
    product_link: string;
    preference: 'preferred' | 'discouraged' | '';
}

interface Item {
    id: number;
    name: string;
    sku: string | null;
    price: number;
    quantity_on_hand: number;
    restock_threshold: number;
    consumable: boolean;
    notes: string | null;
    storage_location: string | null;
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
    vendors: Vendor[];
    categories: Category[];
}>();

// Transform existing vendors to the form format
const initialVendors: VendorAssociation[] = (props.item.vendors || []).map(v => ({
    vendor_id: v.id,
    item_number: v.pivot?.item_number || '',
    product_link: v.pivot?.product_link || '',
    preference: v.pivot?.preference || '',
}));

const form = useForm({
    name: props.item.name,
    sku: props.item.sku || '',
    price: props.item.price,
    quantity_on_hand: props.item.quantity_on_hand,
    restock_threshold: props.item.restock_threshold,
    consumable: props.item.consumable,
    notes: props.item.notes || '',
    storage_location: props.item.storage_location || '',
    category_ids: props.item.categories?.map(c => c.id) || [] as number[],
    vendors: initialVendors,
    custom_field_values: (props.item.custom_field_values || {}) as Record<string, any>,
});

// Compute merged custom fields from all selected categories
const mergedCustomFields = computed(() => {
    const fieldsMap = new Map<string, CustomFieldDefinition>();

    props.categories
        .filter(cat => form.category_ids.includes(cat.id))
        .forEach(cat => {
            if (cat.custom_fields && Array.isArray(cat.custom_fields)) {
                cat.custom_fields.forEach(field => {
                    // If field already exists, merge (keep the one with required=true if conflict)
                    const existing = fieldsMap.get(field.name);
                    if (existing) {
                        // Merge: keep required if either is required, merge options
                        fieldsMap.set(field.name, {
                            ...existing,
                            required: existing.required || field.required,
                            options: [...new Set([...(existing.options || []), ...(field.options || [])])],
                            categoryName: existing.categoryName + ', ' + cat.name,
                        });
                    } else {
                        fieldsMap.set(field.name, {
                            ...field,
                            categoryName: cat.name,
                        });
                    }
                });
            }
        });

    return Array.from(fieldsMap.values());
});

const addVendor = () => {
    form.vendors.push({
        vendor_id: '',
        item_number: '',
        product_link: '',
        preference: '',
    });
};

const removeVendor = (index: number) => {
    form.vendors.splice(index, 1);
};

const getAvailableVendors = (currentIndex: number) => {
    const selectedVendorIds = form.vendors
        .filter((_, index) => index !== currentIndex)
        .map(v => v.vendor_id)
        .filter(id => id !== '');
    return props.vendors.filter(v => !selectedVendorIds.includes(v.id));
};

const submit = () => {
    form.patch(route('locations.items.update', [props.location.id, props.item.id]));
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
                <Link :href="route('locations.items.show', [location.id, item.id])" class="text-gray-500 hover:text-gray-700">
                    <svg class="h-5 w-5" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M15 19l-7-7 7-7" />
                    </svg>
                </Link>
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
                                <InputLabel for="price" value="Price" />
                                <TextInput id="price" v-model="form.price" type="number" step="0.01" class="mt-1 block w-full" required />
                                <InputError :message="form.errors.price" class="mt-2" />
                            </div>

                            <div>
                                <InputLabel for="quantity_on_hand" value="Quantity on Hand" />
                                <TextInput id="quantity_on_hand" v-model="form.quantity_on_hand" type="number" class="mt-1 block w-full" required />
                                <InputError :message="form.errors.quantity_on_hand" class="mt-2" />
                            </div>

                            <div>
                                <InputLabel for="restock_threshold" value="Restock Threshold" />
                                <TextInput id="restock_threshold" v-model="form.restock_threshold" type="number" class="mt-1 block w-full" required />
                                <InputError :message="form.errors.restock_threshold" class="mt-2" />
                            </div>

                            <div>
                                <InputLabel for="storage_location" value="Storage Location (Optional)" />
                                <TextInput id="storage_location" v-model="form.storage_location" type="text" class="mt-1 block w-full" />
                                <InputError :message="form.errors.storage_location" class="mt-2" />
                            </div>

                        </div>

                        <!-- Vendors Section -->
                        <div class="border-t pt-6">
                            <div class="flex items-center justify-between mb-4">
                                <InputLabel value="Vendors (Optional)" class="text-base font-medium" />
                                <SecondaryButton type="button" @click="addVendor" :disabled="form.vendors.length >= vendors.length">
                                    + Add Vendor
                                </SecondaryButton>
                            </div>
                            <InputError :message="form.errors.vendors" class="mt-2" />

                            <div v-if="form.vendors.length === 0" class="text-sm text-gray-500 italic">
                                No vendors added. Click "Add Vendor" to associate vendors with this item.
                            </div>

                            <div v-for="(vendorAssoc, index) in form.vendors" :key="index" class="mb-4 p-4 border rounded-lg bg-gray-50">
                                <div class="flex items-start justify-between mb-3">
                                    <span class="text-sm font-medium text-gray-700">Vendor {{ index + 1 }}</span>
                                    <DangerButton type="button" @click="removeVendor(index)" class="text-xs py-1 px-2">
                                        Remove
                                    </DangerButton>
                                </div>
                                <div class="grid grid-cols-1 gap-4 sm:grid-cols-3">
                                    <div>
                                        <InputLabel :for="`vendor_${index}`" value="Vendor" />
                                        <select
                                            :id="`vendor_${index}`"
                                            v-model="vendorAssoc.vendor_id"
                                            class="mt-1 block w-full border-gray-300 focus:border-indigo-500 focus:ring-indigo-500 rounded-md shadow-sm"
                                            required
                                        >
                                            <option value="">Select a vendor...</option>
                                            <optgroup v-if="getAvailableVendors(index).filter(v => v.is_global).length > 0" label="Global Vendors">
                                                <option v-for="vendor in getAvailableVendors(index).filter(v => v.is_global)" :key="vendor.id" :value="vendor.id">
                                                    {{ vendor.name }}
                                                </option>
                                            </optgroup>
                                            <optgroup v-if="getAvailableVendors(index).filter(v => !v.is_global).length > 0" label="Local Vendors">
                                                <option v-for="vendor in getAvailableVendors(index).filter(v => !v.is_global)" :key="vendor.id" :value="vendor.id">
                                                    {{ vendor.name }}
                                                </option>
                                            </optgroup>
                                        </select>
                                        <InputError :message="(form.errors as any)[`vendors.${index}.vendor_id`]" class="mt-2" />
                                    </div>
                                    <div>
                                        <InputLabel :for="`item_number_${index}`" value="Item Number" />
                                        <TextInput :id="`item_number_${index}`" v-model="vendorAssoc.item_number" type="text" class="mt-1 block w-full" placeholder="Vendor's SKU/Part #" />
                                        <InputError :message="(form.errors as any)[`vendors.${index}.item_number`]" class="mt-2" />
                                    </div>
                                    <div>
                                        <InputLabel :for="`product_link_${index}`" value="Product Link" />
                                        <TextInput :id="`product_link_${index}`" v-model="vendorAssoc.product_link" type="url" class="mt-1 block w-full" placeholder="https://..." />
                                        <InputError :message="(form.errors as any)[`vendors.${index}.product_link`]" class="mt-2" />
                                    </div>
                                    <div>
                                        <InputLabel :for="`preference_${index}`" value="Preference" />
                                        <select
                                            :id="`preference_${index}`"
                                            v-model="vendorAssoc.preference"
                                            class="mt-1 block w-full border-gray-300 focus:border-indigo-500 focus:ring-indigo-500 rounded-md shadow-sm"
                                        >
                                            <option value="">Neutral</option>
                                            <option value="preferred">Preferred</option>
                                            <option value="discouraged">Discouraged</option>
                                        </select>
                                        <InputError :message="(form.errors as any)[`vendors.${index}.preference`]" class="mt-2" />
                                    </div>
                                </div>
                            </div>
                        </div>

                        <CategoryTreeSelect
                            :categories="categories"
                            v-model="form.category_ids"
                            label="Categories (Optional)"
                            :error="form.errors.category_ids"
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
                                <Link :href="route('locations.items.show', [location.id, item.id])">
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

