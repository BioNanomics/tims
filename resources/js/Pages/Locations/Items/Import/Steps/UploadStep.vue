<script setup lang="ts">
import { ref, computed } from 'vue';
import PrimaryButton from '@/Components/PrimaryButton.vue';
import SecondaryButton from '@/Components/SecondaryButton.vue';
import type { ImportSession, ImportableField } from '@/types/import';

interface Location {
    id: number;
    name: string;
}

const props = defineProps<{
    location: Location;
    importableFields: ImportableField[];
    session: ImportSession | null;
}>();

const emit = defineEmits<{
    'upload-complete': [data: { session: ImportSession; headers: string[]; sampleRows: Record<string, string>[] }];
    'cancel': [];
}>();

const fileInput = ref<HTMLInputElement | null>(null);
const selectedFile = ref<File | null>(null);
const isDragOver = ref(false);
const isUploading = ref(false);
const uploadProgress = ref(0);
const error = ref<string | null>(null);

const acceptedTypes = '.csv,.xlsx';
const maxFileSize = 5 * 1024 * 1024; // 5MB

const formattedFileSize = computed(() => {
    if (!selectedFile.value) return '';
    const bytes = selectedFile.value.size;
    if (bytes < 1024) return bytes + ' B';
    if (bytes < 1024 * 1024) return (bytes / 1024).toFixed(1) + ' KB';
    return (bytes / (1024 * 1024)).toFixed(2) + ' MB';
});

const validateFile = (file: File): string | null => {
    const extension = file.name.split('.').pop()?.toLowerCase();
    if (!extension || !['csv', 'xlsx'].includes(extension)) {
        return 'Invalid file type. Please upload a CSV or XLSX file.';
    }
    if (file.size > maxFileSize) {
        return 'File is too large. Maximum size is 5MB.';
    }
    return null;
};

const handleFileSelect = (event: Event) => {
    const input = event.target as HTMLInputElement;
    if (input.files && input.files[0]) {
        const file = input.files[0];
        const validationError = validateFile(file);
        if (validationError) {
            error.value = validationError;
            selectedFile.value = null;
        } else {
            error.value = null;
            selectedFile.value = file;
        }
    }
};

const handleDragOver = (event: DragEvent) => {
    event.preventDefault();
    isDragOver.value = true;
};

const handleDragLeave = () => {
    isDragOver.value = false;
};

const handleDrop = (event: DragEvent) => {
    event.preventDefault();
    isDragOver.value = false;
    
    if (event.dataTransfer?.files && event.dataTransfer.files[0]) {
        const file = event.dataTransfer.files[0];
        const validationError = validateFile(file);
        if (validationError) {
            error.value = validationError;
            selectedFile.value = null;
        } else {
            error.value = null;
            selectedFile.value = file;
        }
    }
};

const openFileBrowser = () => {
    fileInput.value?.click();
};

const uploadFile = async () => {
    if (!selectedFile.value) return;

    isUploading.value = true;
    error.value = null;
    uploadProgress.value = 0;

    const formData = new FormData();
    formData.append('file', selectedFile.value);

    try {
        // Upload the file
        console.log('Starting file upload...', {
            fileName: selectedFile.value.name,
            fileSize: selectedFile.value.size,
            fileType: selectedFile.value.type,
        });

        const uploadResponse = await window.axios.post(
            route('locations.items.import.upload', props.location.id),
            formData,
            {
                headers: { 'Content-Type': 'multipart/form-data' },
                onUploadProgress: (progressEvent) => {
                    if (progressEvent.total) {
                        uploadProgress.value = Math.round((progressEvent.loaded * 100) / progressEvent.total);
                    }
                },
            }
        );

        console.log('Upload successful, response:', uploadResponse.data);

        const session = uploadResponse.data.session as ImportSession;

        // Parse the file to get headers and sample data
        console.log('Starting file parse...', { sessionId: session.id });

        const parseResponse = await window.axios.get(
            route('locations.items.import.parse', [props.location.id, session.id])
        );

        console.log('Parse successful, response:', parseResponse.data);

        emit('upload-complete', {
            session: parseResponse.data.session,
            headers: parseResponse.data.headers,
            sampleRows: parseResponse.data.sample_rows,
        });
    } catch (err: any) {
        console.error('Upload/Parse error:', {
            error: err,
            response: err.response,
            responseData: err.response?.data,
            status: err.response?.status,
            message: err.message,
        });

        // Try to extract the most specific error message
        if (err.response?.data?.message) {
            error.value = err.response.data.message;
        } else if (err.response?.data?.error) {
            error.value = err.response.data.error;
        } else if (err.response?.data?.errors?.file) {
            error.value = err.response.data.errors.file[0];
        } else if (err.response?.status === 413) {
            error.value = 'File is too large. Maximum size is 5MB.';
        } else if (err.response?.status === 422) {
            error.value = 'Validation failed. Please check your file format.';
        } else if (err.response?.status === 500) {
            error.value = 'Server error occurred. Please check the logs for details.';
        } else if (err.message) {
            error.value = `Error: ${err.message}`;
        } else {
            error.value = 'An error occurred while uploading the file. Please check the browser console for details.';
        }
    } finally {
        isUploading.value = false;
    }
};

const downloadTemplate = async () => {
    window.location.href = route('locations.items.import.template', props.location.id);
};

const clearFile = () => {
    selectedFile.value = null;
    error.value = null;
    if (fileInput.value) {
        fileInput.value.value = '';
    }
};
</script>

<template>
    <div>
        <h3 class="text-lg font-medium text-gray-900 mb-2">Upload Import File</h3>
        <p class="text-sm text-gray-600 mb-6">
            Upload a CSV or Excel file containing your items. The first row should contain column headers.
        </p>

        <!-- Download Template Button -->
        <div class="mb-6">
            <button
                @click="downloadTemplate"
                class="inline-flex items-center text-sm text-indigo-600 hover:text-indigo-800"
            >
                <svg class="h-4 w-4 mr-1" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M4 16v1a3 3 0 003 3h10a3 3 0 003-3v-1m-4-4l-4 4m0 0l-4-4m4 4V4" />
                </svg>
                Download Template
            </button>
            <span class="text-xs text-gray-500 ml-2">— Pre-formatted file with all available columns</span>
        </div>

        <!-- Hidden File Input -->
        <input
            ref="fileInput"
            type="file"
            :accept="acceptedTypes"
            class="hidden"
            @change="handleFileSelect"
        />

        <!-- Drag and Drop Zone -->
        <div
            @dragover="handleDragOver"
            @dragleave="handleDragLeave"
            @drop="handleDrop"
            @click="openFileBrowser"
            :class="[
                'border-2 border-dashed rounded-lg p-8 text-center cursor-pointer transition-colors',
                isDragOver ? 'border-indigo-500 bg-indigo-50' : 'border-gray-300 hover:border-gray-400',
                selectedFile ? 'bg-green-50 border-green-300' : ''
            ]"
        >
            <template v-if="!selectedFile">
                <svg class="mx-auto h-12 w-12 text-gray-400" stroke="currentColor" fill="none" viewBox="0 0 48 48">
                    <path d="M28 8H12a4 4 0 00-4 4v20m32-12v8m0 0v8a4 4 0 01-4 4H12a4 4 0 01-4-4v-4m32-4l-3.172-3.172a4 4 0 00-5.656 0L28 28M8 32l9.172-9.172a4 4 0 015.656 0L28 28m0 0l4 4m4-24h8m-4-4v8m-12 4h.02" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" />
                </svg>
                <div class="mt-4">
                    <span class="text-indigo-600 font-medium">Click to upload</span>
                    <span class="text-gray-500"> or drag and drop</span>
                </div>
                <p class="text-xs text-gray-500 mt-2">CSV or XLSX files up to 5MB</p>
            </template>
            <template v-else>
                <svg class="mx-auto h-12 w-12 text-green-500" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 12l2 2 4-4m6 2a9 9 0 11-18 0 9 9 0 0118 0z" />
                </svg>
                <div class="mt-4">
                    <span class="font-medium text-gray-900">{{ selectedFile.name }}</span>
                    <span class="text-gray-500 text-sm ml-2">({{ formattedFileSize }})</span>
                </div>
                <button
                    @click.stop="clearFile"
                    class="mt-2 text-sm text-red-600 hover:text-red-800"
                >
                    Remove file
                </button>
            </template>
        </div>

        <!-- Upload Progress -->
        <div v-if="isUploading" class="mt-4">
            <div class="flex items-center justify-between text-sm text-gray-600 mb-1">
                <span>Uploading...</span>
                <span>{{ uploadProgress }}%</span>
            </div>
            <div class="w-full bg-gray-200 rounded-full h-2">
                <div
                    class="bg-indigo-600 h-2 rounded-full transition-all duration-300"
                    :style="{ width: uploadProgress + '%' }"
                ></div>
            </div>
        </div>

        <!-- Error Message -->
        <div v-if="error" class="mt-4 p-3 bg-red-50 border border-red-200 rounded-md">
            <p class="text-sm text-red-800">{{ error }}</p>
        </div>

        <!-- Importable Fields Info -->
        <div class="mt-6 p-4 bg-gray-50 rounded-lg">
            <h4 class="text-sm font-medium text-gray-700 mb-2">Available Fields</h4>
            <div class="flex flex-wrap gap-2">
                <span
                    v-for="field in importableFields"
                    :key="field.name"
                    :class="[
                        'inline-flex items-center px-2.5 py-0.5 rounded-full text-xs font-medium',
                        field.required ? 'bg-red-100 text-red-800' : 'bg-gray-100 text-gray-800'
                    ]"
                >
                    {{ field.label }}
                    <span v-if="field.required" class="ml-1">*</span>
                </span>
            </div>
            <p class="text-xs text-gray-500 mt-2">* Required fields</p>
        </div>

        <!-- Action Buttons -->
        <div class="mt-6 flex justify-end gap-3">
            <SecondaryButton @click="$emit('cancel')" :disabled="isUploading">
                Cancel
            </SecondaryButton>
            <PrimaryButton
                @click="uploadFile"
                :disabled="!selectedFile || isUploading"
            >
                <span v-if="isUploading">Uploading...</span>
                <span v-else>Upload & Continue</span>
            </PrimaryButton>
        </div>
    </div>
</template>

