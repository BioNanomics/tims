<script setup lang="ts">
import { computed, ref, toRef } from 'vue';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import { Head, Link, useForm } from '@inertiajs/vue3';
import BackButton from '@/Components/BackButton.vue';
import PrimaryButton from '@/Components/PrimaryButton.vue';
import SecondaryButton from '@/Components/SecondaryButton.vue';
import ItemFormBody from '@/Components/ItemFormBody.vue';
import { type CategoryWithHierarchy } from '@/Components/CategoryTreeSelect.vue';
import { type StorageLocationNode } from '@/Components/StorageLocationInput.vue';
import { useItemFormScrapeAndCustomFields, type ItemFormVendorLike } from '@/composables/useItemForm';
import { useVendorAssociations } from '@/composables/useVendorAssociations';

interface Location {
    id: number;
    name: string;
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

const props = defineProps<{
    location: Location;
    vendors: ItemFormVendorLike[];
    categories: Category[];
    storageLocations: StorageLocationNode[];
    storageLocationMode: 'freeform' | 'hierarchy' | 'both';
    canCreateVendor: boolean;
    returnUrl: string;
}>();

const localVendors = ref<ItemFormVendorLike[]>([...props.vendors]);

const form = useForm({
    name: '',
    sku: '',
    price: '',
    cost: '',
    quantity_on_hand: '',
    restock_threshold: '',
    consumable: true,
    notes: '',
    storage_location: '',
    storage_location_ids: [] as number[],
    category_ids: [] as number[],
    vendors: [],
    custom_field_values: {} as Record<string, any>,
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
    form.post(route('locations.items.store', props.location.id) + `?returnUrl=${encodeURIComponent(props.returnUrl)}`);
};
</script>

<template>
    <Head :title="`Create Item - ${location.name}`" />

    <AuthenticatedLayout>
        <template #header>
            <div class="flex items-center gap-4">
                <BackButton :href="route('locations.items.index', location.id)" aria-label="Back to items" />
                <h2 class="text-xl font-semibold leading-tight text-gray-800">Create Item</h2>
            </div>
        </template>

        <div class="py-12">
            <div class="mx-auto max-w-2xl sm:px-6 lg:px-8">
                <div class="overflow-hidden bg-white shadow-sm sm:rounded-lg">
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
                                <div class="flex items-center gap-4">
                                    <Link :href="route('locations.items.index', location.id)">
                                        <SecondaryButton type="button">Cancel</SecondaryButton>
                                    </Link>
                                    <PrimaryButton :disabled="form.processing">Create Item</PrimaryButton>
                                </div>
                            </template>
                        </ItemFormBody>
                    </form>
                </div>
            </div>
        </div>
    </AuthenticatedLayout>
</template>

