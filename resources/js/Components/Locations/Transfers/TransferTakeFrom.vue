<script setup lang="ts">
import TakeFromSelect from '@/Components/Locations/Transfers/TakeFromSelect.vue';
import type { TransferSourceStorageLine } from '@/types';

// Where the sender takes each requested item from, chosen before approving.
defineProps<{
    lines: TransferSourceStorageLine[];
    errors: Record<string, string>;
}>();

const model = defineModel<Record<number, number | null>>({ required: true });
</script>

<template>
    <div v-if="lines.length > 0" class="overflow-hidden bg-surface shadow-sm sm:rounded-lg">
        <div class="p-6">
            <h3 class="text-lg font-medium text-gray-900">Where are you taking these from?</h3>
            <p class="mt-1 text-sm text-gray-600">Choose before you approve. The stock comes out of the location you pick.</p>
            <div class="mt-4 space-y-4">
                <div v-for="line in lines" :key="line.id" class="grid grid-cols-1 sm:grid-cols-2 gap-3 sm:items-end">
                    <p class="text-sm font-medium text-gray-900">{{ line.quantity }} × {{ line.item_name }}</p>
                    <TakeFromSelect
                        :id="`take_from_${line.id}`"
                        v-model="model[line.id]"
                        :choices="line.choices"
                        :error="errors[`source_storage_location_ids.${line.id}`]"
                        automatic
                    />
                </div>
            </div>
        </div>
    </div>
</template>
