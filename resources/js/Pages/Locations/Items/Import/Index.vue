<script setup lang="ts">
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import { Head, Link } from '@inertiajs/vue3';
import { ref, computed } from 'vue';
import PrimaryButton from '@/Components/PrimaryButton.vue';
import SecondaryButton from '@/Components/SecondaryButton.vue';
import UploadStep from './Steps/UploadStep.vue';
import MapColumnsStep from './Steps/MapColumnsStep.vue';
import ValidateStep from './Steps/ValidateStep.vue';
import PreviewStep from './Steps/PreviewStep.vue';
import CompleteStep from './Steps/CompleteStep.vue';
import type { 
    ImportSession, 
    ImportableField, 
    ImportStep, 
    ImportWizardState,
    ValidationResults,
    ImportPreview,
    ImportResults,
    MergeDecision
} from '@/types/import';

interface Location {
    id: number;
    name: string;
}

const props = defineProps<{
    location: Location;
    activeSessions: ImportSession[];
    importableFields: ImportableField[];
}>();

// Wizard state
const wizardState = ref<ImportWizardState>({
    currentStep: 'upload',
    session: null,
    headers: [],
    sampleRows: [],
    mappings: {},
    validationResults: null,
    preview: null,
    mergeDecisions: {},
    results: null,
});

// Resume an existing session if available
const resumeSession = async (session: ImportSession) => {
    wizardState.value.session = session;

    // Determine which step to resume at based on session status
    if (session.status === 'uploaded') {
        wizardState.value.currentStep = 'upload';
    } else if (session.status === 'parsed') {
        // Need to load headers and sample data for mapping step
        try {
            const response = await window.axios.get(
                route('locations.items.import.parse', [props.location.id, session.id])
            );
            wizardState.value.headers = response.data.headers;
            wizardState.value.sampleRows = response.data.sample_rows;
        } catch (err) {
            console.error('Failed to load session data:', err);
        }
        wizardState.value.currentStep = 'map';
    } else if (session.status === 'mapped') {
        wizardState.value.currentStep = 'validate';
    } else if (session.status === 'validated') {
        wizardState.value.currentStep = 'preview';
    }
};

// Step definitions for progress indicator
const steps: { key: ImportStep; label: string }[] = [
    { key: 'upload', label: 'Upload' },
    { key: 'map', label: 'Map Columns' },
    { key: 'validate', label: 'Validate' },
    { key: 'preview', label: 'Preview' },
    { key: 'complete', label: 'Complete' },
];

const currentStepIndex = computed(() => 
    steps.findIndex(s => s.key === wizardState.value.currentStep)
);

const isStepComplete = (stepKey: ImportStep) => {
    const stepIndex = steps.findIndex(s => s.key === stepKey);
    return stepIndex < currentStepIndex.value;
};

const isStepActive = (stepKey: ImportStep) => {
    return stepKey === wizardState.value.currentStep;
};

// Event handlers from child components
const handleUploadComplete = (data: { 
    session: ImportSession; 
    headers: string[]; 
    sampleRows: Record<string, string>[] 
}) => {
    wizardState.value.session = data.session;
    wizardState.value.headers = data.headers;
    wizardState.value.sampleRows = data.sampleRows;
    wizardState.value.currentStep = 'map';
};

const handleMappingComplete = (data: { 
    session: ImportSession; 
    mappings: Record<string, string> 
}) => {
    wizardState.value.session = data.session;
    wizardState.value.mappings = data.mappings;
    wizardState.value.currentStep = 'validate';
};

const handleValidationComplete = (data: { 
    session: ImportSession; 
    validationResults: ValidationResults 
}) => {
    wizardState.value.session = data.session;
    wizardState.value.validationResults = data.validationResults;
    wizardState.value.currentStep = 'preview';
};

const handlePreviewComplete = (data: { 
    session: ImportSession; 
    preview: ImportPreview;
    mergeDecisions: Record<number, MergeDecision> 
}) => {
    wizardState.value.session = data.session;
    wizardState.value.preview = data.preview;
    wizardState.value.mergeDecisions = data.mergeDecisions;
};

const handleImportComplete = (data: { 
    session: ImportSession; 
    results: ImportResults 
}) => {
    wizardState.value.session = data.session;
    wizardState.value.results = data.results;
    wizardState.value.currentStep = 'complete';
};

const handleCancel = () => {
    // Reset wizard state
    wizardState.value = {
        currentStep: 'upload',
        session: null,
        headers: [],
        sampleRows: [],
        mappings: {},
        validationResults: null,
        preview: null,
        mergeDecisions: {},
        results: null,
    };
};

const startNewImport = () => {
    handleCancel();
};
</script>

<template>
    <Head title="Import Items" />

    <AuthenticatedLayout>
        <template #header>
            <div class="flex items-center justify-between">
                <div class="flex items-center gap-4">
                    <Link :href="route('locations.items.index', location.id)" class="text-gray-500 hover:text-gray-700">
                        <svg class="h-5 w-5" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M15 19l-7-7 7-7" />
                        </svg>
                    </Link>
                    <h2 class="text-xl font-semibold leading-tight text-gray-800">
                        Import Items - {{ location.name }}
                    </h2>
                </div>
            </div>
        </template>

        <div class="py-12">
            <div class="mx-auto max-w-5xl sm:px-6 lg:px-8">
                <!-- Progress Steps -->
                <nav aria-label="Progress" class="mb-8">
                    <ol role="list" class="flex items-center justify-center">
                        <li v-for="(step, index) in steps" :key="step.key"
                            :class="[index !== steps.length - 1 ? 'pr-8 sm:pr-20' : '', 'relative']">
                            <!-- Completed step -->
                            <template v-if="isStepComplete(step.key)">
                                <div class="absolute inset-0 flex items-center" aria-hidden="true" v-if="index !== steps.length - 1">
                                    <div class="h-0.5 w-full bg-indigo-600"></div>
                                </div>
                                <div class="relative flex h-8 w-8 items-center justify-center rounded-full bg-indigo-600">
                                    <svg class="h-5 w-5 text-white" viewBox="0 0 20 20" fill="currentColor">
                                        <path fill-rule="evenodd" d="M16.707 5.293a1 1 0 010 1.414l-8 8a1 1 0 01-1.414 0l-4-4a1 1 0 011.414-1.414L8 12.586l7.293-7.293a1 1 0 011.414 0z" clip-rule="evenodd" />
                                    </svg>
                                </div>
                            </template>
                            <!-- Current step -->
                            <template v-else-if="isStepActive(step.key)">
                                <div class="absolute inset-0 flex items-center" aria-hidden="true" v-if="index !== steps.length - 1">
                                    <div class="h-0.5 w-full bg-gray-200"></div>
                                </div>
                                <div class="relative flex h-8 w-8 items-center justify-center rounded-full border-2 border-indigo-600 bg-white">
                                    <span class="h-2.5 w-2.5 rounded-full bg-indigo-600"></span>
                                </div>
                            </template>
                            <!-- Upcoming step -->
                            <template v-else>
                                <div class="absolute inset-0 flex items-center" aria-hidden="true" v-if="index !== steps.length - 1">
                                    <div class="h-0.5 w-full bg-gray-200"></div>
                                </div>
                                <div class="relative flex h-8 w-8 items-center justify-center rounded-full border-2 border-gray-300 bg-white">
                                    <span class="h-2.5 w-2.5 rounded-full bg-transparent"></span>
                                </div>
                            </template>
                            <span class="absolute -bottom-6 left-1/2 -translate-x-1/2 whitespace-nowrap text-xs font-medium"
                                  :class="isStepActive(step.key) || isStepComplete(step.key) ? 'text-indigo-600' : 'text-gray-500'">
                                {{ step.label }}
                            </span>
                        </li>
                    </ol>
                </nav>

                <!-- Active Sessions Alert -->
                <div v-if="activeSessions.length > 0 && wizardState.currentStep === 'upload' && !wizardState.session"
                     class="mb-6 rounded-md bg-yellow-50 p-4">
                    <div class="flex">
                        <div class="flex-shrink-0">
                            <svg class="h-5 w-5 text-yellow-400" viewBox="0 0 20 20" fill="currentColor">
                                <path fill-rule="evenodd" d="M8.257 3.099c.765-1.36 2.722-1.36 3.486 0l5.58 9.92c.75 1.334-.213 2.98-1.742 2.98H4.42c-1.53 0-2.493-1.646-1.743-2.98l5.58-9.92zM11 13a1 1 0 11-2 0 1 1 0 012 0zm-1-8a1 1 0 00-1 1v3a1 1 0 002 0V6a1 1 0 00-1-1z" clip-rule="evenodd" />
                            </svg>
                        </div>
                        <div class="ml-3">
                            <h3 class="text-sm font-medium text-yellow-800">You have {{ activeSessions.length }} in-progress import(s)</h3>
                            <div class="mt-2 text-sm text-yellow-700">
                                <ul class="list-disc pl-5 space-y-1">
                                    <li v-for="session in activeSessions" :key="session.id">
                                        <button @click="resumeSession(session)" class="text-yellow-800 underline hover:text-yellow-900">
                                            {{ session.file_name }} ({{ session.status }})
                                        </button>
                                    </li>
                                </ul>
                            </div>
                        </div>
                    </div>
                </div>

                <!-- Main Content Card -->
                <div class="bg-white overflow-hidden shadow-sm sm:rounded-lg">
                    <div class="p-6">
                        <!-- Upload Step -->
                        <UploadStep
                            v-if="wizardState.currentStep === 'upload'"
                            :location="location"
                            :importable-fields="importableFields"
                            :session="wizardState.session"
                            @upload-complete="handleUploadComplete"
                            @cancel="handleCancel"
                        />

                        <!-- Map Columns Step -->
                        <MapColumnsStep
                            v-else-if="wizardState.currentStep === 'map'"
                            :location="location"
                            :session="wizardState.session!"
                            :headers="wizardState.headers"
                            :sample-rows="wizardState.sampleRows"
                            :importable-fields="importableFields"
                            @mapping-complete="handleMappingComplete"
                            @cancel="handleCancel"
                        />

                        <!-- Validate Step -->
                        <ValidateStep
                            v-else-if="wizardState.currentStep === 'validate'"
                            :location="location"
                            :session="wizardState.session!"
                            @validation-complete="handleValidationComplete"
                            @cancel="handleCancel"
                        />

                        <!-- Preview Step -->
                        <PreviewStep
                            v-else-if="wizardState.currentStep === 'preview'"
                            :location="location"
                            :session="wizardState.session!"
                            :validation-results="wizardState.validationResults!"
                            @preview-complete="handlePreviewComplete"
                            @import-complete="handleImportComplete"
                            @cancel="handleCancel"
                        />

                        <!-- Complete Step -->
                        <CompleteStep
                            v-else-if="wizardState.currentStep === 'complete'"
                            :location="location"
                            :session="wizardState.session!"
                            :results="wizardState.results!"
                            @start-new="startNewImport"
                        />
                    </div>
                </div>
            </div>
        </div>
    </AuthenticatedLayout>
</template>

