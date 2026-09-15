<script setup lang="ts">
import BackButton from '@/Components/BackButton.vue';

defineProps<{
    returnUrl: string;
    transferId: number;
    status: string;
    statusBadgeClass: string;
    locationId: number;
}>();
</script>

<template>
    <div class="flex items-center justify-between gap-4">
        <div class="flex items-center gap-4">
            <BackButton :href="returnUrl" aria-label="Back to transfers" />
            <h2 class="text-xl font-semibold leading-tight text-gray-800">Transfer #{{ transferId }}</h2>
            <span :class="['px-3 py-1 rounded-full text-sm font-medium', statusBadgeClass]">
                {{ status.toUpperCase() }}
            </span>
        </div>
        <a
            v-if="status === 'completed'"
            :href="route('locations.transfers.export-pdf', [locationId, transferId])"
            class="inline-flex items-center px-4 py-2 bg-surface border border-gray-300 rounded-md font-semibold text-xs text-gray-700 uppercase tracking-widest shadow-sm hover:bg-gray-50 focus:outline-none focus:ring-2 focus:ring-indigo-500 focus:ring-offset-2 disabled:opacity-25 transition ease-in-out duration-150"
            target="_blank"
        >
            <svg class="h-4 w-4 mr-2" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 10v6m0 0l-3-3m3 3l3-3m2 8H7a2 2 0 01-2-2V5a2 2 0 012-2h5.586a1 1 0 01.707.293l5.414 5.414a1 1 0 01.293.707V19a2 2 0 01-2 2z" />
            </svg>
            Export PDF
        </a>
    </div>
</template>
