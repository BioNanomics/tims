<script setup lang="ts">
import { computed, ref, toRef } from 'vue';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import { Head, Link, router, useForm } from '@inertiajs/vue3';
import axios from 'axios';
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
import SharedItemClonePanel from '@/Components/SharedItemClonePanel.vue';
import Modal from '@/Components/Modal.vue';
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

interface VendorAssociation {
    vendor_id: number | '';
    item_number: string;
    vendor_sku: string;
    product_link: string;
    preference: 'preferred' | 'discouraged' | '';
}

interface CloneSearchItem {
    id: number;
    location_id: number;
    name: string;
    sku: string | null;
    price?: number | string | null;
    cost?: number | string | null;
    notes?: string | null;
    consumable?: boolean;
    restock_threshold?: number | null;
    quantity_on_hand?: number | null;
    storage_location?: string | null;
    storage_location_ids?: number[] | null;
    category_ids?: number[] | null;
    custom_field_values?: Record<string, any> | null;
    vendor_id?: number | null;
    vendor_name?: string | null;
    item_number?: string | null;
    vendor_sku?: string | null;
    product_link?: string | null;
    vendor_associations?: Array<{
        vendor_id: number;
        vendor_name?: string | null;
        item_number?: string | null;
        vendor_sku?: string | null;
        product_link?: string | null;
        preference?: 'preferred' | 'discouraged' | null;
    }> | null;
}

interface DuplicateCandidate {
    id: number;
    name: string;
    sku: string | null;
    show_url: string;
    reasons: string[];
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
    vendors: [] as VendorAssociation[],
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
    if (form.processing) {
        return;
    }
    checkForDuplicatesAndSubmit();
};

const showDuplicateWarning = ref(false);
const duplicateCandidates = ref<DuplicateCandidate[]>([]);
const duplicateCheckLoading = ref(false);

const submitNow = () => {
    form.post(route('locations.items.store', props.location.id) + `?returnUrl=${encodeURIComponent(props.returnUrl)}`);
};

const checkForDuplicatesAndSubmit = async () => {
    const normalizedName = form.name.trim();
    if (normalizedName === '') {
        submitNow();
        return;
    }

    duplicateCheckLoading.value = true;
    try {
        const vendorItemNumbers = form.vendors
            .map((v) => (v.item_number ?? '').trim())
            .filter((v) => v !== '');

        const { data } = await axios.post(route('locations.items.duplicate-check', props.location.id), {
            name: normalizedName,
            sku: (form.sku ?? '').trim(),
            vendor_item_numbers: vendorItemNumbers,
        });

        const candidates: DuplicateCandidate[] = data.candidates ?? [];
        if (data.has_duplicates && candidates.length > 0) {
            duplicateCandidates.value = candidates;
            showDuplicateWarning.value = true;
            return;
        }
    } catch {
        // If duplicate check fails, do not block creating the item.
    } finally {
        duplicateCheckLoading.value = false;
    }

    submitNow();
};

const createAnywayAfterDuplicateWarning = () => {
    showDuplicateWarning.value = false;
    duplicateCandidates.value = [];
    submitNow();
};

const closeDuplicateWarning = () => {
    showDuplicateWarning.value = false;
};

/** Navigate to the first likely duplicate (Inertia visit, not full page reload). */
const reviewExistingDuplicate = () => {
    const first = duplicateCandidates.value[0];
    if (!first?.show_url) {
        return;
    }
    closeDuplicateWarning();
    router.visit(first.show_url);
};

const collectStorageLocationIds = (nodes: StorageLocationNode[]): number[] => {
    const ids: number[] = [];
    for (const node of nodes) {
        ids.push(node.id);
        if (node.children && node.children.length > 0) {
            ids.push(...collectStorageLocationIds(node.children));
        }
    }
    return ids;
};

const applyPrefillFromItem = (item: CloneSearchItem) => {
    const isLocalSource = item.location_id === props.location.id;
    const validCategoryIds = new Set(props.categories.map((c) => c.id));
    const validStorageLocationIds = new Set(collectStorageLocationIds(props.storageLocations));
    const validVendorIds = new Set(localVendors.value.map((v) => v.id));

    form.name = item.name;
    form.sku = item.sku ?? '';
    form.price = item.price !== null && item.price !== undefined ? String(item.price) : '';
    form.cost = item.cost !== null && item.cost !== undefined ? String(item.cost) : '';
    form.notes = item.notes ?? '';
    form.consumable = item.consumable ?? true;
    form.restock_threshold = item.restock_threshold !== null && item.restock_threshold !== undefined
        ? String(item.restock_threshold)
        : '';
    form.quantity_on_hand = String(item.quantity_on_hand ?? 0);
    form.storage_location = item.storage_location ?? '';
    form.category_ids = isLocalSource
        ? (item.category_ids ?? []).filter((id) => validCategoryIds.has(id))
        : [];
    form.storage_location_ids = isLocalSource
        ? (item.storage_location_ids ?? []).filter((id) => validStorageLocationIds.has(id))
        : [];
    form.custom_field_values = { ...(item.custom_field_values ?? {}) };

    const allAssociations: VendorAssociation[] = (item.vendor_associations ?? [])
        .filter((assoc) => validVendorIds.has(assoc.vendor_id))
        .map((assoc) => ({
            vendor_id: assoc.vendor_id,
            item_number: assoc.item_number ?? '',
            vendor_sku: assoc.vendor_sku ?? '',
            product_link: assoc.product_link ?? '',
            preference: (assoc.preference === 'preferred' || assoc.preference === 'discouraged')
                ? assoc.preference
                : '',
        }));

    if (allAssociations.length > 0) {
        form.vendors = allAssociations;
    } else {
        const preferredVendorId = item.vendor_id ?? null;
        const matchedByName = item.vendor_name
            ? localVendors.value.find((v) => v.name === item.vendor_name)?.id
            : undefined;
        const vendorId = preferredVendorId ?? matchedByName ?? '';

        form.vendors = vendorId
            ? [{
                vendor_id: vendorId,
                item_number: item.item_number ?? '',
                vendor_sku: item.vendor_sku ?? '',
                product_link: item.product_link ?? '',
                preference: 'preferred',
            }]
            : [];
    }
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
                        <SharedItemClonePanel :location-id="location.id" @prefill-selected="applyPrefillFromItem" />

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
                            <PrimaryButton :disabled="form.processing || duplicateCheckLoading">
                                {{ duplicateCheckLoading ? 'Checking for duplicates…' : 'Create Item' }}
                            </PrimaryButton>
                        </div>
                    </form>
                </div>
            </div>
        </div>

        <Modal :show="showDuplicateWarning" max-width="lg" @close="closeDuplicateWarning">
            <div class="p-6 space-y-4">
                <h3 class="text-lg font-medium text-gray-900">Looks like this item may already exist</h3>
                <p class="text-sm text-gray-600">
                    We found potential duplicates in this location based on exact name + SKU or name + vendor item number.
                </p>

                <ul class="divide-y divide-gray-200 rounded-md border border-gray-200 bg-white">
                    <li v-for="candidate in duplicateCandidates" :key="candidate.id" class="p-3">
                        <p class="text-sm font-medium text-gray-900">{{ candidate.name }}</p>
                        <p class="text-xs text-gray-500">
                            <span v-if="candidate.sku">SKU {{ candidate.sku }}</span>
                            <span v-else>SKU —</span>
                        </p>
                        <p class="mt-1 text-xs text-amber-700">
                            {{
                                candidate.reasons.includes('same_name_and_sku')
                                    ? 'Matches exact name + SKU'
                                    : 'Matches exact name + vendor item number'
                            }}
                        </p>
                    </li>
                </ul>

                <div class="flex flex-wrap justify-end gap-2 pt-2">
                    <SecondaryButton type="button" @click="closeDuplicateWarning">Cancel</SecondaryButton>
                    <SecondaryButton
                        v-if="duplicateCandidates.length > 0"
                        type="button"
                        @click="reviewExistingDuplicate"
                    >
                        Review existing
                    </SecondaryButton>
                    <PrimaryButton type="button" @click="createAnywayAfterDuplicateWarning">Create anyway</PrimaryButton>
                </div>
            </div>
        </Modal>
    </AuthenticatedLayout>
</template>

