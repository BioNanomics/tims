<script setup lang="ts">
import { computed } from 'vue';
import { Link } from '@inertiajs/vue3';
import PrimaryButton from '@/Components/PrimaryButton.vue';
import SecondaryButton from '@/Components/SecondaryButton.vue';
import type { ImportSession, ImportResults } from '@/types/import';

interface Location {
    id: number;
    name: string;
}

const props = defineProps<{
    location: Location;
    session: ImportSession;
    results: ImportResults;
}>();

const emit = defineEmits<{
    'start-new': [];
}>();

const totalProcessed = computed(() => {
    return props.results.created + props.results.updated + props.results.skipped + props.results.failed;
});

const successRate = computed(() => {
    const successful = props.results.created + props.results.updated;
    return totalProcessed.value > 0 ? Math.round((successful / totalProcessed.value) * 100) : 0;
});

const hasErrors = computed(() => {
    return props.results.failed > 0;
});
</script>

<template>
    <div class="text-center">
        <!-- Success Icon -->
        <div v-if="!hasErrors" class="mx-auto flex items-center justify-center h-16 w-16 rounded-full bg-green-100 mb-6">
            <svg class="h-10 w-10 text-green-600" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M5 13l4 4L19 7" />
            </svg>
        </div>

        <!-- Partial Success Icon -->
        <div v-else class="mx-auto flex items-center justify-center h-16 w-16 rounded-full bg-yellow-100 mb-6">
            <svg class="h-10 w-10 text-yellow-600" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 9v2m0 4h.01m-6.938 4h13.856c1.54 0 2.502-1.667 1.732-3L13.732 4c-.77-1.333-2.694-1.333-3.464 0L3.34 16c-.77 1.333.192 3 1.732 3z" />
            </svg>
        </div>

        <h3 class="text-xl font-medium text-gray-900 mb-2">
            {{ hasErrors ? 'Import Completed with Errors' : 'Import Completed Successfully!' }}
        </h3>
        <p class="text-gray-600 mb-8">
            Your items have been imported to {{ location.name }}.
        </p>

        <!-- Results Summary -->
        <div class="grid grid-cols-2 md:grid-cols-4 gap-4 mb-8 max-w-2xl mx-auto">
            <div class="bg-green-50 rounded-lg p-4">
                <div class="text-2xl font-bold text-green-600">{{ results.created }}</div>
                <div class="text-sm text-green-700">Created</div>
            </div>
            <div class="bg-blue-50 rounded-lg p-4">
                <div class="text-2xl font-bold text-blue-600">{{ results.updated }}</div>
                <div class="text-sm text-blue-700">Updated</div>
            </div>
            <div class="bg-gray-50 rounded-lg p-4">
                <div class="text-2xl font-bold text-gray-600">{{ results.skipped }}</div>
                <div class="text-sm text-gray-700">Skipped</div>
            </div>
            <div class="rounded-lg p-4" :class="results.failed > 0 ? 'bg-red-50' : 'bg-gray-50'">
                <div class="text-2xl font-bold" :class="results.failed > 0 ? 'text-red-600' : 'text-gray-600'">
                    {{ results.failed }}
                </div>
                <div class="text-sm" :class="results.failed > 0 ? 'text-red-700' : 'text-gray-700'">Failed</div>
            </div>
        </div>

        <!-- Error Details -->
        <div v-if="session.error_details && session.error_details.length > 0" class="mb-8 max-w-2xl mx-auto">
            <h4 class="font-medium text-gray-900 mb-3 text-left">Error Details</h4>
            <div class="border rounded-lg overflow-hidden">
                <table class="min-w-full divide-y divide-gray-200">
                    <thead class="bg-gray-50">
                        <tr>
                            <th class="px-4 py-2 text-left text-xs font-medium text-gray-500 uppercase">Row</th>
                            <th class="px-4 py-2 text-left text-xs font-medium text-gray-500 uppercase">Error</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-gray-200">
                        <tr v-for="err in session.error_details" :key="err.row_index" class="bg-red-50">
                            <td class="px-4 py-2 text-sm text-gray-900">{{ err.row_index + 2 }}</td>
                            <td class="px-4 py-2 text-sm text-red-700">{{ err.error }}</td>
                        </tr>
                    </tbody>
                </table>
            </div>
        </div>

        <!-- Action Buttons -->
        <div class="flex justify-center gap-4">
            <Link :href="route('locations.items.index', location.id)">
                <PrimaryButton>View Items</PrimaryButton>
            </Link>
            <SecondaryButton @click="$emit('start-new')">
                Start New Import
            </SecondaryButton>
        </div>
    </div>
</template>
