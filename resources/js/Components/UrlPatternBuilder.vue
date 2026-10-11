<script setup lang="ts">
import { ref, computed, watch, useId } from 'vue';
import TextInput from '@/Components/TextInput.vue';
import InputLabel from '@/Components/InputLabel.vue';
import InputError from '@/Components/InputError.vue';

const model = defineModel<string>({ required: true });

const uid = useId();

const props = defineProps<{
    vendorWebsite?: string | null;
    error?: string;
}>();

const testUrl = ref('');
const showAdvanced = ref(false);

// Pattern templates for common URL structures
const templates = [
    { label: 'Select a template...', value: '', example: '' },
    { label: '/product(s)/{code}', value: '\\/products?\\/([A-Za-z0-9-]+)', example: '/products/14574, /product/1RUE2' },
    { label: '/{identifier}/', value: '\\/([^\\/\\?]+)\\/?', example: '/REV-21-2520/, /91251A518/' },
    { label: '?param={number}', value: '[?&][a-z]+=(\\d+)', example: '?id=133, ?pdid=456' },
    { label: 'Custom pattern', value: 'custom', example: '' },
];

const selectedTemplate = ref('');

// Apply template when selected
watch(selectedTemplate, (newValue) => {
    if (newValue && newValue !== 'custom') {
        model.value = newValue;
    }
});

// Test the pattern against the test URL (using pathname + search, like the actual parser)
const testResult = computed(() => {
    if (!testUrl.value || !model.value) {
        return null;
    }

    try {
        const parsedUrl = new URL(testUrl.value);
        const fullPath = parsedUrl.pathname + parsedUrl.search;
        const regex = new RegExp(model.value, 'i');
        const match = fullPath.match(regex);
        if (match && match[1]) {
            return { success: true, extracted: match[1] };
        } else {
            return { success: false, message: 'No match found' };
        }
    } catch (e) {
        if (e instanceof TypeError) {
            return { success: false, message: 'Invalid URL' };
        }
        return { success: false, message: 'Invalid regex pattern' };
    }
});

// Auto-populate test URL from vendor website if available
watch(() => props.vendorWebsite, (website) => {
    if (website && !testUrl.value) {
        testUrl.value = website;
    }
}, { immediate: true });
</script>

<template>
    <div class="space-y-4">
        <!-- Template Selector -->
        <div>
            <InputLabel :for="`${uid}-template`" value="URL Pattern Template" class="text-sm" />
            <select
                :id="`${uid}-template`"
                v-model="selectedTemplate"
                class="mt-1 block w-full rounded-md border-gray-500 shadow-sm focus:border-brand-500 focus:ring-brand-500 text-sm min-h-[44px]"
            >
                <option v-for="template in templates" :key="template.value" :value="template.value">
                    {{ template.label }}
                    <span v-if="template.example" class="hidden md:inline"> - e.g., {{ template.example }}</span>
                </option>
            </select>
            <p v-if="selectedTemplate && templates.find(t => t.value === selectedTemplate)?.example" class="mt-1 text-xs text-gray-500 md:hidden">
                Example: {{ templates.find(t => t.value === selectedTemplate)?.example }}
            </p>
        </div>

        <!-- Pattern Input -->
        <div>
            <InputLabel :for="`${uid}-pattern`" value="Regex Pattern" class="text-sm" />
            <TextInput
                :id="`${uid}-pattern`"
                v-model="model"
                type="text"
                class="mt-1 block w-full font-mono text-sm min-h-[44px]"
                placeholder="e.g., \/products\/(\d+)"
            />
            <p class="mt-1 text-xs text-gray-500">
                Use a capture group <code class="bg-gray-100 px-1 rounded">()</code> to extract the product number.
            </p>
            <InputError :message="error" class="mt-1" />
        </div>

        <!-- Test Section -->
        <div class="border-t pt-4">
            <InputLabel :for="`${uid}-test-url`" value="Test URL (optional)" class="text-sm" />
            <TextInput
                :id="`${uid}-test-url`"
                v-model="testUrl"
                type="url"
                class="mt-1 block w-full text-sm min-h-[44px]"
                placeholder="Paste a product URL to test the pattern..."
            />

            <!-- Test Result -->
            <div v-if="testResult" class="mt-3">
                <div v-if="testResult.success" class="flex items-start gap-2 text-sm text-green-700 p-3 bg-green-50 rounded-md">
                    <svg class="w-5 h-5 md:w-4 md:h-4 flex-shrink-0 mt-0.5" fill="currentColor" viewBox="0 0 20 20">
                        <path fill-rule="evenodd" d="M10 18a8 8 0 100-16 8 8 0 000 16zm3.707-9.293a1 1 0 00-1.414-1.414L9 10.586 7.707 9.293a1 1 0 00-1.414 1.414l2 2a1 1 0 001.414 0l4-4z" clip-rule="evenodd" />
                    </svg>
                    <div class="flex-1 min-w-0">
                        <span class="block mb-1">Extracted:</span>
                        <code class="block bg-green-100 px-2 py-1 rounded font-mono text-xs break-all">{{ testResult.extracted }}</code>
                    </div>
                </div>
                <div v-else class="flex items-start gap-2 text-sm text-red-700 p-3 bg-red-50 rounded-md">
                    <svg class="w-5 h-5 md:w-4 md:h-4 flex-shrink-0 mt-0.5" fill="currentColor" viewBox="0 0 20 20">
                        <path fill-rule="evenodd" d="M10 18a8 8 0 100-16 8 8 0 000 16zM8.707 7.293a1 1 0 00-1.414 1.414L8.586 10l-1.293 1.293a1 1 0 101.414 1.414L10 11.414l1.293 1.293a1 1 0 001.414-1.414L11.414 10l1.293-1.293a1 1 0 00-1.414-1.414L10 8.586 8.707 7.293z" clip-rule="evenodd" />
                    </svg>
                    <span class="flex-1">{{ testResult.message }}</span>
                </div>
            </div>
            <p v-else-if="testUrl && !model" class="mt-2 text-xs text-gray-500">
                Enter a pattern above to test it.
            </p>
        </div>
    </div>
</template>

