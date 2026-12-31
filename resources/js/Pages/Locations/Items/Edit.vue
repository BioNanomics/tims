<script setup lang="ts">
import { computed, nextTick, ref, toRef } from 'vue';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import { Head, Link, useForm, router } from '@inertiajs/vue3';
import BackButton from '@/Components/BackButton.vue';
import PrimaryButton from '@/Components/PrimaryButton.vue';
import SecondaryButton from '@/Components/SecondaryButton.vue';
import DangerButton from '@/Components/DangerButton.vue';
import Modal from '@/Components/Modal.vue';
import ItemFormBody from '@/Components/ItemFormBody.vue';
import { type CategoryWithHierarchy } from '@/Components/CategoryTreeSelect.vue';
import { type StorageLocationNode } from '@/Components/StorageLocationInput.vue';
import { transformItemCustomFieldValuesForForm } from '@/composables/useItemEditCustomFieldValues';
import { useItemFormScrapeAndCustomFields, type ItemFormVendorLike } from '@/composables/useItemForm';
import { useVendorAssociations } from '@/composables/useVendorAssociations';
import { unitPriceInput } from '@/Utils/currencyUtils';

interface Vendor {
    id: number;
    name: string;
    is_global: boolean;
    website?: string | null;
    pivot?: {
        item_number: string | null;
        vendor_sku: string | null;
        pack_size?: number | null;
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
    quantity_split_by_location: boolean;
    storage_locations?: Array<{ id: number; pivot?: { quantity: number; restock_threshold: number | null } }>;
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
    pack_size: v.pivot?.pack_size ?? 1,
    product_link: v.pivot?.product_link || '',
    preference: v.pivot?.preference || '',
}));

const initialStorageLocationQuantities: Record<number, number> = {};
const initialStorageLocationThresholds: Record<number, number | null> = {};
for (const loc of props.item.storage_locations || []) {
    initialStorageLocationQuantities[loc.id] = loc.pivot?.quantity ?? 0;
    initialStorageLocationThresholds[loc.id] = loc.pivot?.restock_threshold ?? null;
}

const form = useForm({
    name: props.item.name,
    sku: props.item.sku || '',
    price: unitPriceInput(props.item.price),
    cost: unitPriceInput(props.item.cost),
    quantity_on_hand: props.item.quantity_on_hand,
    restock_threshold: props.item.restock_threshold ?? '',
    consumable: props.item.consumable,
    notes: props.item.notes || '',
    storage_location: props.item.storage_location || '',
    storage_location_ids: props.selectedStorageLocationIds || [] as number[],
    quantity_split_by_location: props.item.quantity_split_by_location ?? false,
    storage_location_quantities: initialStorageLocationQuantities,
    storage_location_thresholds: initialStorageLocationThresholds,
    category_ids: props.item.categories?.map(c => c.id) || [] as number[],
    vendors: initialVendors,
    custom_field_values: transformItemCustomFieldValuesForForm(props.categories, props.item.custom_field_values),
    // Asked for only when a pack size is set on an item that already has stock (see the server's
    // validatePackSizeKeepsUnits): confirms the stock count is single units, not packs.
    pack_size_units_confirmed: false,
});

const showPackSizeConfirmation = ref(false);
const packSizeConfirmation = ref<HTMLElement | null>(null);
const packSizeMessage = ref('');
const updateButton = ref<InstanceType<typeof PrimaryButton> | null>(null);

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
    // Only this save's error counts: a server error or lost connection leaves form.errors as it was.
    let message: string | undefined;

    form.patch(route('locations.items.update', [props.location.id, props.item.id]) + `?returnUrl=${encodeURIComponent(props.returnUrl)}`, {
        // Other errors scroll to the top as usual; the dialog should close back to where the user was.
        preserveScroll: (page) => Boolean(page.props.errors?.pack_size_units_confirmed),
        onError: (errors) => {
            message = errors.pack_size_units_confirmed;
        },
        onFinish: async () => {
            if (!message) {
                // Saved, or failed in a way that the dialog would hide.
                showPackSizeConfirmation.value = false;
                return;
            }
            // The button lost focus while it was disabled. Closing the dialog returns focus to
            // whatever had it when the dialog opened, so put it back first.
            await nextTick();
            updateButton.value?.$el.focus({ preventScroll: true });
            packSizeMessage.value = message;
            showPackSizeConfirmation.value = true;
            await nextTick();
            packSizeConfirmation.value?.focus();
        },
    });
};

const confirmPackSizeAndSave = () => {
    form.pack_size_units_confirmed = true;
    submit();
    // The request has its own copy of the data. If this save fails for another reason, the count
    // may change before the next one, so that one has to ask again.
    form.pack_size_units_confirmed = false;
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
                <div class="overflow-hidden bg-surface shadow-sm sm:rounded-lg">
                    <form @submit.prevent="submit">
                        <ItemFormBody
                            :form="form"
                            :location="location"
                            :categories="categories"
                            :storage-locations="storageLocations"
                            :storage-location-mode="storageLocationMode"
                            :can-create-vendor="canCreateVendor"
                            :merged-custom-fields="mergedCustomFields"
                            :scraping-product="scrapingProduct"
                            :max-vendor-rows="maxVendorRows"
                            :get-available-vendors="getAvailableVendors"
                            :on-add-vendor="addVendor"
                            :on-remove-vendor="removeVendor"
                            :on-vendor-created="handleVendorCreated"
                            :on-product-link-input="handleProductLinkInput"
                        >
                            <template #actions>
                                <div class="flex items-center justify-between">
                                    <div class="flex items-center gap-4">
                                        <Link :href="returnUrl">
                                            <SecondaryButton type="button">Cancel</SecondaryButton>
                                        </Link>
                                        <PrimaryButton ref="updateButton" :disabled="form.processing">Update Item</PrimaryButton>
                                    </div>
                                    <DangerButton type="button" @click="deleteItem">Delete</DangerButton>
                                </div>
                            </template>
                        </ItemFormBody>
                    </form>
                </div>
            </div>
        </div>

        <Modal :show="showPackSizeConfirmation" max-width="lg" :closeable="!form.processing" @close="showPackSizeConfirmation = false">
            <div
                ref="packSizeConfirmation"
                role="alertdialog"
                aria-modal="true"
                aria-labelledby="pack-size-confirmation-title"
                aria-describedby="pack-size-confirmation-message"
                tabindex="-1"
                class="p-4 focus:outline-none md:p-6"
            >
                <h2 id="pack-size-confirmation-title" class="mb-2 text-lg font-medium text-gray-900">
                    Your changes haven't been saved yet
                </h2>
                <p id="pack-size-confirmation-message" class="mb-4 text-sm text-gray-600">
                    {{ packSizeMessage }}
                </p>
                <div class="flex flex-col justify-between gap-3 sm:flex-row">
                    <PrimaryButton type="button" :disabled="form.processing" @click="confirmPackSizeAndSave">
                        Confirm single units and save
                    </PrimaryButton>
                    <SecondaryButton type="button" class="justify-center" :disabled="form.processing" @click="showPackSizeConfirmation = false">
                        Keep editing
                    </SecondaryButton>
                </div>
            </div>
        </Modal>
    </AuthenticatedLayout>
</template>

