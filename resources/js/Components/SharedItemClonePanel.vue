<script setup lang="ts">
import { reactive, ref } from 'vue';
import { router } from '@inertiajs/vue3';
import axios from 'axios';
import Modal from '@/Components/Modal.vue';
import PrimaryButton from '@/Components/PrimaryButton.vue';
import SecondaryButton from '@/Components/SecondaryButton.vue';
import TextInput from '@/Components/TextInput.vue';
import InputLabel from '@/Components/InputLabel.vue';
import Checkbox from '@/Components/Checkbox.vue';

const props = defineProps<{
    locationId: number;
}>();

interface CloneSearchItem {
    id: number;
    name: string;
    sku: string | null;
    location_name?: string | null;
    visibility: string;
    vendor_name?: string | null;
    product_link?: string | null;
    photo_url?: string | null;
}

const searchQuery = ref('');
const searching = ref(false);
const searchError = ref<string | null>(null);
const results = ref<CloneSearchItem[]>([]);

const showOptions = ref(false);
const pendingSourceId = ref<number | null>(null);
const cloning = ref(false);

const cloneOptions = reactive({
    copy_name: true,
    copy_sku: true,
    copy_price: true,
    copy_cost: true,
    copy_notes: true,
    copy_consumable: true,
    copy_restock_threshold: true,
    copy_quantity_on_hand: false,
    copy_custom_field_values: true,
    copy_photo: true,
    copy_vendors: true,
});

const runSearch = async () => {
    const q = searchQuery.value.trim();
    if (q.length < 2) {
        return;
    }
    searching.value = true;
    searchError.value = null;
    try {
        const { data } = await axios.get(route('locations.items.clone-search', props.locationId), {
            params: { q },
        });
        results.value = data.items ?? [];
    } catch {
        searchError.value = 'Search failed. Try again.';
        results.value = [];
    } finally {
        searching.value = false;
    }
};

const openCloneModal = (id: number) => {
    pendingSourceId.value = id;
    showOptions.value = true;
};

const closeModal = () => {
    showOptions.value = false;
    pendingSourceId.value = null;
};

const confirmClone = () => {
    if (pendingSourceId.value === null) {
        return;
    }
    cloning.value = true;
    router.post(
        route('locations.items.clone-from-shared', props.locationId),
        {
            source_item_id: pendingSourceId.value,
            ...cloneOptions,
        },
        {
            preserveScroll: true,
            onFinish: () => {
                cloning.value = false;
            },
        }
    );
};
</script>

<template>
    <div class="rounded-lg border border-indigo-100 bg-indigo-50/50 p-4 space-y-3">
        <div>
            <h3 class="text-sm font-semibold text-gray-900">Clone from shared inventory</h3>
            <p class="mt-1 text-xs text-gray-600">
                Results include parts from locations that trust yours and allow inventory browsing, plus items anywhere that are
                tied to an approved global vendor. Nothing is “published” for public cloning beyond those rules. Categories and
                storage locations are not copied; set those for your location after cloning.
            </p>
        </div>
        <div class="flex flex-col gap-2 sm:flex-row sm:items-end">
            <div class="flex-1">
                <InputLabel for="clone_search_q" value="Search by name, SKU, notes, or vendor part #" class="text-xs" />
                <TextInput
                    id="clone_search_q"
                    v-model="searchQuery"
                    type="text"
                    class="mt-1 block w-full"
                    placeholder="e.g. NEO motor, REV-21-1650"
                    @keyup.enter="runSearch"
                />
            </div>
            <PrimaryButton type="button" class="shrink-0 justify-center" :disabled="searching || searchQuery.trim().length < 2" @click="runSearch">
                {{ searching ? 'Searching…' : 'Search' }}
            </PrimaryButton>
        </div>
        <p v-if="searchError" class="text-sm text-red-600">{{ searchError }}</p>
        <ul v-if="results.length > 0" class="divide-y divide-gray-200 rounded-md border border-gray-200 bg-white max-h-64 overflow-y-auto">
            <li v-for="row in results" :key="row.id" class="flex flex-col gap-2 p-3 sm:flex-row sm:items-center sm:justify-between">
                <div class="flex gap-3 min-w-0">
                    <div v-if="row.photo_url" class="h-12 w-12 shrink-0 overflow-hidden rounded border border-gray-200 bg-gray-50">
                        <img :src="row.photo_url" :alt="''" class="h-full w-full object-cover" />
                    </div>
                    <div class="min-w-0">
                        <p class="font-medium text-gray-900 truncate">{{ row.name }}</p>
                        <p class="text-xs text-gray-500">
                            <span v-if="row.sku">SKU {{ row.sku }}</span>
                            <span v-if="row.sku && row.location_name"> · </span>
                            <span v-if="row.location_name">{{ row.location_name }}</span>
                            <span class="ml-1 rounded bg-gray-100 px-1.5 py-0.5 text-[10px] font-medium uppercase text-gray-600">
                                {{ row.visibility === 'trusted' ? 'Trusted' : 'Global vendor' }}
                            </span>
                        </p>
                        <p v-if="row.vendor_name" class="text-xs text-gray-500 truncate">{{ row.vendor_name }}</p>
                    </div>
                </div>
                <SecondaryButton type="button" class="shrink-0 text-sm" @click="openCloneModal(row.id)">Clone…</SecondaryButton>
            </li>
        </ul>
        <p v-else-if="!searching && searchQuery.trim().length >= 2 && !searchError" class="text-xs text-gray-500">No shared items matched.</p>

        <Modal :show="showOptions" max-width="lg" @close="closeModal">
            <div class="p-6 space-y-4">
                <h3 class="text-lg font-medium text-gray-900">Clone options</h3>
                <p class="text-sm text-gray-600">Uncheck fields you do not want on the new item. Quantity defaults to zero unless you enable it.</p>
                <div class="grid grid-cols-1 gap-2 sm:grid-cols-2">
                    <label class="flex items-center gap-2 text-sm text-gray-700">
                        <Checkbox :checked="cloneOptions.copy_name" @update:checked="(v: boolean) => (cloneOptions.copy_name = v)" />
                        Name
                    </label>
                    <label class="flex items-center gap-2 text-sm text-gray-700">
                        <Checkbox :checked="cloneOptions.copy_sku" @update:checked="(v: boolean) => (cloneOptions.copy_sku = v)" />
                        SKU
                    </label>
                    <label class="flex items-center gap-2 text-sm text-gray-700">
                        <Checkbox :checked="cloneOptions.copy_price" @update:checked="(v: boolean) => (cloneOptions.copy_price = v)" />
                        Price
                    </label>
                    <label class="flex items-center gap-2 text-sm text-gray-700">
                        <Checkbox :checked="cloneOptions.copy_cost" @update:checked="(v: boolean) => (cloneOptions.copy_cost = v)" />
                        Cost
                    </label>
                    <label class="flex items-center gap-2 text-sm text-gray-700">
                        <Checkbox :checked="cloneOptions.copy_notes" @update:checked="(v: boolean) => (cloneOptions.copy_notes = v)" />
                        Notes
                    </label>
                    <label class="flex items-center gap-2 text-sm text-gray-700">
                        <Checkbox :checked="cloneOptions.copy_consumable" @update:checked="(v: boolean) => (cloneOptions.copy_consumable = v)" />
                        Consumable flag
                    </label>
                    <label class="flex items-center gap-2 text-sm text-gray-700">
                        <Checkbox
                            :checked="cloneOptions.copy_restock_threshold"
                            @update:checked="(v: boolean) => (cloneOptions.copy_restock_threshold = v)"
                        />
                        Restock threshold
                    </label>
                    <label class="flex items-center gap-2 text-sm text-gray-700">
                        <Checkbox
                            :checked="cloneOptions.copy_quantity_on_hand"
                            @update:checked="(v: boolean) => (cloneOptions.copy_quantity_on_hand = v)"
                        />
                        Quantity on hand
                    </label>
                    <label class="flex items-center gap-2 text-sm text-gray-700">
                        <Checkbox
                            :checked="cloneOptions.copy_custom_field_values"
                            @update:checked="(v: boolean) => (cloneOptions.copy_custom_field_values = v)"
                        />
                        Custom field values
                    </label>
                    <label class="flex items-center gap-2 text-sm text-gray-700">
                        <Checkbox :checked="cloneOptions.copy_photo" @update:checked="(v: boolean) => (cloneOptions.copy_photo = v)" />
                        Photo (copy file)
                    </label>
                    <label class="flex items-center gap-2 text-sm text-gray-700">
                        <Checkbox :checked="cloneOptions.copy_vendors" @update:checked="(v: boolean) => (cloneOptions.copy_vendors = v)" />
                        Vendor links (global / your location only)
                    </label>
                </div>
                <div class="flex justify-end gap-2 pt-2">
                    <SecondaryButton type="button" @click="closeModal">Cancel</SecondaryButton>
                    <PrimaryButton type="button" :disabled="cloning" @click="confirmClone">
                        {{ cloning ? 'Cloning…' : 'Clone into this location' }}
                    </PrimaryButton>
                </div>
            </div>
        </Modal>
    </div>
</template>
