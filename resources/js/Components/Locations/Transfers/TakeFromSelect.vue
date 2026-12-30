<script setup lang="ts">
import type { StorageLocationChoice } from '@/Utils/receiptStorageLocation';

// "Take from" for an outgoing transfer line whose item is tracked per storage location:
// the item's non-robot locations with what's available at each, fullest first.
defineProps<{
    id: string;
    choices: StorageLocationChoice[];
    error?: string;
    /** Also offer to let the server choose, which can use several locations */
    automatic?: boolean;
    /** Also offer to take from several locations (the model becomes 'split') */
    splittable?: boolean;
}>();

const model = defineModel<number | 'split' | null | undefined>({ required: true });
</script>

<template>
    <!-- Only shown when there's a real choice (2+ locations) -->
    <div v-if="choices.length > 1">
        <label :for="id" class="block text-xs font-medium text-gray-700 mb-1">Take From</label>
        <select
            :id="id"
            v-model="model"
            class="w-full rounded-md border-gray-500 shadow-sm focus:border-brand-500 focus:ring-brand-500 text-sm"
        >
            <option v-if="automatic" :value="null">Automatic (most available first)</option>
            <option v-for="choice in choices" :key="choice.id" :value="choice.id">
                {{ choice.path }} ({{ choice.quantity }} available)
            </option>
            <option v-if="splittable" value="split">Split between locations...</option>
        </select>
        <p v-if="error" class="mt-1 text-sm text-red-fg">{{ error }}</p>
    </div>
</template>
