<script setup lang="ts">
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import { Head, Link, useForm } from '@inertiajs/vue3';
import PrimaryButton from '@/Components/PrimaryButton.vue';
import TextInput from '@/Components/TextInput.vue';
import InputLabel from '@/Components/InputLabel.vue';
import InputError from '@/Components/InputError.vue';
import { ref, watch } from 'vue';

interface Location {
    id: number;
    name: string;
}

interface Item {
    id: number;
    name: string;
    sku: string | null;
    quantity_on_hand: number;
}

const props = defineProps<{
    location: Location;
    items: Item[];
    trustedLocations: Location[];
}>();

// Track available items based on direction
const availableItems = ref<Item[]>(props.items);
const loadingItems = ref(false);

const form = useForm({
    direction: 'incoming' as 'outgoing' | 'incoming',
    other_location_id: '',
    item_id: '',
    quantity: 1,
    transfer_type: 'permanent',
    expected_return_at: '',
    notes: '',
});

// Watch for direction or location changes to load appropriate items
watch([() => form.direction, () => form.other_location_id], async ([direction, otherLocationId]) => {
    form.item_id = ''; // Reset item selection

    if (direction === 'outgoing') {
        // Outgoing: use our location's items
        availableItems.value = props.items;
    } else if (direction === 'incoming' && otherLocationId) {
        // Incoming: fetch items from the source location
        loadingItems.value = true;
        try {
            const response = await fetch(
                route('locations.transfers.items-from', {
                    location: props.location.id,
                    sourceLocation: otherLocationId,
                })
            );
            if (response.ok) {
                availableItems.value = await response.json();
            } else {
                availableItems.value = [];
            }
        } catch (error) {
            console.error('Failed to fetch items:', error);
            availableItems.value = [];
        } finally {
            loadingItems.value = false;
        }
    } else {
        availableItems.value = [];
    }
});

const submit = () => {
    form.post(route('locations.transfers.store', props.location.id));
};
</script>

<template>
    <Head :title="`Create Transfer - ${location.name}`" />
    <AuthenticatedLayout>
        <template #header>
            <div class="flex items-center gap-4">
                <Link :href="route('locations.transfers.index', location.id)">
                    <svg class="h-6 w-6 text-gray-600" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M15 19l-7-7 7-7" />
                    </svg>
                </Link>
                <h2 class="text-xl font-semibold leading-tight text-gray-800">Create Transfer</h2>
            </div>
        </template>
        <div class="py-12">
            <div class="mx-auto max-w-7xl sm:px-6 lg:px-8">
                <div class="overflow-hidden bg-white shadow-sm sm:rounded-lg">
                    <div class="p-6">
                        <form @submit.prevent="submit" class="space-y-6">
                            <!-- Direction Toggle -->
                            <div>
                                <InputLabel value="Transfer Direction *" />
                                <div class="mt-2 grid grid-cols-2 gap-4">
                                    <button
                                        type="button"
                                        @click="form.direction = 'incoming'"
                                        :class="[
                                            'flex items-center justify-center gap-2 p-4 rounded-lg border-2 transition-colors',
                                            form.direction === 'incoming'
                                                ? 'border-indigo-500 bg-indigo-50 text-indigo-700'
                                                : 'border-gray-200 hover:border-gray-300'
                                        ]"
                                    >
                                        <svg class="h-5 w-5" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M19 14l-7 7m0 0l-7-7m7 7V3" />
                                        </svg>
                                        <span class="font-medium">Request Items</span>
                                        <span class="text-sm text-gray-500">(from another location)</span>
                                    </button>
                                    <button
                                        type="button"
                                        @click="form.direction = 'outgoing'"
                                        :class="[
                                            'flex items-center justify-center gap-2 p-4 rounded-lg border-2 transition-colors',
                                            form.direction === 'outgoing'
                                                ? 'border-indigo-500 bg-indigo-50 text-indigo-700'
                                                : 'border-gray-200 hover:border-gray-300'
                                        ]"
                                    >
                                        <svg class="h-5 w-5" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M5 10l7-7m0 0l7 7m-7-7v18" />
                                        </svg>
                                        <span class="font-medium">Send Items</span>
                                        <span class="text-sm text-gray-500">(to another location)</span>
                                    </button>
                                </div>
                                <InputError :message="form.errors.direction" class="mt-2" />
                            </div>

                            <!-- Location Selection -->
                            <div>
                                <InputLabel
                                    for="other_location_id"
                                    :value="form.direction === 'incoming' ? 'Request From *' : 'Send To *'"
                                />
                                <select
                                    id="other_location_id"
                                    v-model="form.other_location_id"
                                    class="mt-1 block w-full rounded-md border-gray-300 shadow-sm focus:border-indigo-500 focus:ring-indigo-500"
                                    required
                                >
                                    <option value="">Select a location</option>
                                    <option v-for="loc in trustedLocations" :key="loc.id" :value="loc.id">
                                        {{ loc.name }}
                                    </option>
                                </select>
                                <InputError :message="form.errors.other_location_id" class="mt-2" />
                            </div>

                            <!-- Item Selection -->
                            <div>
                                <InputLabel for="item_id" value="Item *" />
                                <div v-if="loadingItems" class="mt-1 text-sm text-gray-500">
                                    Loading items...
                                </div>
                                <select
                                    v-else
                                    id="item_id"
                                    v-model="form.item_id"
                                    class="mt-1 block w-full rounded-md border-gray-300 shadow-sm focus:border-indigo-500 focus:ring-indigo-500"
                                    required
                                    :disabled="form.direction === 'incoming' && !form.other_location_id"
                                >
                                    <option value="">
                                        {{ form.direction === 'incoming' && !form.other_location_id
                                            ? 'Select a source location first'
                                            : availableItems.length === 0
                                                ? 'No items available'
                                                : 'Select an item'
                                        }}
                                    </option>
                                    <option v-for="item in availableItems" :key="item.id" :value="item.id">
                                        {{ item.name }}{{ item.sku ? ` (${item.sku})` : '' }} - Qty: {{ item.quantity_on_hand }}
                                    </option>
                                </select>
                                <InputError :message="form.errors.item_id" class="mt-2" />
                            </div>

                            <div>
                                <InputLabel for="quantity" value="Quantity *" />
                                <TextInput
                                    id="quantity"
                                    v-model="form.quantity"
                                    type="number"
                                    min="1"
                                    class="mt-1 block w-full"
                                    required
                                />
                                <InputError :message="form.errors.quantity" class="mt-2" />
                            </div>

                            <div>
                                <InputLabel for="transfer_type" value="Transfer Type *" />
                                <select
                                    id="transfer_type"
                                    v-model="form.transfer_type"
                                    class="mt-1 block w-full rounded-md border-gray-300 shadow-sm focus:border-indigo-500 focus:ring-indigo-500"
                                    required
                                >
                                    <option value="permanent">Permanent</option>
                                    <option value="loan">Loan (Temporary)</option>
                                </select>
                                <InputError :message="form.errors.transfer_type" class="mt-2" />
                            </div>

                            <div v-if="form.transfer_type === 'loan'">
                                <InputLabel for="expected_return_at" value="Expected Return Date" />
                                <TextInput
                                    id="expected_return_at"
                                    v-model="form.expected_return_at"
                                    type="date"
                                    class="mt-1 block w-full"
                                />
                                <InputError :message="form.errors.expected_return_at" class="mt-2" />
                            </div>

                            <div>
                                <InputLabel for="notes" value="Notes" />
                                <textarea
                                    id="notes"
                                    v-model="form.notes"
                                    class="mt-1 block w-full rounded-md border-gray-300 shadow-sm focus:border-indigo-500 focus:ring-indigo-500"
                                    rows="3"
                                ></textarea>
                                <InputError :message="form.errors.notes" class="mt-2" />
                            </div>

                            <div class="flex items-center justify-end gap-4">
                                <PrimaryButton :disabled="form.processing || loadingItems">
                                    {{ form.direction === 'incoming' ? 'Request Transfer' : 'Send Transfer Request' }}
                                </PrimaryButton>
                            </div>
                        </form>
                    </div>
                </div>
            </div>
        </div>
    </AuthenticatedLayout>
</template>

