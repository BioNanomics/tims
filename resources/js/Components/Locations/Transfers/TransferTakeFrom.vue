<script setup lang="ts">
import TakeFromSelect from '@/Components/Locations/Transfers/TakeFromSelect.vue';
import type { TransferSourceStorageLine } from '@/types';
import { SPLIT, splitError, startSplit, type TakeFromChoice } from '@/Utils/takeFrom';

// Where the sender takes each requested item from, chosen before approving.
defineProps<{
    lines: TransferSourceStorageLine[];
    errors: Record<string, string>;
}>();

const model = defineModel<Record<number, TakeFromChoice>>({ required: true });

const choose = (line: TransferSourceStorageLine, from: TakeFromChoice['from'] | undefined) => {
    const choice = model.value[line.id];
    if (from === SPLIT && choice.from !== SPLIT) {
        choice.amounts = startSplit(line, choice.from);
    }
    choice.from = from ?? null;
};
</script>

<template>
    <div v-if="lines.length > 0" id="take_from" class="overflow-hidden bg-surface shadow-sm sm:rounded-lg">
        <div class="p-6">
            <h3 class="text-lg font-medium text-gray-900">Where are you taking these from?</h3>
            <p class="mt-1 text-sm text-gray-600">Choose before you approve. The stock comes out of the location you pick.</p>
            <div class="mt-4 space-y-4">
                <div v-for="line in lines" :key="line.id" class="grid grid-cols-1 sm:grid-cols-2 gap-3 sm:items-start">
                    <p class="text-sm font-medium text-gray-900">{{ line.quantity }} × {{ line.item_name }}</p>
                    <div>
                        <TakeFromSelect
                            :id="`take_from_${line.id}`"
                            :model-value="model[line.id].from"
                            @update:model-value="choose(line, $event)"
                            :choices="line.choices"
                            :error="errors[`source_storage_location_ids.${line.id}`]"
                            automatic
                            :splittable="line.can_split"
                        />
                        <div v-if="model[line.id].from === SPLIT" class="mt-3 space-y-2">
                            <div v-for="choice in line.choices" :key="choice.id" class="flex items-center justify-between gap-3">
                                <label :for="`take_from_${line.id}_${choice.id}`" class="text-sm text-gray-700">
                                    {{ choice.path }} ({{ choice.quantity }} available)
                                </label>
                                <input
                                    :id="`take_from_${line.id}_${choice.id}`"
                                    v-model.number="model[line.id].amounts[choice.id]"
                                    type="number"
                                    min="0"
                                    :max="choice.quantity"
                                    class="w-24 rounded-md border-gray-500 shadow-sm focus:border-brand-500 focus:ring-brand-500 text-sm"
                                />
                            </div>
                            <p v-if="splitError(line, model[line.id].amounts)" class="text-sm text-red-fg">
                                {{ splitError(line, model[line.id].amounts) }}
                            </p>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    </div>
</template>
