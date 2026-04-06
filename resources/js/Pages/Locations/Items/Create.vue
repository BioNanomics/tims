<script setup lang="ts">
import { computed, ref, toRef } from 'vue';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import { Head, Link, useForm } from '@inertiajs/vue3';
import BackButton from '@/Components/BackButton.vue';
import PrimaryButton from '@/Components/PrimaryButton.vue';
import SecondaryButton from '@/Components/SecondaryButton.vue';
import InputLabel from '@/Components/InputLabel.vue';
import TextInput from '@/Components/TextInput.vue';
import InputError from '@/Components/InputError.vue';
import Checkbox from '@/Components/Checkbox.vue';
import CustomFieldInput from '@/Components/CustomFieldInput.vue';
import CategoryTreeSelect, { type CategoryWithHierarchy } from '@/Components/CategoryTreeSelect.vue';
import StorageLocationInput, { type StorageLocationNode } from '@/Components/StorageLocationInput.vue';
import VendorAssociationList from '@/Components/VendorAssociationList.vue';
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

                        <div class="flex items-center gap-4">
                            <Link :href="route('locations.items.index', location.id)">
                                <SecondaryButton type="button">Cancel</SecondaryButton>
                            </Link>
                            <PrimaryButton :disabled="form.processing">Create Item</PrimaryButton>
                        </div>
                    </form>
                </div>
            </div>
        </div>
    </AuthenticatedLayout>
</template>

