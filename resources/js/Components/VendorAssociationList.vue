<script setup lang="ts">
import SecondaryButton from '@/Components/SecondaryButton.vue';
import InputLabel from '@/Components/InputLabel.vue';
import TextInput from '@/Components/TextInput.vue';
import InputError from '@/Components/InputError.vue';
import VendorPreferenceButtons, { type PreferenceValue } from '@/Components/VendorPreferenceButtons.vue';
import VendorSelectWithCreate from '@/Components/VendorSelectWithCreate.vue';
import type { ItemFormVendorAssociation, ItemFormVendorLike } from '@/composables/useItemForm';

const props = defineProps<{
    associations: ItemFormVendorAssociation[];
    /** Inertia / form validation errors */
    formErrors: Record<string, unknown>;
    getAvailableVendors: (currentIndex: number) => ItemFormVendorLike[];
    locationId: number;
    canCreateVendor: boolean;
    scrapingProduct: boolean;
    maxVendorRows: number;
}>();

const emit = defineEmits<{
    'add-vendor': [];
    'remove-vendor': [index: number];
    'vendor-created': [vendor: ItemFormVendorLike];
    'product-link-input': [index: number];
}>();

function vendorIdError(index: number): string | undefined {
    const key = `vendors.${index}.vendor_id`;
    return (props.formErrors as Record<string, string | undefined>)[key];
}
</script>

<template>
    <div class="border-t pt-6">
        <div class="flex items-center justify-between mb-4">
            <InputLabel value="Vendors (Optional)" class="text-base font-medium" />
            <SecondaryButton
                type="button"
                :disabled="associations.length >= maxVendorRows"
                @click="emit('add-vendor')"
            >
                + Add Vendor
            </SecondaryButton>
        </div>
        <InputError :message="(formErrors as any).vendors" class="mt-2" />

        <div v-if="associations.length === 0" class="text-sm text-gray-500 italic">
            No vendors added. Click "Add Vendor" to associate vendors with this item.
        </div>

        <div
            v-for="(vendorAssoc, index) in associations"
            :key="index"
            class="mb-3 p-3 border rounded-lg bg-gray-50"
        >
            <div class="flex flex-wrap items-end gap-2">
                <div class="flex-1 min-w-[150px]">
                    <InputLabel :for="`vendor_${index}`" value="Vendor" class="text-xs" />
                    <VendorSelectWithCreate
                        :id="`vendor_${index}`"
                        v-model="vendorAssoc.vendor_id"
                        :vendors="getAvailableVendors(index)"
                        :location-id="locationId"
                        :can-create-vendor="canCreateVendor"
                        :required="true"
                        select-class="mt-1 block w-full text-sm border-gray-500 focus:border-brand-500 focus:ring-brand-500 rounded-md shadow-sm"
                        @vendor-created="v => emit('vendor-created', v)"
                    />
                    <InputError :message="vendorIdError(index)" class="mt-1 text-xs" />
                </div>
                <div class="w-32">
                    <InputLabel :for="`item_number_${index}`" value="Item #" class="text-xs" />
                    <TextInput
                        :id="`item_number_${index}`"
                        v-model="vendorAssoc.item_number"
                        type="text"
                        class="mt-1 block w-full text-sm"
                        placeholder="Item #"
                    />
                    <InputError
                        :message="(formErrors as any)[`vendors.${index}.item_number`]"
                        class="mt-1 text-xs"
                    />
                </div>
                <div class="w-32">
                    <InputLabel :for="`vendor_sku_${index}`" value="Vendor SKU" class="text-xs" />
                    <TextInput
                        :id="`vendor_sku_${index}`"
                        v-model="vendorAssoc.vendor_sku"
                        type="text"
                        class="mt-1 block w-full text-sm"
                        placeholder="SKU"
                    />
                    <InputError
                        :message="(formErrors as any)[`vendors.${index}.vendor_sku`]"
                        class="mt-1 text-xs"
                    />
                </div>
                <div class="w-20">
                    <InputLabel :for="`pack_size_${index}`" value="Pack size" class="text-xs" />
                    <TextInput
                        :id="`pack_size_${index}`"
                        v-model="vendorAssoc.pack_size"
                        type="number"
                        min="1"
                        step="1"
                        class="mt-1 block w-full text-sm"
                        placeholder="1"
                        title="How many units come in what you order from this vendor. Use 1 if it's sold individually. If the product link or SKU points at a pack option (e.g. &quot;Pack of 100&quot;), enter that option's count."
                    />
                    <InputError
                        :message="(formErrors as any)[`vendors.${index}.pack_size`]"
                        class="mt-1 text-xs"
                    />
                </div>
                <div class="flex-1 min-w-[120px]">
                    <div class="flex items-center gap-2">
                        <InputLabel :for="`product_link_${index}`" value="Link" class="text-xs" />
                        <svg
                            v-if="scrapingProduct"
                            class="animate-spin h-3 w-3 text-link"
                            xmlns="http://www.w3.org/2000/svg"
                            fill="none"
                            viewBox="0 0 24 24"
                        >
                            <circle
                                class="opacity-25"
                                cx="12"
                                cy="12"
                                r="10"
                                stroke="currentColor"
                                stroke-width="4"
                            />
                            <path
                                class="opacity-75"
                                fill="currentColor"
                                d="M4 12a8 8 0 018-8V0C5.373 0 0 5.373 0 12h4zm2 5.291A7.962 7.962 0 014 12H0c0 3.042 1.135 5.824 3 7.938l3-2.647z"
                            />
                        </svg>
                    </div>
                    <TextInput
                        :id="`product_link_${index}`"
                        v-model="vendorAssoc.product_link"
                        type="url"
                        class="mt-1 block w-full text-sm"
                        placeholder="https://..."
                        @input="emit('product-link-input', index)"
                    />
                    <InputError
                        :message="(formErrors as any)[`vendors.${index}.product_link`]"
                        class="mt-1 text-xs"
                    />
                </div>
                <div class="flex-shrink-0">
                    <InputLabel value="Pref" class="text-xs" />
                    <div class="mt-1">
                        <VendorPreferenceButtons
                            :model-value="vendorAssoc.preference as PreferenceValue"
                            @update:model-value="v => (vendorAssoc.preference = v)"
                        />
                    </div>
                </div>
                <div class="flex-shrink-0">
                    <button
                        type="button"
                        class="p-2 text-red-fg hover:text-red-800 hover:bg-red-50 rounded-md transition-colors"
                        title="Remove vendor"
                        @click="emit('remove-vendor', index)"
                    >
                        <svg class="h-5 w-5" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                            <path
                                stroke-linecap="round"
                                stroke-linejoin="round"
                                stroke-width="2"
                                d="M19 7l-.867 12.142A2 2 0 0116.138 21H7.862a2 2 0 01-1.995-1.858L5 7m5 4v6m4-6v6m1-10V4a1 1 0 00-1-1h-4a1 1 0 00-1 1v3M4 7h16"
                            />
                        </svg>
                    </button>
                </div>
            </div>
        </div>
    </div>
</template>
