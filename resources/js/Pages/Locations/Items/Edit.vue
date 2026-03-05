<script setup lang="ts">
import { computed, nextTick, ref, watch } from 'vue';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import { Head, useForm, router } from '@inertiajs/vue3';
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
import VendorPreferenceButtons from '@/Components/VendorPreferenceButtons.vue';
import StorageLocationInput, { type StorageLocationNode } from '@/Components/StorageLocationInput.vue';
import VendorSelectWithCreate from '@/Components/VendorSelectWithCreate.vue';
import { parseVendorUrl } from '@/Utils/vendorUrlParser';
import { decimalToFraction } from '@/Utils/fractionUtils';
import { useProductScraper, type ProductData } from '@/composables/useProductScraper';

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

interface VendorAssociation {
    vendor_id: number | '';
    item_number: string;
    vendor_sku: string;
    product_link: string;
    preference: 'preferred' | 'discouraged' | '';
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
    vendors: Vendor[];
    categories: Category[];
    storageLocations: StorageLocationNode[];
    storageLocationMode: 'freeform' | 'hierarchy' | 'both';
    selectedStorageLocationIds: number[];
    canCreateVendor: boolean;
    returnUrl: string;
}>();

// Local vendors list that can be updated when new vendors are created
const localVendors = ref<Vendor[]>([...props.vendors]);

// Product scraper composable
const { scrapeProduct, loading: scrapingProduct, error: scrapeError } = useProductScraper();

// Store last scraped data for category selection edge case
const lastScrapedData = ref<ProductData | null>(null);

// Transform existing vendors to the form format
const initialVendors: VendorAssociation[] = (props.item.vendors || []).map(v => ({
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

// Compute merged custom fields from all selected categories
const mergedCustomFields = computed(() => {
    const fieldsMap = new Map<string, CustomFieldDefinition>();
    let fieldIndex = 0;

    props.categories
        .filter(cat => form.category_ids.includes(cat.id))
        .forEach(cat => {
            if (cat.custom_fields && Array.isArray(cat.custom_fields)) {
                cat.custom_fields.forEach(field => {
                    // If field already exists, merge (keep the one with required=true if conflict)
                    const existing = fieldsMap.get(field.name);
                    // Use sort_order if set, otherwise use index-based order
                    const effectiveSortOrder = field.sort_order ?? (fieldIndex * 10);
                    if (existing) {
                        // Merge: keep required if either is required, merge options, use lower sort_order
                        fieldsMap.set(field.name, {
                            ...existing,
                            required: existing.required || field.required,
                            options: [...new Set([...(existing.options || []), ...(field.options || [])])],
                            sort_order: Math.min(existing.sort_order ?? 9999, effectiveSortOrder),
                            categoryName: existing.categoryName + ', ' + cat.name,
                        });
                    } else {
                        fieldsMap.set(field.name, {
                            ...field,
                            sort_order: effectiveSortOrder,
                            categoryName: cat.name,
                        });
                    }
                    fieldIndex++;
                });
            }
        });

    // Sort by sort_order (lower values first), then by name for stable ordering
    return Array.from(fieldsMap.values()).sort((a, b) => {
        const orderA = a.sort_order ?? 9999;
        const orderB = b.sort_order ?? 9999;
        if (orderA !== orderB) return orderA - orderB;
        return a.name.localeCompare(b.name);
    });
});

/**
 * Map scraped product data to custom fields
 */
const mapScrapedDataToCustomFields = (productData: ProductData, customFields: CustomFieldDefinition[]): Record<string, any> => {
    const mappedValues: Record<string, any> = {};

    // Create a searchable data structure from product data
    const searchableData: Record<string, any> = {
        ...productData,
    };

    // Add tags as individual searchable items
    if (productData.tags && Array.isArray(productData.tags)) {
        productData.tags.forEach(tag => {
            const tagLower = tag.toLowerCase();
            searchableData[tagLower] = tag;
        });
    }

    // Add options as searchable items
    if (productData.options && Array.isArray(productData.options)) {
        productData.options.forEach(option => {
            if (option.name && option.values) {
                searchableData[option.name.toLowerCase()] = option.values;
            }
        });
    }

    // Add variant data
    if (productData.variants && productData.variants.length > 0) {
        const firstVariant = productData.variants[0];
        if (firstVariant.weight !== null) {
            searchableData['weight'] = firstVariant.weight;
            searchableData['weight_unit'] = firstVariant.weight_unit;
        }
    }

    for (const field of customFields) {
        // Skip if field already has a value
        if (form.custom_field_values[field.name]) continue;

        const fieldNameLower = field.name.toLowerCase();
        let value: any = null;

        switch (field.type) {
            case 'text':
                // Look for exact or partial match in searchable data
                for (const [key, val] of Object.entries(searchableData)) {
                    if (key.includes(fieldNameLower) || fieldNameLower.includes(key)) {
                        if (typeof val === 'string') {
                            value = val;
                            break;
                        }
                    }
                }
                break;

            case 'number':
                // Look for numeric values
                for (const [key, val] of Object.entries(searchableData)) {
                    if (key.includes(fieldNameLower) || fieldNameLower.includes(key)) {
                        if (typeof val === 'number') {
                            value = val;
                            break;
                        } else if (typeof val === 'string') {
                            // Extract number from string (e.g., "12V" -> 12, "120 PSI" -> 120)
                            const match = val.match(/(\d+\.?\d*)/);
                            if (match) {
                                value = parseFloat(match[1]);
                                break;
                            }
                        }
                    }
                }
                break;

            case 'select':
                // Try to match against available options
                if (field.options && field.options.length > 0) {
                    for (const [key, val] of Object.entries(searchableData)) {
                        if (key.includes(fieldNameLower) || fieldNameLower.includes(key)) {
                            if (typeof val === 'string') {
                                // Check if value matches any option (case-insensitive)
                                const matchedOption = field.options.find(opt =>
                                    opt.toLowerCase() === val.toLowerCase()
                                );
                                if (matchedOption) {
                                    value = matchedOption;
                                    break;
                                }
                            } else if (Array.isArray(val)) {
                                // If it's an array, try to match the first value
                                const matchedOption = field.options.find(opt =>
                                    val.some(v => opt.toLowerCase() === v.toLowerCase())
                                );
                                if (matchedOption) {
                                    value = matchedOption;
                                    break;
                                }
                            }
                        }
                    }
                }
                break;

            case 'multiselect':
                // Try to match multiple values against available options
                if (field.options && field.options.length > 0) {
                    const matchedOptions: string[] = [];
                    for (const [key, val] of Object.entries(searchableData)) {
                        if (key.includes(fieldNameLower) || fieldNameLower.includes(key)) {
                            if (Array.isArray(val)) {
                                val.forEach(v => {
                                    const matchedOption = field.options!.find(opt =>
                                        opt.toLowerCase() === v.toLowerCase()
                                    );
                                    if (matchedOption && !matchedOptions.includes(matchedOption)) {
                                        matchedOptions.push(matchedOption);
                                    }
                                });
                            }
                        }
                    }
                    if (matchedOptions.length > 0) {
                        value = matchedOptions;
                    }
                }
                break;

            case 'boolean':
                // Look for boolean indicators
                for (const [key, val] of Object.entries(searchableData)) {
                    if (key.includes(fieldNameLower) || fieldNameLower.includes(key)) {
                        if (typeof val === 'boolean') {
                            value = val;
                            break;
                        } else if (typeof val === 'string') {
                            const valLower = val.toLowerCase();
                            if (['yes', 'true', '1', 'on'].includes(valLower)) {
                                value = true;
                                break;
                            } else if (['no', 'false', '0', 'off'].includes(valLower)) {
                                value = false;
                                break;
                            }
                        }
                        // Check if the field name appears in tags (e.g., "waterproof" tag)
                        if (productData.tags && productData.tags.some(tag =>
                            tag.toLowerCase().includes(fieldNameLower)
                        )) {
                            value = true;
                            break;
                        }
                    }
                }
                break;
        }

        if (value !== null) {
            mappedValues[field.name] = value;
        }
    }

    return mappedValues;
};

const addVendor = () => {
    form.vendors.push({
        vendor_id: '',
        item_number: '',
        vendor_sku: '',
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
    return localVendors.value.filter(v => !selectedVendorIds.includes(v.id));
};

const handleVendorCreated = (vendor: Vendor) => {
    // Add the newly created vendor to the local vendors list
    localVendors.value.push(vendor);
};

/**
 * Handle paste event on product link field to auto-populate vendor and item number
 */
const handleProductLinkPaste = async (event: ClipboardEvent, index: number) => {
    // Mobile browsers often don't populate clipboardData; fall back to reading
    // the input's v-model value after the browser has inserted the pasted text.
    let pastedText = event.clipboardData?.getData('text')?.trim();
    if (!pastedText) {
        await nextTick();
        pastedText = form.vendors[index].product_link?.trim();
    }
    if (!pastedText) return;

    // Only process if it looks like a URL
    if (!pastedText.startsWith('http://') && !pastedText.startsWith('https://')) {
        return;
    }

    const result = parseVendorUrl(pastedText, localVendors.value);
    const vendorAssoc = form.vendors[index];

    // Auto-select vendor if matched and not already selected
    if (result.vendor && !vendorAssoc.vendor_id) {
        vendorAssoc.vendor_id = result.vendor.id;
    }

    // Auto-fill product number if extracted and field is empty
    if (result.productNumber && !vendorAssoc.item_number) {
        vendorAssoc.item_number = result.productNumber;
    }

    // Fetch product data from vendor website
    const productData = await scrapeProduct(pastedText, props.location.id);

    if (productData?.success && productData.data) {
        // Store scraped data for later use (if categories are selected after pasting)
        lastScrapedData.value = productData.data;

        // Auto-populate item name (only if empty)
        // If a specific variant is selected, append variant title to product name
        if (productData.data.name && !form.name) {
            if (productData.data.selected_variant_title) {
                form.name = `${productData.data.name} (${productData.data.selected_variant_title})`;
            } else {
                form.name = productData.data.name;
            }
        }

        // Auto-populate price (only if empty)
        if (productData.data.price !== null && !form.price) {
            form.price = productData.data.price.toString();
        }

        // Auto-populate cost (only if empty)
        if (productData.data.price !== null && !form.cost) {
            form.cost = productData.data.price.toString();
        }

        // Auto-populate item number from SKU if not already filled
        if (productData.data.sku && !vendorAssoc.item_number) {
            vendorAssoc.item_number = productData.data.sku;
        }

        // Auto-populate custom fields if categories are selected
        if (mergedCustomFields.value.length > 0) {
            const mappedValues = mapScrapedDataToCustomFields(productData.data, mergedCustomFields.value);
            Object.assign(form.custom_field_values, mappedValues);
        }
    }
};

// Watch for custom field changes and initialize boolean fields to false
watch(mergedCustomFields, (fields) => {
    fields.forEach(field => {
        if (field.type === 'boolean' && form.custom_field_values[field.name] === undefined) {
            form.custom_field_values[field.name] = false;
        }
    });
}, { immediate: true, deep: true });

// Watch for category changes to auto-populate custom fields if we have scraped data
watch(() => form.category_ids, () => {
    if (lastScrapedData.value && mergedCustomFields.value.length > 0) {
        const mappedValues = mapScrapedDataToCustomFields(lastScrapedData.value, mergedCustomFields.value);
        // Only populate fields that are still empty
        for (const [key, value] of Object.entries(mappedValues)) {
            if (!form.custom_field_values[key]) {
                form.custom_field_values[key] = value;
            }
        }
    }
}, { deep: true });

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

                        <!-- Vendors Section -->
                        <div class="border-t pt-6">
                            <div class="flex items-center justify-between mb-4">
                                <InputLabel value="Vendors (Optional)" class="text-base font-medium" />
                                <SecondaryButton type="button" @click="addVendor" :disabled="form.vendors.length >= localVendors.length">
                                    + Add Vendor
                                </SecondaryButton>
                            </div>
                            <InputError :message="form.errors.vendors" class="mt-2" />

                            <div v-if="form.vendors.length === 0" class="text-sm text-gray-500 italic">
                                No vendors added. Click "Add Vendor" to associate vendors with this item.
                            </div>

                            <div v-for="(vendorAssoc, index) in form.vendors" :key="index" class="mb-3 p-3 border rounded-lg bg-gray-50">
                                <div class="flex flex-wrap items-end gap-2">
                                    <!-- Vendor Select -->
                                    <div class="flex-1 min-w-[150px]">
                                        <InputLabel :for="`vendor_${index}`" value="Vendor" class="text-xs" />
                                        <VendorSelectWithCreate
                                            :id="`vendor_${index}`"
                                            v-model="vendorAssoc.vendor_id"
                                            :vendors="getAvailableVendors(index)"
                                            :location-id="location.id"
                                            :can-create-vendor="canCreateVendor"
                                            :required="true"
                                            select-class="mt-1 block w-full text-sm border-gray-300 focus:border-indigo-500 focus:ring-indigo-500 rounded-md shadow-sm"
                                            @vendor-created="handleVendorCreated"
                                        />
                                        <InputError :message="(form.errors as any)[`vendors.${index}.vendor_id`]" class="mt-1 text-xs" />
                                    </div>
                                    <!-- Item Number -->
                                    <div class="w-32">
                                        <InputLabel :for="`item_number_${index}`" value="Item #" class="text-xs" />
                                        <TextInput :id="`item_number_${index}`" v-model="vendorAssoc.item_number" type="text" class="mt-1 block w-full text-sm" placeholder="Item #" />
                                        <InputError :message="(form.errors as any)[`vendors.${index}.item_number`]" class="mt-1 text-xs" />
                                    </div>
                                    <!-- Vendor SKU -->
                                    <div class="w-32">
                                        <InputLabel :for="`vendor_sku_${index}`" value="Vendor SKU" class="text-xs" />
                                        <TextInput :id="`vendor_sku_${index}`" v-model="vendorAssoc.vendor_sku" type="text" class="mt-1 block w-full text-sm" placeholder="SKU" />
                                        <InputError :message="(form.errors as any)[`vendors.${index}.vendor_sku`]" class="mt-1 text-xs" />
                                    </div>
                                    <!-- Product Link -->
                                    <div class="flex-1 min-w-[120px]">
                                        <div class="flex items-center gap-2">
                                            <InputLabel :for="`product_link_${index}`" value="Link" class="text-xs" />
                                            <svg v-if="scrapingProduct" class="animate-spin h-3 w-3 text-indigo-600" xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24">
                                                <circle class="opacity-25" cx="12" cy="12" r="10" stroke="currentColor" stroke-width="4"></circle>
                                                <path class="opacity-75" fill="currentColor" d="M4 12a8 8 0 018-8V0C5.373 0 0 5.373 0 12h4zm2 5.291A7.962 7.962 0 014 12H0c0 3.042 1.135 5.824 3 7.938l3-2.647z"></path>
                                            </svg>
                                        </div>
                                        <TextInput
                                            :id="`product_link_${index}`"
                                            v-model="vendorAssoc.product_link"
                                            type="url"
                                            class="mt-1 block w-full text-sm"
                                            placeholder="https://..."
                                            @paste="handleProductLinkPaste($event, index)"
                                        />
                                        <InputError :message="(form.errors as any)[`vendors.${index}.product_link`]" class="mt-1 text-xs" />
                                    </div>
                                    <!-- Preference Buttons -->
                                    <div class="flex-shrink-0">
                                        <InputLabel value="Pref" class="text-xs" />
                                        <div class="mt-1">
                                            <VendorPreferenceButtons v-model="vendorAssoc.preference" />
                                        </div>
                                    </div>
                                    <!-- Remove Button -->
                                    <div class="flex-shrink-0">
                                        <button
                                            type="button"
                                            @click="removeVendor(index)"
                                            class="p-2 text-red-600 hover:text-red-800 hover:bg-red-50 rounded-md transition-colors"
                                            title="Remove vendor"
                                        >
                                            <svg class="h-5 w-5" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M19 7l-.867 12.142A2 2 0 0116.138 21H7.862a2 2 0 01-1.995-1.858L5 7m5 4v6m4-6v6m1-10V4a1 1 0 00-1-1h-4a1 1 0 00-1 1v3M4 7h16" />
                                            </svg>
                                        </button>
                                    </div>
                                </div>
                            </div>
                        </div>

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

