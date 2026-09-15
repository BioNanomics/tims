<script setup lang="ts">
import { ref, computed, onMounted } from 'vue';
import PrimaryButton from '@/Components/PrimaryButton.vue';
import SecondaryButton from '@/Components/SecondaryButton.vue';
import DangerButton from '@/Components/DangerButton.vue';
import type { 
    ImportSession, 
    ValidationResults, 
    ImportPreview, 
    MergeDecision,
    UpdatePreviewItem,
    ImportResults 
} from '@/types/import';

interface Location {
    id: number;
    name: string;
}

const props = defineProps<{
    location: Location;
    session: ImportSession;
    validationResults: ValidationResults;
}>();

const emit = defineEmits<{
    'preview-complete': [data: { session: ImportSession; preview: ImportPreview; mergeDecisions: Record<number, MergeDecision> }];
    'import-complete': [data: { session: ImportSession; results: ImportResults }];
    'cancel': [];
}>();

const isLoading = ref(false);
const isImporting = ref(false);
const preview = ref<ImportPreview | null>(null);
const mergeDecisions = ref<Record<number, MergeDecision>>({});
const error = ref<string | null>(null);
const activeTab = ref<'creates' | 'updates'>('creates');

const loadPreview = async () => {
    isLoading.value = true;
    error.value = null;

    try {
        const response = await window.axios.get(
            route('locations.items.import.preview', [props.location.id, props.session.id])
        );

        preview.value = {
            summary: response.data.summary,
            creates: response.data.creates,
            updates: response.data.updates,
        };

        // Initialize merge decisions to 'update' for all updates
        preview.value.updates.forEach((update: UpdatePreviewItem) => {
            mergeDecisions.value[update.row_index] = 'update';
        });

        emit('preview-complete', {
            session: props.session,
            preview: preview.value,
            mergeDecisions: mergeDecisions.value,
        });
    } catch (err: any) {
        error.value = err.response?.data?.message || 'Failed to load preview.';
    } finally {
        isLoading.value = false;
    }
};

const setAllDecisions = (decision: MergeDecision) => {
    if (preview.value) {
        preview.value.updates.forEach((update: UpdatePreviewItem) => {
            mergeDecisions.value[update.row_index] = decision;
        });
    }
};

const getMatchTypeLabel = (matchType: string): string => {
    switch (matchType) {
        case 'sku': return 'SKU Match';
        case 'name_exact': return 'Exact Name';
        case 'name_fuzzy': return 'Similar Name';
        default: return matchType;
    }
};

const getConfidenceColor = (confidence: number): string => {
    if (confidence >= 0.95) return 'text-green-600';
    if (confidence >= 0.8) return 'text-yellow-600';
    return 'text-orange-600';
};

const executeImport = async () => {
    isImporting.value = true;
    error.value = null;

    try {
        const response = await window.axios.post(
            route('locations.items.import.execute', [props.location.id, props.session.id]),
            { merge_decisions: mergeDecisions.value }
        );

        emit('import-complete', {
            session: response.data.session,
            results: response.data.results,
        });
    } catch (err: any) {
        error.value = err.response?.data?.message || 'Import failed. Please try again.';
    } finally {
        isImporting.value = false;
    }
};

onMounted(() => {
    loadPreview();
});
</script>

<template>
    <div>
        <h3 class="text-lg font-medium text-gray-900 mb-2">Preview Import</h3>
        <p class="text-sm text-gray-600 mb-6">
            Review what will be created and updated before confirming the import.
        </p>

        <!-- Loading State -->
        <div v-if="isLoading" class="text-center py-12">
            <div class="animate-spin rounded-full h-12 w-12 border-b-2 border-indigo-600 mx-auto"></div>
            <p class="mt-4 text-gray-600">Analyzing items...</p>
        </div>

        <!-- Preview Content -->
        <div v-else-if="preview">
            <!-- Summary Cards -->
            <div class="grid grid-cols-1 md:grid-cols-3 gap-4 mb-6">
                <div class="bg-gray-50 rounded-lg p-4 text-center">
                    <div class="text-2xl font-bold text-gray-900">{{ preview.summary.total }}</div>
                    <div class="text-sm text-gray-600">Total Items</div>
                </div>
                <div class="bg-green-50 rounded-lg p-4 text-center cursor-pointer" 
                     :class="{ 'ring-2 ring-green-500': activeTab === 'creates' }"
                     @click="activeTab = 'creates'">
                    <div class="text-2xl font-bold text-green-600">{{ preview.summary.creates }}</div>
                    <div class="text-sm text-green-700">New Items</div>
                </div>
                <div class="bg-blue-50 rounded-lg p-4 text-center cursor-pointer"
                     :class="{ 'ring-2 ring-blue-500': activeTab === 'updates' }"
                     @click="activeTab = 'updates'">
                    <div class="text-2xl font-bold text-blue-600">{{ preview.summary.updates }}</div>
                    <div class="text-sm text-blue-700">Updates</div>
                </div>
            </div>

            <!-- Creates Tab -->
            <div v-if="activeTab === 'creates'" class="mb-6">
                <h4 class="font-medium text-gray-900 mb-3">New Items to Create</h4>
                <div v-if="preview.creates.length === 0" class="text-gray-500 italic">
                    No new items will be created.
                </div>
                <div v-else class="border rounded-lg overflow-hidden max-h-64 overflow-y-auto">
                    <table class="min-w-full divide-y divide-gray-200">
                        <thead class="bg-gray-50 sticky top-0">
                            <tr>
                                <th class="px-4 py-2 text-left text-xs font-medium text-gray-500 uppercase">Name</th>
                                <th class="px-4 py-2 text-left text-xs font-medium text-gray-500 uppercase">SKU</th>
                                <th class="px-4 py-2 text-left text-xs font-medium text-gray-500 uppercase">Qty</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-gray-200">
                            <tr v-for="item in preview.creates" :key="item.row_index" class="bg-green-50">
                                <td class="px-4 py-2 text-sm text-gray-900">{{ item.mapped.name }}</td>
                                <td class="px-4 py-2 text-sm text-gray-600">{{ item.mapped.sku || '-' }}</td>
                                <td class="px-4 py-2 text-sm text-gray-600">{{ item.mapped.quantity_on_hand }}</td>
                            </tr>
                        </tbody>
                    </table>
                </div>
            </div>

            <!-- Updates Tab -->
            <div v-if="activeTab === 'updates'" class="mb-6">
                <div class="flex items-center justify-between mb-3">
                    <h4 class="font-medium text-gray-900">Items to Update</h4>
                    <div v-if="preview.updates.length > 0" class="flex gap-2">
                        <button @click="setAllDecisions('update')" class="text-xs text-blue-600 hover:text-blue-800">
                            Update All
                        </button>
                        <span class="text-gray-300">|</span>
                        <button @click="setAllDecisions('skip')" class="text-xs text-gray-600 hover:text-gray-800">
                            Skip All
                        </button>
                    </div>
                </div>
                <div v-if="preview.updates.length === 0" class="text-gray-500 italic">
                    No existing items will be updated.
                </div>
                <div v-else class="space-y-3 max-h-96 overflow-y-auto">
                    <div v-for="update in preview.updates" :key="update.row_index"
                         class="border rounded-lg p-4 bg-blue-50">
                        <div class="flex items-start justify-between mb-2">
                            <div>
                                <span class="font-medium text-gray-900">{{ update.existing_item.name }}</span>
                                <span v-if="update.existing_item.sku" class="text-sm text-gray-500 ml-2">
                                    ({{ update.existing_item.sku }})
                                </span>
                            </div>
                            <div class="flex items-center gap-2">
                                <span class="text-xs px-2 py-0.5 rounded-full bg-surface"
                                      :class="getConfidenceColor(update.match_confidence)">
                                    {{ getMatchTypeLabel(update.match_type) }}
                                    ({{ Math.round(update.match_confidence * 100) }}%)
                                </span>
                                <select v-model="mergeDecisions[update.row_index]"
                                        class="text-sm rounded-md border-gray-300">
                                    <option value="update">Update</option>
                                    <option value="skip">Skip</option>
                                    <option value="create_new">Create New</option>
                                </select>
                            </div>
                        </div>
                        <div v-if="update.changes.length > 0" class="text-sm">
                            <div v-for="change in update.changes" :key="change.field" class="flex gap-2 text-gray-600">
                                <span class="font-medium">{{ change.field }}:</span>
                                <span class="line-through text-red-600">{{ change.old_value ?? '(empty)' }}</span>
                                <span>→</span>
                                <span class="text-green-600">{{ change.new_value }}</span>
                            </div>
                        </div>
                    </div>
                </div>
            </div>
        </div>

        <!-- Error Message -->
        <div v-if="error" class="mt-4 p-3 bg-red-50 border border-red-200 rounded-md">
            <p class="text-sm text-red-800">{{ error }}</p>
        </div>

        <!-- Action Buttons -->
        <div v-if="!isLoading && preview" class="mt-6 flex justify-end gap-3">
            <SecondaryButton @click="$emit('cancel')" :disabled="isImporting">
                Cancel
            </SecondaryButton>
            <PrimaryButton
                @click="executeImport"
                :disabled="isImporting || preview.summary.total === 0"
            >
                <span v-if="isImporting">Importing...</span>
                <span v-else>Confirm Import</span>
            </PrimaryButton>
        </div>
    </div>
</template>
