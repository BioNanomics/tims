<script setup lang="ts">
import { onUnmounted, ref, watch } from 'vue';
import axios from 'axios';
import PrimaryButton from '@/Components/PrimaryButton.vue';
import SecondaryButton from '@/Components/SecondaryButton.vue';
import TextInput from '@/Components/TextInput.vue';
import InputLabel from '@/Components/InputLabel.vue';

const props = defineProps<{
    locationId: number;
}>();

const emit = defineEmits<{
    (e: 'prefill-selected', item: CloneSearchItem): void;
}>();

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
    location_name?: string | null;
    visibility: string;
    vendor_id?: number | null;
    vendor_name?: string | null;
    item_number?: string | null;
    vendor_sku?: string | null;
    product_link?: string | null;
    photo_url?: string | null;
    vendor_associations?: Array<{
        vendor_id: number;
        vendor_name?: string | null;
        item_number?: string | null;
        vendor_sku?: string | null;
        product_link?: string | null;
        preference?: 'preferred' | 'discouraged' | null;
    }> | null;
}

const searchQuery = ref('');
const searching = ref(false);
const searchError = ref<string | null>(null);
const results = ref<CloneSearchItem[]>([]);
let searchDebounceTimer: ReturnType<typeof setTimeout> | null = null;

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

const prefillItem = (selected: CloneSearchItem) => {
    emit('prefill-selected', selected);
};

watch(searchQuery, (value) => {
    if (searchDebounceTimer) {
        clearTimeout(searchDebounceTimer);
    }

    const q = value.trim();
    if (q.length < 2) {
        results.value = [];
        searchError.value = null;
        return;
    }

    searchDebounceTimer = setTimeout(() => {
        runSearch();
    }, 350);
});

onUnmounted(() => {
    if (searchDebounceTimer) {
        clearTimeout(searchDebounceTimer);
    }
});
</script>

<template>
    <div class="rounded-lg border border-indigo-100 bg-indigo-50/50 p-4 space-y-3">
        <div>
            <h3 class="text-sm font-semibold text-gray-900">Autofill from existing inventory</h3>
            <p class="mt-1 text-xs text-gray-600">
                Search this location, trusted partners, and global-vendor parts. Prefill copies fields into the form below; nothing is saved until you create the item.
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
                                {{
                                    row.visibility === 'local'
                                        ? 'This location'
                                        : (row.visibility === 'trusted' ? 'Trusted' : 'Global vendor')
                                }}
                            </span>
                        </p>
                        <p v-if="row.vendor_name" class="text-xs text-gray-500 truncate">{{ row.vendor_name }}</p>
                    </div>
                </div>
                <SecondaryButton type="button" class="shrink-0 text-sm" @click="prefillItem(row)">Prefill</SecondaryButton>
            </li>
        </ul>
        <p v-else-if="!searching && searchQuery.trim().length >= 2 && !searchError" class="text-xs text-gray-500">No items matched.</p>
    </div>
</template>
