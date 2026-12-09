<script setup lang="ts">
import { computed, ref, toRef } from 'vue';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import { Head, Link, router, useForm } from '@inertiajs/vue3';
import axios from 'axios';
import BackButton from '@/Components/BackButton.vue';
import PrimaryButton from '@/Components/PrimaryButton.vue';
import SecondaryButton from '@/Components/SecondaryButton.vue';
import Modal from '@/Components/Modal.vue';
import ItemFormBody from '@/Components/ItemFormBody.vue';
import SharedItemClonePanel from '@/Components/SharedItemClonePanel.vue';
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

interface VendorAssociation {
    vendor_id: number | '';
    item_number: string;
    vendor_sku: string;
    pack_size: number | string;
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
        pack_size?: number | null;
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
    quantity_split_by_location: false,
    storage_location_quantities: {} as Record<number, number>,
    storage_location_thresholds: {} as Record<number, number | null>,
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

const submit = () => {
    if (form.processing) {
        return;
    }
    checkForDuplicatesAndSubmit();
};

const createAnywayAfterDuplicateWarning = () => {
    showDuplicateWarning.value = false;
    duplicateCandidates.value = [];
    submitNow();
};

const closeDuplicateWarning = () => {
    showDuplicateWarning.value = false;
};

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
    form.storage_location_quantities = {};
    form.storage_location_thresholds = {};
    form.quantity_split_by_location = false;
    form.custom_field_values = { ...(item.custom_field_values ?? {}) };

    const allAssociations: VendorAssociation[] = (item.vendor_associations ?? [])
        .filter((assoc) => validVendorIds.has(assoc.vendor_id))
        .map((assoc) => ({
            vendor_id: assoc.vendor_id,
            item_number: assoc.item_number ?? '',
            vendor_sku: assoc.vendor_sku ?? '',
            pack_size: assoc.pack_size ?? 1,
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
                pack_size: 1,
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
                <div class="overflow-hidden bg-surface shadow-sm sm:rounded-lg">
                    <div class="p-6 border-b border-gray-200">
                        <SharedItemClonePanel :location-id="location.id" @prefill-selected="applyPrefillFromItem" />
                    </div>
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

        <Modal :show="showDuplicateWarning" max-width="lg" @close="closeDuplicateWarning">
            <div class="p-6 space-y-4">
                <h3 class="text-lg font-medium text-gray-900">Looks like this item may already exist</h3>
                <p class="text-sm text-gray-600">
                    We found potential duplicates in this location based on exact name + SKU or name + vendor item number.
                </p>

                <ul class="divide-y divide-gray-200 rounded-md border border-gray-200 bg-surface">
                    <li v-for="candidate in duplicateCandidates" :key="candidate.id" class="p-3">
                        <p class="text-sm font-medium text-gray-900">{{ candidate.name }}</p>
                        <p class="text-xs text-gray-500">
                            <span v-if="candidate.sku">SKU {{ candidate.sku }}</span>
                            <span v-else>SKU —</span>
                        </p>
                        <p class="mt-1 text-xs text-amber-fg">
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
