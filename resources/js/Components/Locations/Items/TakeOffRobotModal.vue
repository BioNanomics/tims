<script setup lang="ts">
import { useForm } from '@inertiajs/vue3';
import { computed, watch } from 'vue';
import Modal from '@/Components/Modal.vue';
import InputLabel from '@/Components/InputLabel.vue';
import InputError from '@/Components/InputError.vue';
import TextInput from '@/Components/TextInput.vue';
import PrimaryButton from '@/Components/PrimaryButton.vue';
import SecondaryButton from '@/Components/SecondaryButton.vue';

/**
 * "Take off robot": back to storage, or removed as broken / used up. Open to every member
 * who can check items out. Used on the item page and the robot parts page.
 */
const props = defineProps<{
    show: boolean;
    locationId: number;
    item: { id: number; name: string };
    // Robots this item is on, with how many
    robots: { id: number; path: string; quantity: number }[];
    initialRobotId?: number | null;
    // The item's own non-robot locations, and the team's other storage locations
    ownLocations: { id: number; path: string; quantity: number }[];
    otherLocations: { id: number; path: string }[];
    // Item page: keep its return link. Robot page: come back to the robot page.
    returnUrl?: string;
    stayOnPage?: boolean;
}>();

const emit = defineEmits<{ close: [] }>();

const form = useForm({
    robot_storage_location_id: '' as number | '',
    quantity: 1,
    outcome: 'storage' as 'storage' | 'discard',
    to_storage_location_id: '' as number | '',
    reason: '',
    redirect: '' as '' | 'back',
});

// Where taken-off stock can go: the item's own locations first (fullest first), then others.
const destinations = computed(() => {
    const own = props.ownLocations
        .slice()
        .sort((a, b) => b.quantity - a.quantity)
        .map(l => ({ id: l.id, label: `${l.path} (${l.quantity} there)` }));
    const ownIds = new Set(own.map(l => l.id));
    const others = props.otherLocations.filter(l => !ownIds.has(l.id)).map(l => ({ id: l.id, label: l.path }));
    return { own, others };
});

const maxQuantity = computed(() => props.robots.find(r => r.id === form.robot_storage_location_id)?.quantity ?? 0);

// Fresh defaults each time it opens.
watch(() => props.show, (show) => {
    if (!show) return;
    form.reset();
    form.clearErrors();
    form.robot_storage_location_id = props.initialRobotId ?? (props.robots.length === 1 ? props.robots[0].id : '');
    form.to_storage_location_id = destinations.value.own[0]?.id ?? '';
    form.redirect = props.stayOnPage ? 'back' : '';
});

const submit = () => {
    const url = route('locations.items.take-off-robot', [props.locationId, props.item.id])
        + (props.returnUrl ? `?returnUrl=${encodeURIComponent(props.returnUrl)}` : '');

    form
        .transform(data => ({
            ...data,
            to_storage_location_id: data.outcome === 'storage' ? data.to_storage_location_id || null : null,
        }))
        .post(url, {
            preserveScroll: true,
            onSuccess: () => emit('close'),
        });
};
</script>

<template>
    <Modal :show="show" @close="emit('close')">
        <div class="p-6">
            <h2 class="text-lg font-medium text-gray-900">Take {{ item.name }} off a robot</h2>

            <form @submit.prevent="submit" class="mt-5 space-y-4">
                <div>
                    <InputLabel for="take_off_robot_robot" value="Robot" />
                    <select
                        id="take_off_robot_robot"
                        v-model="form.robot_storage_location_id"
                        class="mt-1 block w-full min-h-[44px] border-gray-300 focus:border-indigo-500 focus:ring-indigo-500 rounded-md shadow-sm"
                        required
                    >
                        <option value="" disabled>Select a robot...</option>
                        <option v-for="robot in robots" :key="robot.id" :value="robot.id">
                            🤖 {{ robot.path }} ({{ robot.quantity }} on it)
                        </option>
                    </select>
                    <InputError :message="(form.errors as any).robot_storage_location_id" class="mt-2" />
                </div>

                <div>
                    <InputLabel for="take_off_robot_quantity" value="Quantity" />
                    <TextInput
                        id="take_off_robot_quantity"
                        v-model="form.quantity"
                        type="number"
                        min="1"
                        :max="maxQuantity || undefined"
                        class="mt-1 block w-full min-h-[44px]"
                        required
                    />
                    <InputError :message="form.errors.quantity" class="mt-2" />
                </div>

                <fieldset>
                    <legend class="block font-medium text-sm text-gray-700">What happened to it?</legend>
                    <div class="mt-2 grid grid-cols-1 sm:grid-cols-2 gap-2">
                        <label
                            :class="['flex items-start gap-3 rounded-lg border p-3 cursor-pointer min-h-[44px]',
                                form.outcome === 'storage' ? 'border-indigo-500 bg-indigo-50' : 'border-gray-200 hover:border-gray-300']"
                        >
                            <input type="radio" value="storage" v-model="form.outcome" class="mt-1 text-indigo-600 focus:ring-indigo-500" />
                            <span>
                                <span class="block text-sm font-medium text-gray-900">Back to storage</span>
                                <span class="block text-xs text-gray-500">Still usable; available again</span>
                            </span>
                        </label>
                        <label
                            :class="['flex items-start gap-3 rounded-lg border p-3 cursor-pointer min-h-[44px]',
                                form.outcome === 'discard' ? 'border-red-400 bg-red-50' : 'border-gray-200 hover:border-gray-300']"
                        >
                            <input type="radio" value="discard" v-model="form.outcome" class="mt-1 text-red-600 focus:ring-red-500" />
                            <span>
                                <span class="block text-sm font-medium text-gray-900">Broken or used up</span>
                                <span class="block text-xs text-gray-500">Removed from inventory</span>
                            </span>
                        </label>
                    </div>
                </fieldset>

                <div v-if="form.outcome === 'storage'">
                    <InputLabel for="take_off_robot_to" value="Put it in" />
                    <select
                        id="take_off_robot_to"
                        v-model="form.to_storage_location_id"
                        class="mt-1 block w-full min-h-[44px] border-gray-300 focus:border-indigo-500 focus:ring-indigo-500 rounded-md shadow-sm"
                        required
                    >
                        <option value="" disabled>Where are you putting it?</option>
                        <optgroup v-if="destinations.own.length > 0" :label="`Where ${item.name} is kept`">
                            <option v-for="choice in destinations.own" :key="choice.id" :value="choice.id">{{ choice.label }}</option>
                        </optgroup>
                        <optgroup v-if="destinations.others.length > 0" label="Other locations">
                            <option v-for="choice in destinations.others" :key="choice.id" :value="choice.id">{{ choice.label }}</option>
                        </optgroup>
                    </select>
                    <InputError :message="(form.errors as any).to_storage_location_id" class="mt-2" />
                </div>

                <div>
                    <InputLabel for="take_off_robot_reason" value="Note (Optional)" />
                    <TextInput
                        id="take_off_robot_reason"
                        v-model="form.reason"
                        type="text"
                        class="mt-1 block w-full min-h-[44px]"
                        :placeholder="form.outcome === 'discard' ? 'e.g. stripped teeth' : 'e.g. swapped for a spare'"
                    />
                </div>

                <div class="flex flex-col-reverse sm:flex-row sm:justify-end gap-3 pt-2">
                    <SecondaryButton type="button" @click="emit('close')" class="justify-center min-h-[44px]">Cancel</SecondaryButton>
                    <PrimaryButton
                        :disabled="form.processing"
                        :class="['justify-center min-h-[44px]', form.outcome === 'discard' ? 'bg-red-600 hover:bg-red-700 focus:bg-red-700 active:bg-red-800' : '']"
                    >
                        {{ form.outcome === 'discard' ? 'Remove from inventory' : 'Take off robot' }}
                    </PrimaryButton>
                </div>
            </form>
        </div>
    </Modal>
</template>
