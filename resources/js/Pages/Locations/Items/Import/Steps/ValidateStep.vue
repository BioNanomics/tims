<script setup lang="ts">
import { ref, computed, onMounted } from 'vue';
import PrimaryButton from '@/Components/PrimaryButton.vue';
import SecondaryButton from '@/Components/SecondaryButton.vue';
import type { ImportSession, ValidationResults, InvalidRow } from '@/types/import';

interface Location {
    id: number;
    name: string;
}

const props = defineProps<{
    location: Location;
    session: ImportSession;
}>();

const emit = defineEmits<{
    'validation-complete': [data: { session: ImportSession; validationResults: ValidationResults }];
    'cancel': [];
}>();

const isValidating = ref(false);
const validationResults = ref<ValidationResults | null>(null);
const error = ref<string | null>(null);
const showAllErrors = ref(false);

const validPercentage = computed(() => {
    if (!validationResults.value) return 0;
    const total = validationResults.value.valid_count + validationResults.value.invalid_count;
    return total > 0 ? Math.round((validationResults.value.valid_count / total) * 100) : 0;
});

const displayedErrors = computed(() => {
    if (!validationResults.value) return [];
    const invalid = validationResults.value.invalid_rows;
    return showAllErrors.value ? invalid : invalid.slice(0, 10);
});

const hasMoreErrors = computed(() => {
    if (!validationResults.value) return false;
    return validationResults.value.invalid_rows.length > 10;
});

const canProceed = computed(() => {
    return validationResults.value && validationResults.value.valid_count > 0;
});

const runValidation = async () => {
    isValidating.value = true;
    error.value = null;

    try {
        const response = await window.axios.get(
            route('locations.items.import.validate', [props.location.id, props.session.id])
        );

        validationResults.value = {
            valid_count: response.data.summary.valid,
            invalid_count: response.data.summary.invalid,
            valid_rows: response.data.valid_rows || [],
            invalid_rows: response.data.invalid_rows || [],
        };
    } catch (err: any) {
        error.value = err.response?.data?.message || 'Validation failed. Please try again.';
    } finally {
        isValidating.value = false;
    }
};

const downloadErrorReport = () => {
    window.location.href = route('locations.items.import.errors', [props.location.id, props.session.id]);
};

// Format field names for display (e.g., "quantity_on_hand" -> "Quantity")
const formatFieldName = (field: string): string => {
    if (!field || field === '-') return '-';

    // Handle custom fields
    if (field.startsWith('custom:')) {
        return field.replace('custom:', '');
    }

    // Map internal field names to display names
    const fieldMap: Record<string, string> = {
        name: 'Name',
        sku: 'SKU',
        price: 'Price',
        quantity_on_hand: 'Quantity',
        restock_threshold: 'Restock Threshold',
        consumable: 'Consumable',
        notes: 'Notes',
        storage_location: 'Storage Location',
    };

    return fieldMap[field] || field;
};

const proceed = () => {
    if (validationResults.value) {
        emit('validation-complete', {
            session: props.session,
            validationResults: validationResults.value,
        });
    }
};

onMounted(() => {
    runValidation();
});
</script>

<template>
    <div>
        <h3 class="text-lg font-medium text-gray-900 mb-2">Validate Data</h3>
        <p class="text-sm text-gray-600 mb-6">
            Checking your data for errors before import.
        </p>

        <!-- Loading State -->
        <div v-if="isValidating" class="text-center py-12">
            <div class="animate-spin rounded-full h-12 w-12 border-b-2 border-indigo-600 mx-auto"></div>
            <p class="mt-4 text-gray-600">Validating your data...</p>
        </div>

        <!-- Validation Results -->
        <div v-else-if="validationResults">
            <!-- Summary -->
            <div class="grid grid-cols-1 md:grid-cols-3 gap-4 mb-6">
                <div class="bg-gray-50 rounded-lg p-4 text-center">
                    <div class="text-2xl font-bold text-gray-900">
                        {{ validationResults.valid_count + validationResults.invalid_count }}
                    </div>
                    <div class="text-sm text-gray-600">Total Rows</div>
                </div>
                <div class="bg-green-50 rounded-lg p-4 text-center">
                    <div class="text-2xl font-bold text-green-600">
                        {{ validationResults.valid_count }}
                    </div>
                    <div class="text-sm text-green-700">Valid Rows</div>
                </div>
                <div class="rounded-lg p-4 text-center" :class="validationResults.invalid_count > 0 ? 'bg-red-50' : 'bg-gray-50'">
                    <div class="text-2xl font-bold" :class="validationResults.invalid_count > 0 ? 'text-red-600' : 'text-gray-600'">
                        {{ validationResults.invalid_count }}
                    </div>
                    <div class="text-sm" :class="validationResults.invalid_count > 0 ? 'text-red-700' : 'text-gray-600'">
                        Invalid Rows
                    </div>
                </div>
            </div>

            <!-- Progress Bar -->
            <div class="mb-6">
                <div class="flex justify-between text-sm mb-1">
                    <span class="text-gray-600">Validation Progress</span>
                    <span class="font-medium">{{ validPercentage }}% valid</span>
                </div>
                <div class="w-full bg-gray-200 rounded-full h-3">
                    <div
                        class="h-3 rounded-full transition-all duration-500"
                        :class="validPercentage === 100 ? 'bg-green-500' : 'bg-indigo-600'"
                        :style="{ width: validPercentage + '%' }"
                    ></div>
                </div>
            </div>

            <!-- Error Details -->
            <div v-if="validationResults.invalid_count > 0" class="mb-6">
                <div class="flex items-center justify-between mb-3">
                    <h4 class="font-medium text-gray-900">Errors Found</h4>
                    <button
                        @click="downloadErrorReport"
                        class="text-sm text-indigo-600 hover:text-indigo-800 flex items-center"
                    >
                        <svg class="h-4 w-4 mr-1" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M4 16v1a3 3 0 003 3h10a3 3 0 003-3v-1m-4-4l-4 4m0 0l-4-4m4 4V4" />
                        </svg>
                        Download Error Report
                    </button>
                </div>

                <div class="border rounded-lg overflow-hidden">
                    <table class="min-w-full divide-y divide-gray-200">
                        <thead class="bg-gray-50">
                            <tr>
                                <th class="px-4 py-2 text-left text-xs font-medium text-gray-500 uppercase">Row</th>
                                <th class="px-4 py-2 text-left text-xs font-medium text-gray-500 uppercase">Field</th>
                                <th class="px-4 py-2 text-left text-xs font-medium text-gray-500 uppercase">Error</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-gray-200">
                            <template v-for="row in displayedErrors" :key="row.row_index">
                                <tr v-for="(err, idx) in row.errors" :key="`${row.row_index}-${idx}`" class="bg-red-50">
                                    <td class="px-4 py-2 text-sm text-gray-900">{{ row.row_index + 2 }}</td>
                                    <td class="px-4 py-2 text-sm text-gray-600">{{ formatFieldName(typeof err === 'string' ? '-' : err.field) }}</td>
                                    <td class="px-4 py-2 text-sm text-red-700">{{ typeof err === 'string' ? err : err.message }}</td>
                                </tr>
                            </template>
                        </tbody>
                    </table>
                </div>

                <div v-if="hasMoreErrors && !showAllErrors" class="mt-2 text-center">
                    <button
                        @click="showAllErrors = true"
                        class="text-sm text-indigo-600 hover:text-indigo-800"
                    >
                        Show all {{ validationResults.invalid_rows.length }} errors
                    </button>
                </div>
            </div>

            <!-- Success Message -->
            <div v-if="validationResults.invalid_count === 0" class="mb-6 p-4 bg-green-50 border border-green-200 rounded-lg">
                <div class="flex items-center">
                    <svg class="h-5 w-5 text-green-500 mr-2" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 12l2 2 4-4m6 2a9 9 0 11-18 0 9 9 0 0118 0z" />
                    </svg>
                    <span class="text-green-800 font-medium">All rows are valid!</span>
                </div>
            </div>
        </div>

        <!-- Error Message -->
        <div v-if="error" class="mt-4 p-3 bg-red-50 border border-red-200 rounded-md">
            <p class="text-sm text-red-800">{{ error }}</p>
        </div>

        <!-- Action Buttons -->
        <div v-if="!isValidating" class="mt-6 flex justify-end gap-3">
            <SecondaryButton @click="$emit('cancel')">
                Cancel
            </SecondaryButton>
            <PrimaryButton
                @click="proceed"
                :disabled="!canProceed"
            >
                <span v-if="validationResults?.invalid_count === 0">Continue</span>
                <span v-else>Proceed with {{ validationResults?.valid_count }} valid rows</span>
            </PrimaryButton>
        </div>
    </div>
</template>
