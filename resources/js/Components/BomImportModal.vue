<script setup lang="ts">
import { ref, computed } from 'vue';
import Modal from '@/Components/Modal.vue';
import PrimaryButton from '@/Components/PrimaryButton.vue';
import SecondaryButton from '@/Components/SecondaryButton.vue';
import InputLabel from '@/Components/InputLabel.vue';
import TextInput from '@/Components/TextInput.vue';
import { router } from '@inertiajs/vue3';
import axios from 'axios';

interface BomRow {
    key: string;
    sku: string;
    name: string;
    description: string;
    searchTerm: string;
    quantity: number;
}

interface MatchedItem {
    id: number;
    sku: string;
    name: string;
    description: string | null;
    vendor_id: number | null;
    vendor_name: string | null;
    product_url: string | null;
    cost: number | null;
}

interface Props {
    show: boolean;
    locationId: number;
}

const props = defineProps<Props>();
const emit = defineEmits(['close']);

const csvFile = ref<File | null>(null);
const parsedRows = ref<Record<string, BomRow>>({});
const matchedItems = ref<Record<string, MatchedItem>>({});
const unmatchedItems = ref<Record<string, boolean>>({});
const deletedRows = ref<string[]>([]);
const isProcessing = ref(false);
const isUploading = ref(false);
const searchQueries = ref<Record<string, string>>({});
const searchResults = ref<Record<string, MatchedItem[]>>({});
const activeSearchKey = ref<string | null>(null);

const handleFileChange = async (event: Event) => {
    const target = event.target as HTMLInputElement;
    if (target.files && target.files[0]) {
        csvFile.value = target.files[0];
        await parseCsv();
    }
};

const parseCsv = async () => {
    if (!csvFile.value) return;

    isProcessing.value = true;
    try {
        const text = await csvFile.value.text();
        const lines = text.split('\n').filter(line => line.trim());
        
        if (lines.length < 2) {
            alert('CSV file must have at least a header row and one data row.');
            return;
        }

        const headers = lines[0].split(',').map(h => h.trim().replace(/"/g, ''));
        const rows: Record<string, BomRow> = {};
        const skus: string[] = [];

        for (let i = 1; i < lines.length; i++) {
            const values = lines[i].split(',').map(v => v.trim().replace(/"/g, ''));

            const item = findColumnValue(headers, values, ['Item', 'item', 'Part Number', 'PartNumber', 'SKU', 'part_number', 'sku', 'Part #', 'part #', 'Item Number', 'item number']);
            const quantity = findColumnValue(headers, values, ['Quantity', 'Qty', 'quantity', 'qty', 'Qty.']);
            const name = findColumnValue(headers, values, ['Name', 'name']);
            const description = findColumnValue(headers, values, ['Description', 'description', 'Desc', 'desc']);

            // Use name or description as the search term
            const searchTerm = name || description || item;

            if (!searchTerm) continue;

            // Consolidate rows by name+description only (ignore item number)
            const key = `${name}|||${description}`;

            if (rows[key]) {
                // Sum quantities for duplicate rows
                rows[key].quantity += parseInt(quantity) || 1;
            } else {
                rows[key] = {
                    key,
                    sku: item, // Keep first item number encountered
                    name,
                    description,
                    searchTerm, // The term to use for auto-matching
                    quantity: parseInt(quantity) || 1,
                };
            }
        }

        parsedRows.value = rows;

        // Auto-match using search terms (name, description, or item number)
        const searchTerms = Object.values(rows).map(row => row.searchTerm).filter(Boolean);
        await autoMatchItems(searchTerms);
    } catch (error) {
        console.error('Error parsing CSV:', error);
        alert('Error parsing CSV file. Please check the format.');
    } finally {
        isProcessing.value = false;
    }
};

const findColumnValue = (headers: string[], values: string[], possibleNames: string[]): string => {
    for (const name of possibleNames) {
        const index = headers.findIndex(h => h.toLowerCase() === name.toLowerCase());
        if (index !== -1 && values[index]) {
            return values[index];
        }
    }
    return '';
};

const autoMatchItems = async (searchTerms: string[]) => {
    for (const searchTerm of searchTerms) {
        if (!searchTerm || searchTerm.length < 2) continue;

        try {
            const response = await axios.get(route('api.inventory.search'), {
                params: { q: searchTerm, location_id: props.locationId, limit: 1 }
            });

            if (response.data.items && response.data.items.length > 0) {
                const item = response.data.items[0]; // Take the first (best) match

                // Check if the match quality is good enough for auto-matching
                const wordMatchScore = item.word_match_score || 0;
                const relevanceScore = item.relevance_score || 0;
                const isGoodMatch = wordMatchScore >= 80 || relevanceScore >= 95;

                if (!isGoodMatch) {
                    continue;
                }

                // Find the row that has this search term
                for (const [key, row] of Object.entries(parsedRows.value)) {
                    if (row.searchTerm === searchTerm && !matchedItems.value[key]) {
                        matchedItems.value[key] = item;
                        break;
                    }
                }
            }
        } catch (error) {
            console.error(`Error matching "${searchTerm}":`, error);
        }
    }
};

const searchItem = async (rowKey: string, query: string) => {
    if (query.length < 2) {
        searchResults.value[rowKey] = [];
        return;
    }

    try {
        const response = await axios.get(route('api.inventory.search'), {
            params: { q: query, location_id: props.locationId, limit: 10 }
        });
        searchResults.value[rowKey] = response.data.items || [];
    } catch (error) {
        console.error('Error searching items:', error);
    }
};

const selectItem = (rowKey: string, item: MatchedItem) => {
    matchedItems.value[rowKey] = item;
    delete unmatchedItems.value[rowKey];
    searchQueries.value[rowKey] = '';
    searchResults.value[rowKey] = [];
    activeSearchKey.value = null;
};

const clearMatch = (rowKey: string) => {
    delete matchedItems.value[rowKey];
};

const markAsUnmatched = (rowKey: string) => {
    delete matchedItems.value[rowKey];
    unmatchedItems.value[rowKey] = true;
};

const unmarkAsUnmatched = (rowKey: string) => {
    delete unmatchedItems.value[rowKey];
};

const deleteRow = (rowKey: string) => {
    deletedRows.value.push(rowKey);
};

const updateQuantity = (rowKey: string, quantity: number) => {
    if (parsedRows.value[rowKey]) {
        parsedRows.value[rowKey].quantity = Math.max(1, quantity);
    }
};

const readyToImportCount = computed(() => {
    return Object.keys(parsedRows.value).length - deletedRows.value.length;
});

const matchedCount = computed(() => {
    return Object.keys(parsedRows.value).filter(
        key => !deletedRows.value.includes(key) && matchedItems.value[key]
    ).length;
});

const unmatchedCount = computed(() => {
    return Object.keys(parsedRows.value).filter(
        key => !deletedRows.value.includes(key) && unmatchedItems.value[key]
    ).length;
});

const searchingCount = computed(() => {
    return Object.keys(parsedRows.value).filter(
        key => !deletedRows.value.includes(key) && !matchedItems.value[key] && !unmatchedItems.value[key]
    ).length;
});

const importItems = async () => {
    isUploading.value = true;

    try {
        const itemsToImport = [];

        for (const [key, row] of Object.entries(parsedRows.value)) {
            if (deletedRows.value.includes(key)) continue;

            const matchedItem = matchedItems.value[key];
            const isUnmatched = unmatchedItems.value[key];

            const itemName = matchedItem?.name || row.description || row.sku || 'Unnamed Item';

            const notes = [];
            if (matchedItem) {
                notes.push(`Matched from inventory (SKU: ${row.sku})`);
            } else if (isUnmatched) {
                notes.push('Imported from BOM without inventory match');
            } else {
                notes.push(`From BOM import (SKU: ${row.sku})`);
            }

            if (row.description && row.description !== itemName) {
                notes.push(`BOM Description: ${row.description}`);
            }

            itemsToImport.push({
                item_id: matchedItem?.id || null,
                item_name: itemName,
                quantity: row.quantity,
                vendor_id: matchedItem?.vendor_id || null,
                product_url: matchedItem?.product_url || null,
                bom_sku: row.sku,
                bom_description: row.description,
                notes: notes.join('\n'),
            });
        }

        const formData = new FormData();
        if (csvFile.value) {
            formData.append('file', csvFile.value);
        }
        formData.append('items', JSON.stringify(itemsToImport));

        const response = await axios.post(
            route('locations.shopping-list.import-bom', props.locationId),
            formData,
            {
                headers: {
                    'Content-Type': 'multipart/form-data',
                },
            }
        );

        if (response.data.success) {
            router.reload({ only: ['shoppingListItems'] });
            emit('close');
            alert(`Successfully imported ${response.data.count} items!`);
        }
    } catch (error: any) {
        console.error('Error importing items:', error);
        alert(error.response?.data?.message || 'Error importing items. Please try again.');
    } finally {
        isUploading.value = false;
    }
};

const closeModal = () => {
    csvFile.value = null;
    parsedRows.value = {};
    matchedItems.value = {};
    unmatchedItems.value = {};
    deletedRows.value = [];
    searchQueries.value = {};
    searchResults.value = {};
    emit('close');
};

const handleSearchBlur = () => {
    window.setTimeout(() => {
        activeSearchKey.value = null;
    }, 200);
};
</script>

<template>
    <Modal :show="show" max-width="7xl" @close="closeModal">
        <div class="p-6 sm:p-8">
            <h2 class="text-xl font-semibold text-gray-900 mb-6">
                Import BOM from Onshape
            </h2>

            <!-- Help Text -->
            <div class="mb-4 p-4 bg-blue-50 rounded-lg border border-blue-200">
                <div class="flex items-start">
                    <svg class="w-5 h-5 text-blue-600 mt-0.5 mr-3 flex-shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M13 16h-1v-4h-1m1-4h.01M21 12a9 9 0 11-18 0 9 9 0 0118 0z"></path>
                    </svg>
                    <div class="flex-1">
                        <h4 class="text-sm font-medium text-blue-900">
                            How to export from Onshape
                        </h4>
                        <p class="mt-1 text-sm text-blue-700">
                            Open your assembly → Bill of Materials tool → Select "Structured" mode → Export CSV
                        </p>
                    </div>
                </div>
            </div>

            <!-- File Upload -->
            <div class="mb-6">
                <InputLabel for="csv-file" value="Upload CSV File" />
                <input
                    id="csv-file"
                    type="file"
                    @change="handleFileChange"
                    accept=".csv,.txt"
                    class="mt-1 block w-full text-sm text-gray-900 border border-gray-300 rounded-md shadow-sm cursor-pointer bg-surface hover:bg-gray-50 focus:outline-none focus:ring-2 focus:ring-indigo-500 focus:border-indigo-500 file:mr-4 file:py-2 file:px-4 file:rounded-l-md file:border-0 file:text-sm file:font-medium file:bg-indigo-50 file:text-indigo-700 hover:file:bg-indigo-100"
                >
                <p class="mt-2 text-xs text-gray-500">
                    CSV with columns: Item, Quantity, Name, Description
                </p>
            </div>

            <!-- Loading State -->
            <div v-if="isProcessing" class="mb-4 flex items-center text-gray-600">
                <svg class="animate-spin h-5 w-5 mr-2" fill="none" viewBox="0 0 24 24">
                    <circle class="opacity-25" cx="12" cy="12" r="10" stroke="currentColor" stroke-width="4"></circle>
                    <path class="opacity-75" fill="currentColor" d="M4 12a8 8 0 018-8V0C5.373 0 0 5.373 0 12h4zm2 5.291A7.962 7.962 0 014 12H0c0 3.042 1.135 5.824 3 7.938l3-2.647z"></path>
                </svg>
                Parsing CSV and matching items...
            </div>

            <!-- Parsed Items Table -->
            <div v-if="Object.keys(parsedRows).length > 0" class="mb-6">
                <div class="overflow-x-auto border border-gray-200 rounded-lg shadow-sm">
                    <div class="max-h-[60vh] overflow-y-auto">
                        <table class="min-w-full divide-y divide-gray-200">
                            <thead class="bg-gray-50 sticky top-0 z-10">
                                <tr>
                                    <th class="px-4 py-3 text-left text-xs font-semibold text-gray-700 uppercase tracking-wider">
                                        Item
                                    </th>
                                    <th class="px-4 py-3 text-left text-xs font-semibold text-gray-700 uppercase tracking-wider">
                                        Name
                                    </th>
                                    <th class="px-4 py-3 text-left text-xs font-semibold text-gray-700 uppercase tracking-wider">
                                        Description
                                    </th>
                                    <th class="px-4 py-3 text-left text-xs font-semibold text-gray-700 uppercase tracking-wider w-24">
                                        Qty
                                    </th>
                                    <th class="px-4 py-3 text-left text-xs font-semibold text-gray-700 uppercase tracking-wider">
                                        Inventory Match
                                    </th>
                                    <th class="px-4 py-3 text-right text-xs font-semibold text-gray-700 uppercase tracking-wider w-24">
                                        Actions
                                    </th>
                                </tr>
                            </thead>
                            <tbody class="bg-surface divide-y divide-gray-200">
                                <template v-for="(row, key) in parsedRows" :key="key">
                                    <tr v-if="!deletedRows.includes(key as string)" class="hover:bg-gray-50">
                                        <!-- Item -->
                                        <td class="px-4 py-4 whitespace-nowrap text-sm font-mono text-gray-900">
                                            {{ row.sku || '—' }}
                                        </td>

                                        <!-- Name -->
                                        <td class="px-4 py-4 text-sm text-gray-900">
                                            <div class="max-w-xs truncate font-medium">
                                                {{ row.name || '—' }}
                                            </div>
                                        </td>

                                        <!-- Description -->
                                        <td class="px-4 py-4 text-sm text-gray-600">
                                            <div class="max-w-md truncate">
                                                {{ row.description || '—' }}
                                            </div>
                                        </td>

                                        <!-- Quantity -->
                                        <td class="px-4 py-4 whitespace-nowrap">
                                            <input
                                                type="number"
                                                :value="row.quantity"
                                                @input="updateQuantity(key as string, parseInt(($event.target as HTMLInputElement).value))"
                                                min="1"
                                                class="w-20 px-3 py-2 text-sm border-gray-300 rounded-md shadow-sm focus:border-indigo-500 focus:ring-indigo-500"
                                            >
                                        </td>

                                        <!-- Matched Item / Search / Unmatched -->
                                        <td class="px-4 py-4">
                                        <!-- MATCHED STATE -->
                                        <div v-if="matchedItems[key as string]" class="flex items-center justify-between">
                                            <div class="flex-1">
                                                <div class="flex items-center text-sm">
                                                    <svg class="w-4 h-4 text-green-500 mr-2 flex-shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M5 13l4 4L19 7"></path>
                                                    </svg>
                                                    <span class="font-medium text-gray-900">
                                                        {{ matchedItems[key as string].name }}
                                                    </span>
                                                </div>
                                                <div v-if="matchedItems[key as string].vendor_name" class="mt-1 text-xs text-gray-500 ml-6">
                                                    Vendor: {{ matchedItems[key as string].vendor_name }}
                                                </div>
                                            </div>
                                            <button
                                                @click="clearMatch(key as string)"
                                                class="ml-2 text-gray-400 hover:text-gray-600"
                                                title="Clear match"
                                            >
                                                <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M6 18L18 6M6 6l12 12"></path>
                                                </svg>
                                            </button>
                                        </div>

                                        <!-- UNMATCHED STATE -->
                                        <div v-else-if="unmatchedItems[key as string]" class="flex items-center justify-between">
                                            <div class="flex items-center text-sm">
                                                <svg class="w-4 h-4 text-amber-500 mr-2 flex-shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 9v2m0 4h.01m-6.938 4h13.856c1.54 0 2.502-1.667 1.732-3L13.732 4c-.77-1.333-2.694-1.333-3.464 0L3.34 16c-.77 1.333.192 3 1.732 3z"></path>
                                                </svg>
                                                <span class="text-gray-700">
                                                    Will import without inventory link
                                                </span>
                                            </div>
                                            <button
                                                @click="unmarkAsUnmatched(key as string)"
                                                class="ml-2 text-xs text-blue-600 hover:underline"
                                            >
                                                Search again
                                            </button>
                                        </div>

                                        <!-- SEARCHING STATE -->
                                        <div v-else class="space-y-2">
                                            <div class="relative">
                                                <input
                                                    type="text"
                                                    v-model="searchQueries[key as string]"
                                                    @input="searchItem(key as string, searchQueries[key as string] || '')"
                                                    @focus="activeSearchKey = key as string"
                                                    @blur="handleSearchBlur"
                                                    placeholder="Search inventory items..."
                                                    class="w-full px-3 py-2 text-sm border-gray-300 rounded-md shadow-sm focus:border-indigo-500 focus:ring-indigo-500"
                                                >

                                                <!-- Search Results Dropdown -->
                                                <div
                                                    v-if="activeSearchKey === key && searchResults[key as string]?.length > 0"
                                                    class="absolute z-10 mt-1 w-full bg-surface shadow-lg rounded-md border border-gray-200 max-h-60 overflow-auto"
                                                >
                                                    <button
                                                        v-for="item in searchResults[key as string]"
                                                        :key="item.id"
                                                        @click="selectItem(key as string, item)"
                                                        class="w-full px-3 py-2 text-left hover:bg-gray-100 border-b border-gray-100 last:border-b-0"
                                                    >
                                                        <div class="text-sm font-medium text-gray-900">{{ item.name }}</div>
                                                        <div class="text-xs text-gray-500">
                                                            SKU: {{ item.sku }}
                                                            <span v-if="item.vendor_name"> • {{ item.vendor_name }}</span>
                                                        </div>
                                                    </button>
                                                </div>
                                            </div>

                                            <!-- "Import without match" button -->
                                            <button
                                                @click="markAsUnmatched(key as string)"
                                                class="text-xs text-indigo-600 hover:text-indigo-800 font-medium flex items-center"
                                            >
                                                <svg class="w-3 h-3 mr-1" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 6v6m0 0v6m0-6h6m-6 0H6"></path>
                                                </svg>
                                                Import without inventory match
                                            </button>
                                        </div>
                                    </td>

                                        <!-- Actions -->
                                        <td class="px-4 py-4 whitespace-nowrap text-right text-sm">
                                            <button
                                                @click="deleteRow(key as string)"
                                                class="inline-flex items-center justify-center p-2 text-red-600 hover:text-red-900 hover:bg-red-50 rounded-md transition-colors"
                                                title="Remove from import"
                                            >
                                                <svg class="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M19 7l-.867 12.142A2 2 0 0116.138 21H7.862a2 2 0 01-1.995-1.858L5 7m5 4v6m4-6v6m1-10V4a1 1 0 00-1-1h-4a1 1 0 00-1 1v3M4 7h16"></path>
                                                </svg>
                                            </button>
                                        </td>
                                    </tr>
                                </template>
                            </tbody>
                        </table>
                    </div>
                </div>

                <!-- Summary Stats -->
                <div class="mt-6 grid grid-cols-2 sm:grid-cols-4 gap-4">
                    <div v-if="matchedCount > 0" class="p-4 bg-green-50 rounded-lg border border-green-200">
                        <div class="text-xs text-green-600 font-semibold uppercase tracking-wide">Matched</div>
                        <div class="text-3xl font-bold text-green-900 mt-1">{{ matchedCount }}</div>
                    </div>
                    <div v-if="unmatchedCount > 0" class="p-4 bg-amber-50 rounded-lg border border-amber-200">
                        <div class="text-xs text-amber-600 font-semibold uppercase tracking-wide">Unmatched</div>
                        <div class="text-3xl font-bold text-amber-900 mt-1">{{ unmatchedCount }}</div>
                    </div>
                    <div v-if="searchingCount > 0" class="p-4 bg-blue-50 rounded-lg border border-blue-200">
                        <div class="text-xs text-blue-600 font-semibold uppercase tracking-wide">Searching</div>
                        <div class="text-3xl font-bold text-blue-900 mt-1">{{ searchingCount }}</div>
                    </div>
                    <div class="p-4 bg-indigo-50 rounded-lg border border-indigo-200">
                        <div class="text-xs text-indigo-600 font-semibold uppercase tracking-wide">Total</div>
                        <div class="text-3xl font-bold text-indigo-900 mt-1">{{ readyToImportCount }}</div>
                    </div>
                </div>
            </div>

            <!-- Footer -->
            <div class="flex flex-col sm:flex-row justify-between items-center gap-4 mt-8 pt-6 border-t border-gray-200">
                <SecondaryButton @click="closeModal" class="w-full sm:w-auto">
                    Cancel
                </SecondaryButton>

                <PrimaryButton
                    @click="importItems"
                    :disabled="Object.keys(parsedRows).length === 0 || isUploading"
                    class="w-full sm:w-auto"
                >
                    <span v-if="!isUploading" class="flex items-center justify-center">
                        <svg class="w-5 h-5 mr-2" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M4 16v1a3 3 0 003 3h10a3 3 0 003-3v-1m-4-8l-4-4m0 0L8 8m4-4v12"></path>
                        </svg>
                        Import {{ readyToImportCount }} {{ readyToImportCount === 1 ? 'Item' : 'Items' }}
                    </span>
                    <span v-else class="flex items-center justify-center">
                        <svg class="animate-spin h-5 w-5 mr-2" fill="none" viewBox="0 0 24 24">
                            <circle class="opacity-25" cx="12" cy="12" r="10" stroke="currentColor" stroke-width="4"></circle>
                            <path class="opacity-75" fill="currentColor" d="M4 12a8 8 0 018-8V0C5.373 0 0 5.373 0 12h4zm2 5.291A7.962 7.962 0 014 12H0c0 3.042 1.135 5.824 3 7.938l3-2.647z"></path>
                        </svg>
                        Importing...
                    </span>
                </PrimaryButton>
            </div>
        </div>
    </Modal>
</template>


