<script setup lang="ts">
import InputLabel from '@/Components/InputLabel.vue';
import InputError from '@/Components/InputError.vue';
import type { StorageLocationChoice } from '@/Utils/receiptStorageLocation';

defineProps<{
    id: string;
    choices: StorageLocationChoice[];
    error?: string;
}>();

const model = defineModel<number | null>({ required: true });
</script>

<template>
    <!-- Only shown when there's a real choice (2+ locations) -->
    <div v-if="choices.length > 1" class="rounded-lg border border-gray-200 bg-gray-50 p-4">
        <InputLabel :for="id" value="Receive Into" class="text-sm font-medium text-gray-700" />
        <select
            :id="id"
            v-model="model"
            class="mt-1 block w-full min-h-[44px] border-gray-300 focus:border-indigo-500 focus:ring-indigo-500 rounded-md shadow-sm"
        >
            <option v-for="choice in choices" :key="choice.id" :value="choice.id">
                {{ choice.type === 'robot' ? '🤖 ' : '' }}{{ choice.path }}<template v-if="choice.quantity !== undefined"> ({{ choice.quantity }})</template>
            </option>
        </select>
        <InputError :message="error" class="mt-1" />
    </div>
</template>
