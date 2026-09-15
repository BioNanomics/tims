<script setup lang="ts">
import { ref, computed, onMounted } from 'vue';
import PrimaryButton from '@/Components/PrimaryButton.vue';
import SecondaryButton from '@/Components/SecondaryButton.vue';
import type { ImportSession, ImportableField, SuggestedMapping } from '@/types/import';

interface Location {
    id: number;
    name: string;
}

const props = defineProps<{
    location: Location;
    session: ImportSession;
    headers: string[];
    sampleRows: Record<string, string>[];
    importableFields: ImportableField[];
}>();

const emit = defineEmits<{
    'mapping-complete': [data: { session: ImportSession; mappings: Record<string, string> }];
    'cancel': [];
}>();

const mappings = ref<Record<string, string>>({});
const suggestedMappings = ref<SuggestedMapping[]>([]);
const isLoading = ref(false);
const isSaving = ref(false);
const error = ref<string | null>(null);

// Get sample values for a header (first 3 non-empty values)
const getSampleValues = (header: string): string[] => {
    return props.sampleRows
        .map(row => row[header])
        .filter(v => v && v.trim() !== '')
        .slice(0, 3);
};

// Build field options for dropdown
const fieldOptions = computed(() => {
    const options = [{ value: '', label: 'Skip this column' }];
    props.importableFields.forEach(field => {
        options.push({
            value: field.name,
            label: field.label + (field.required ? ' *' : ''),
        });
    });
    return options;
});

// Check if all required fields are mapped
const requiredFieldsMapped = computed(() => {
    const requiredFields = props.importableFields
        .filter(f => f.required)
        .map(f => f.name);
    const mappedFields = Object.values(mappings.value).filter(v => v !== '');
    return requiredFields.every(rf => mappedFields.includes(rf));
});

// Check for duplicate mappings
const duplicateMappings = computed(() => {
    const mapped = Object.values(mappings.value).filter(v => v !== '');
    const duplicates = mapped.filter((item, index) => mapped.indexOf(item) !== index);
    return [...new Set(duplicates)];
});

const hasValidMappings = computed(() => {
    return requiredFieldsMapped.value && duplicateMappings.value.length === 0;
});

// Load suggested mappings from backend
const loadSuggestedMappings = async () => {
    isLoading.value = true;
    try {
        const response = await window.axios.get(
            route('locations.items.import.suggested-mappings', [props.location.id, props.session.id])
        );

        // Backend returns suggestions as an object keyed by header name
        const suggestionsData = response.data.suggestions;

        // Convert to array format and apply mappings
        const suggestionsArray: SuggestedMapping[] = [];
        for (const header of Object.keys(suggestionsData)) {
            const suggestion = suggestionsData[header];
            suggestionsArray.push({
                header,
                suggested_field: suggestion.suggested_field,
                confidence: suggestion.confidence === 'high' ? 1.0 :
                           suggestion.confidence === 'medium' ? 0.7 : 0.5,
                sample_values: suggestion.sample_values || [],
            });

            // Apply high-confidence mappings automatically
            if (suggestion.suggested_field && suggestion.confidence === 'high') {
                mappings.value[header] = suggestion.suggested_field;
            } else {
                mappings.value[header] = '';
            }
        }
        suggestedMappings.value = suggestionsArray;
    } catch (err: any) {
        error.value = 'Failed to load suggested mappings.';
        console.error('Suggested mappings error:', err);
    } finally {
        isLoading.value = false;
    }
};

// Save mappings and proceed
const saveMappings = async () => {
    if (!hasValidMappings.value) return;

    isSaving.value = true;
    error.value = null;

    try {
        const response = await window.axios.post(
            route('locations.items.import.mapping', [props.location.id, props.session.id]),
            { mappings: mappings.value }
        );

        emit('mapping-complete', {
            session: response.data.session,
            mappings: mappings.value,
        });
    } catch (err: any) {
        if (err.response?.data?.errors) {
            const errors = err.response.data.errors;
            error.value = Object.values(errors).flat().join(', ');
        } else {
            error.value = err.response?.data?.message || 'Failed to save mappings.';
        }
    } finally {
        isSaving.value = false;
    }
};

onMounted(() => {
    loadSuggestedMappings();
});
</script>

<template>
    <div>
        <h3 class="text-lg font-medium text-gray-900 mb-2">Map Columns</h3>
        <p class="text-sm text-gray-600 mb-6">
            Match each column from your file to the corresponding field. Required fields are marked with *.
        </p>

        <!-- Loading State -->
        <div v-if="isLoading" class="text-center py-8">
            <div class="animate-spin rounded-full h-8 w-8 border-b-2 border-indigo-600 mx-auto"></div>
            <p class="mt-2 text-sm text-gray-600">Analyzing your file...</p>
        </div>

        <!-- Mapping Table -->
        <div v-else class="overflow-x-auto">
            <table class="min-w-full divide-y divide-gray-200">
                <thead class="bg-gray-50">
                    <tr>
                        <th class="px-4 py-3 text-left text-xs font-medium text-gray-500 uppercase">File Column</th>
                        <th class="px-4 py-3 text-left text-xs font-medium text-gray-500 uppercase">Sample Values</th>
                        <th class="px-4 py-3 text-left text-xs font-medium text-gray-500 uppercase">Map To Field</th>
                    </tr>
                </thead>
                <tbody class="bg-surface divide-y divide-gray-200">
                    <tr v-for="header in headers" :key="header">
                        <td class="px-4 py-3 whitespace-nowrap">
                            <span class="font-medium text-gray-900">{{ header }}</span>
                        </td>
                        <td class="px-4 py-3">
                            <div class="flex flex-wrap gap-1">
                                <span
                                    v-for="(value, idx) in getSampleValues(header)"
                                    :key="idx"
                                    class="inline-block px-2 py-0.5 bg-gray-100 text-gray-700 text-xs rounded truncate max-w-[150px]"
                                    :title="value"
                                >
                                    {{ value }}
                                </span>
                                <span v-if="getSampleValues(header).length === 0" class="text-gray-400 text-sm italic">
                                    (empty)
                                </span>
                            </div>
                        </td>
                        <td class="px-4 py-3">
                            <select
                                v-model="mappings[header]"
                                class="block w-full rounded-md border-gray-300 shadow-sm focus:border-indigo-500 focus:ring-indigo-500 text-sm"
                                :class="{ 'border-red-300': duplicateMappings.includes(mappings[header]) }"
                            >
                                <option v-for="option in fieldOptions" :key="option.value" :value="option.value">
                                    {{ option.label }}
                                </option>
                            </select>
                        </td>
                    </tr>
                </tbody>
            </table>
        </div>

        <!-- Validation Messages -->
        <div v-if="!isLoading" class="mt-4 space-y-2">
            <div v-if="!requiredFieldsMapped" class="p-3 bg-yellow-50 border border-yellow-200 rounded-md">
                <p class="text-sm text-yellow-800">
                    ⚠️ Please map all required fields:
                    <span class="font-medium">
                        {{ importableFields.filter(f => f.required).map(f => f.label).join(', ') }}
                    </span>
                </p>
            </div>
            <div v-if="duplicateMappings.length > 0" class="p-3 bg-red-50 border border-red-200 rounded-md">
                <p class="text-sm text-red-800">
                    ❌ Duplicate mappings detected. Each field can only be mapped once.
                </p>
            </div>
        </div>

        <!-- Error Message -->
        <div v-if="error" class="mt-4 p-3 bg-red-50 border border-red-200 rounded-md">
            <p class="text-sm text-red-800">{{ error }}</p>
        </div>

        <!-- Action Buttons -->
        <div class="mt-6 flex justify-end gap-3">
            <SecondaryButton @click="$emit('cancel')" :disabled="isSaving">
                Cancel
            </SecondaryButton>
            <PrimaryButton
                @click="saveMappings"
                :disabled="!hasValidMappings || isSaving"
            >
                <span v-if="isSaving">Saving...</span>
                <span v-else>Save & Continue</span>
            </PrimaryButton>
        </div>
    </div>
</template>

