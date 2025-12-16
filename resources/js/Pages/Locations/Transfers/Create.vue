<script setup lang="ts">
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import { Head, Link, useForm } from '@inertiajs/vue3';
import PrimaryButton from '@/Components/PrimaryButton.vue';
import TextInput from '@/Components/TextInput.vue';
import InputLabel from '@/Components/InputLabel.vue';
import InputError from '@/Components/InputError.vue';
import { ref, watch, computed } from 'vue';

interface Location {
    id: number;
    name: string;
}

interface Item {
    id: number;
    name: string;
    sku: string | null;
    quantity_on_hand: number;
    available_quantity?: number;
    checked_out_quantity?: number;
    price?: number | null;
    notes?: string | null;
}

const props = defineProps<{
    location: Location;
    items: Item[];
    trustedLocations: Location[];
    preselectedItemId?: number | null;
}>();

// Track available items based on direction
const availableItems = ref<Item[]>(props.items);
const loadingItems = ref(false);

// Track suggested matches and destination items for incoming transfers
const suggestedMatch = ref<any>(null);
const destinationItems = ref<Item[]>([]);
const loadingMatches = ref(false);

// Track selected item for quantity validation
const selectedItem = computed(() => {
    if (!form.item_id) return null;
    return availableItems.value.find(item => item.id === Number(form.item_id));
});

// Compute max available quantity for selected item
const maxAvailableQuantity = computed(() => {
    if (!selectedItem.value) return null;
    return selectedItem.value.available_quantity ?? selectedItem.value.quantity_on_hand;
});

// Client-side quantity validation
const quantityError = computed(() => {
    if (!selectedItem.value || !form.quantity) return null;
    const max = maxAvailableQuantity.value;
    if (max !== null && form.quantity > max) {
        return `Cannot transfer ${form.quantity} units. Only ${max} units available in stock.`;
    }
    return null;
});

// If we have a preselected item, default to outgoing direction
const initialDirection = props.preselectedItemId ? 'outgoing' : 'incoming';
const initialItemId = props.preselectedItemId ? String(props.preselectedItemId) : '';

const form = useForm({
    direction: initialDirection as 'outgoing' | 'incoming',
    other_location_id: '',
    use_pairing_code: false,
    item_id: initialItemId,
    quantity: 1,
    transfer_type: 'permanent',
    expected_return_at: '',
    notes: '',
    // Receipt configuration (for incoming transfers)
    completion_option: 'create_new' as 'merge_suggested' | 'merge_manual' | 'create_new',
    merge_with_item_id: null as number | null,
    new_item_name: '',
    new_item_sku: '',
    new_item_price: '',
    new_item_notes: '',
});

// Check if there are any trusted locations
const hasTrustedLocations = computed(() => props.trustedLocations.length > 0);

// Watch for direction or location changes to load appropriate items
watch([() => form.direction, () => form.other_location_id, () => form.use_pairing_code], async ([direction, otherLocationId, usePairingCode]) => {
    // Only reset item if not preselected
    if (!props.preselectedItemId) {
        form.item_id = '';
    }

    if (usePairingCode) {
        // For pairing code transfers, use our items for outgoing, empty for incoming
        availableItems.value = direction === 'outgoing' ? props.items : [];
    } else if (direction === 'outgoing') {
        // Outgoing: use our location's items
        availableItems.value = props.items;
    } else if (direction === 'incoming' && otherLocationId) {
        // Incoming from trusted location: fetch items from the source location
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

// Reset location when switching to pairing code mode
watch(() => form.use_pairing_code, (usePairingCode) => {
    if (usePairingCode) {
        form.other_location_id = '';
    }
});

// Fetch suggested matches when item is selected for incoming transfers
watch(() => form.item_id, async (itemId) => {
    // Only fetch matches for incoming transfers from trusted locations
    if (form.direction === 'incoming' && itemId && !form.use_pairing_code) {
        loadingMatches.value = true;
        console.log('[Receipt Config] Fetching suggested matches for item:', itemId);
        try {
            const response = await window.axios.post(
                route('locations.transfers.suggested-matches', props.location.id),
                {
                    source_item_id: itemId,
                }
            );

            const data = response.data;
            console.log('[Receipt Config] API Response:', data);
            suggestedMatch.value = data.suggestedMatch;
            destinationItems.value = data.destinationItems;

            console.log('[Receipt Config] Suggested match:', data.suggestedMatch);
            console.log('[Receipt Config] Destination items count:', data.destinationItems?.length || 0);

            // Set default completion option based on suggested match
            if (data.suggestedMatch && data.suggestedMatch.confidence >= 70) {
                form.completion_option = 'merge_suggested';
                form.merge_with_item_id = data.suggestedMatch.id;
                console.log('[Receipt Config] Auto-selected: merge_suggested');
            } else {
                form.completion_option = 'create_new';
                form.merge_with_item_id = null;
                console.log('[Receipt Config] Auto-selected: create_new');
                // Pre-fill new item fields from source item
                if (data.sourceItem) {
                    form.new_item_name = data.sourceItem.name;
                    form.new_item_sku = data.sourceItem.sku || '';
                    form.new_item_price = data.sourceItem.price?.toString() || '';
                    form.new_item_notes = data.sourceItem.notes || '';
                }
            }
        } catch (error: any) {
            console.error('[Receipt Config] Failed to fetch suggested matches:', error);
            if (error.response) {
                console.error('[Receipt Config] Error status:', error.response.status);
                console.error('[Receipt Config] Error data:', error.response.data);
            }
        } finally {
            loadingMatches.value = false;
        }
    } else {
        // Reset matches if not incoming transfer
        console.log('[Receipt Config] Resetting matches (not incoming transfer or no item selected)');
        suggestedMatch.value = null;
        destinationItems.value = [];
    }
});

// Handle completion option change
const handleCompletionOptionChange = (option: 'merge_suggested' | 'merge_manual' | 'create_new') => {
    form.completion_option = option;

    if (option === 'merge_suggested' && suggestedMatch.value) {
        form.merge_with_item_id = suggestedMatch.value.id;
    } else if (option === 'merge_manual') {
        form.merge_with_item_id = null;
    } else if (option === 'create_new') {
        form.merge_with_item_id = null;
        // Pre-fill new item fields from source item
        const sourceItem = availableItems.value.find(item => item.id === Number(form.item_id));
        if (sourceItem) {
            form.new_item_name = sourceItem.name;
            form.new_item_sku = sourceItem.sku || '';
            form.new_item_price = sourceItem.price?.toString() || '';
            form.new_item_notes = sourceItem.notes || '';
        }
    }
};

const submit = () => {
    const formData = form.data();
    console.log('Submitting form with data:', formData);
    console.log('Quantity value:', formData.quantity, 'Type:', typeof formData.quantity);
    console.log('Item ID:', formData.item_id, 'Type:', typeof formData.item_id);

    form.post(route('locations.transfers.store', props.location.id), {
        onError: (errors) => {
            console.error('Form submission errors:', errors);
            console.log('All errors:', form.errors);
        },
        onSuccess: () => {
            console.log('Form submitted successfully');
        },
    });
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
                        <!-- Global Error Display -->
                        <div v-if="Object.keys(form.errors).length > 0" class="mb-6 rounded-md bg-red-50 border border-red-200 p-4">
                            <div class="flex">
                                <svg class="h-5 w-5 text-red-400" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 8v4m0 4h.01M21 12a9 9 0 11-18 0 9 9 0 0118 0z" />
                                </svg>
                                <div class="ml-3">
                                    <h3 class="text-sm font-medium text-red-800">There were errors with your submission:</h3>
                                    <ul class="mt-2 text-sm text-red-700 list-disc list-inside">
                                        <li v-for="(error, field) in form.errors" :key="field">{{ error }}</li>
                                    </ul>
                                </div>
                            </div>
                        </div>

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

                            <!-- Transfer Mode Selection -->
                            <div>
                                <InputLabel value="Transfer Mode" />
                                <div class="mt-2 grid grid-cols-2 gap-4">
                                    <button
                                        type="button"
                                        @click="form.use_pairing_code = false"
                                        :class="[
                                            'flex flex-col items-center justify-center gap-1 p-4 rounded-lg border-2 transition-colors',
                                            !form.use_pairing_code
                                                ? 'border-green-500 bg-green-50 text-green-700'
                                                : 'border-gray-200 hover:border-gray-300'
                                        ]"
                                        :disabled="!hasTrustedLocations"
                                    >
                                        <svg class="h-5 w-5" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 12l2 2 4-4m5.618-4.016A11.955 11.955 0 0112 2.944a11.955 11.955 0 01-8.618 3.04A12.02 12.02 0 003 9c0 5.591 3.824 10.29 9 11.622 5.176-1.332 9-6.03 9-11.622 0-1.042-.133-2.052-.382-3.016z" />
                                        </svg>
                                        <span class="font-medium">Trusted Location</span>
                                        <span class="text-xs text-gray-500">Auto-approved transfer</span>
                                    </button>
                                    <button
                                        type="button"
                                        @click="form.use_pairing_code = true"
                                        :class="[
                                            'flex flex-col items-center justify-center gap-1 p-4 rounded-lg border-2 transition-colors',
                                            form.use_pairing_code
                                                ? 'border-amber-500 bg-amber-50 text-amber-700'
                                                : 'border-gray-200 hover:border-gray-300'
                                        ]"
                                    >
                                        <svg class="h-5 w-5" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M15 7a2 2 0 012 2m4 0a6 6 0 01-7.743 5.743L11 17H9v2H7v2H4a1 1 0 01-1-1v-2.586a1 1 0 01.293-.707l5.964-5.964A6 6 0 1121 9z" />
                                        </svg>
                                        <span class="font-medium">Use Pairing Code</span>
                                        <span class="text-xs text-gray-500">For new or untrusted locations</span>
                                    </button>
                                </div>
                                <p v-if="!hasTrustedLocations" class="mt-2 text-sm text-gray-500">
                                    No trusted locations available. Use pairing code to transfer with any location.
                                </p>
                            </div>

                            <!-- Trusted Location Selection (when not using pairing code) -->
                            <div v-if="!form.use_pairing_code">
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
                                    <option value="">Select a trusted location</option>
                                    <option v-for="loc in trustedLocations" :key="loc.id" :value="loc.id">
                                        {{ loc.name }}
                                    </option>
                                </select>
                                <InputError :message="form.errors.other_location_id" class="mt-2" />
                                <p class="mt-1 text-sm text-green-600">
                                    <svg class="inline-block h-4 w-4 mr-1" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 12l2 2 4-4m6 2a9 9 0 11-18 0 9 9 0 0118 0z" />
                                    </svg>
                                    Transfers to trusted locations are auto-approved.
                                </p>
                            </div>

                            <!-- Pairing Code Info (when using pairing code) -->
                            <div v-else class="rounded-md bg-amber-50 border border-amber-200 p-4">
                                <div class="flex">
                                    <svg class="h-5 w-5 text-amber-400" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M13 16h-1v-4h-1m1-4h.01M21 12a9 9 0 11-18 0 9 9 0 0118 0z" />
                                    </svg>
                                    <div class="ml-3">
                                        <h3 class="text-sm font-medium text-amber-800">Pairing Code Transfer</h3>
                                        <div class="mt-2 text-sm text-amber-700">
                                            <p v-if="form.direction === 'outgoing'">
                                                A pairing code (link) will be generated when you create this transfer. Share it with the receiving location so they can join and approve. Receivers can configure how to receive the items (merge with existing or create new) before or during their approval. The transfer completes automatically once both sides approve.
                                            </p>
                                            <p v-else>
                                                A pairing code (link) will be generated when you create this request. Share it with the sending location so they can join to select the item and approve. Once the sender approves, you'll be able to configure how to receive the items and then approve. The transfer completes automatically once both sides approve.
                                            </p>
                                        </div>
                                    </div>
                                </div>
                            </div>

                            <!-- Item Selection (only for outgoing or trusted incoming) -->
                            <div v-if="form.direction === 'outgoing' || (!form.use_pairing_code && form.other_location_id)">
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
                                    :disabled="form.direction === 'incoming' && !form.other_location_id && !form.use_pairing_code"
                                >
                                    <option value="">
                                        {{ availableItems.length === 0 ? 'No items available' : 'Select an item' }}
                                    </option>
                                    <option v-for="item in availableItems" :key="item.id" :value="item.id">
                                        {{ item.name }}{{ item.sku ? ` (${item.sku})` : '' }} - Available: {{ item.available_quantity ?? item.quantity_on_hand }}
                                    </option>
                                </select>
                                <InputError :message="form.errors.item_id" class="mt-2" />
                            </div>

                            <!-- Note for incoming pairing code transfers -->
                            <div v-if="form.use_pairing_code && form.direction === 'incoming'" class="rounded-md bg-blue-50 border border-blue-200 p-4">
                                <div class="flex">
                                    <svg class="h-5 w-5 text-blue-400" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M13 16h-1v-4h-1m1-4h.01M21 12a9 9 0 11-18 0 9 9 0 0118 0z" />
                                    </svg>
                                    <div class="ml-3">
                                        <p class="text-sm text-blue-700">
                                            Sender will select the item and quantity after joining with the pairing code. After the sender approves, you'll be able to configure how to receive the items and then approve.
                                        </p>
                                    </div>
                                </div>
                            </div>

                            <!-- Quantity (only for outgoing or trusted incoming) -->
                            <div v-if="form.direction === 'outgoing' || (!form.use_pairing_code && form.other_location_id)">
                                <InputLabel for="quantity" value="Quantity *" />
                                <TextInput
                                    id="quantity"
                                    v-model="form.quantity"
                                    type="number"
                                    min="1"
                                    :max="maxAvailableQuantity ?? undefined"
                                    class="mt-1 block w-full"
                                    :class="{ 'border-red-300': quantityError }"
                                    required
                                />
                                <p v-if="selectedItem && maxAvailableQuantity !== null" class="mt-1 text-sm text-gray-500">
                                    Available: {{ maxAvailableQuantity }} units
                                </p>
                                <InputError :message="quantityError || form.errors.quantity" class="mt-2" />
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

                            <!-- Receipt Configuration (for incoming transfers only) -->
                            <div v-if="form.direction === 'incoming' && form.item_id && !form.use_pairing_code" class="border-t pt-6">
                                <div class="mb-4">
                                    <h3 class="text-lg font-medium text-gray-900">How would you like to receive these items?</h3>
                                    <p class="mt-1 text-sm text-gray-600">
                                        Pre-configure how you want to handle the incoming items. The transfer will complete automatically after the sender approves.
                                    </p>
                                </div>

                                <div v-if="loadingMatches" class="text-center py-8">
                                    <div class="inline-block animate-spin rounded-full h-8 w-8 border-b-2 border-indigo-600"></div>
                                    <p class="mt-2 text-sm text-gray-600">Finding matching items...</p>
                                </div>

                                <div v-else class="space-y-4">
                                    <!-- Option 1: Merge with Suggested Match (if available) -->
                                    <div v-if="suggestedMatch"
                                         class="border rounded-lg p-4 cursor-pointer transition-all"
                                         :class="form.completion_option === 'merge_suggested'
                                             ? 'border-indigo-500 bg-indigo-50 ring-2 ring-indigo-500'
                                             : 'border-gray-300 hover:border-indigo-300'"
                                         @click="handleCompletionOptionChange('merge_suggested')">
                                        <div class="flex items-start gap-3">
                                            <input
                                                type="radio"
                                                id="merge_suggested"
                                                :value="'merge_suggested'"
                                                v-model="form.completion_option"
                                                @change="handleCompletionOptionChange('merge_suggested')"
                                                class="mt-1 text-indigo-600 focus:ring-indigo-500"
                                            />
                                            <div class="flex-1">
                                                <label for="merge_suggested" class="block font-medium text-gray-900 cursor-pointer">
                                                    Merge with Suggested Match
                                                    <span class="ml-2 inline-flex items-center px-2.5 py-0.5 rounded-full text-xs font-medium bg-green-100 text-green-800">
                                                        {{ suggestedMatch.confidence }}% match
                                                    </span>
                                                </label>
                                                <p class="mt-1 text-sm text-gray-600">
                                                    Add quantity to existing item: <strong>{{ suggestedMatch.name }}</strong>
                                                    <span v-if="suggestedMatch.sku" class="text-gray-500">(SKU: {{ suggestedMatch.sku }})</span>
                                                </p>
                                                <p class="mt-1 text-xs text-gray-500">
                                                    Current quantity: {{ suggestedMatch.quantity_on_hand }} units
                                                </p>
                                            </div>
                                        </div>
                                    </div>

                                    <!-- Option 2: Merge with Manual Selection -->
                                    <div class="border rounded-lg p-4 transition-all"
                                         :class="form.completion_option === 'merge_manual'
                                             ? 'border-indigo-500 bg-indigo-50 ring-2 ring-indigo-500'
                                             : 'border-gray-300 hover:border-indigo-300'">
                                        <div class="flex items-start gap-3">
                                            <input
                                                type="radio"
                                                id="merge_manual"
                                                :value="'merge_manual'"
                                                v-model="form.completion_option"
                                                @change="handleCompletionOptionChange('merge_manual')"
                                                class="mt-1 text-indigo-600 focus:ring-indigo-500"
                                                :disabled="destinationItems.length === 0"
                                            />
                                            <div class="flex-1">
                                                <label for="merge_manual" class="block font-medium cursor-pointer"
                                                       :class="destinationItems.length === 0 ? 'text-gray-400' : 'text-gray-900'"
                                                       @click="destinationItems.length > 0 && handleCompletionOptionChange('merge_manual')">
                                                    Merge with Different Existing Item
                                                </label>
                                                <p class="mt-1 text-sm text-gray-600">
                                                    Choose a different item to merge with
                                                </p>

                                                <!-- No items message -->
                                                <div v-if="destinationItems.length === 0" class="mt-2 text-sm text-amber-600">
                                                    No existing items at this location. You can only create a new item.
                                                </div>

                                                <!-- Manual item selection dropdown -->
                                                <div v-else-if="form.completion_option === 'merge_manual'" class="mt-3" @click.stop>
                                                    <select
                                                        v-model="form.merge_with_item_id"
                                                        class="block w-full border-gray-300 rounded-md shadow-sm focus:border-indigo-500 focus:ring-indigo-500 text-sm"
                                                        required
                                                    >
                                                        <option :value="null">Select an item...</option>
                                                        <option v-for="item in destinationItems" :key="item.id" :value="item.id">
                                                            {{ item.name }}
                                                            <template v-if="item.sku"> (SKU: {{ item.sku }})</template>
                                                            - {{ item.quantity_on_hand }} units
                                                        </option>
                                                    </select>
                                                    <InputError :message="form.errors.merge_with_item_id" class="mt-2" />
                                                </div>
                                            </div>
                                        </div>
                                    </div>

                                    <!-- Option 3: Create New Item -->
                                    <div class="border rounded-lg p-4 transition-all"
                                         :class="form.completion_option === 'create_new'
                                             ? 'border-indigo-500 bg-indigo-50 ring-2 ring-indigo-500'
                                             : 'border-gray-300 hover:border-indigo-300'">
                                        <div class="flex items-start gap-3">
                                            <input
                                                type="radio"
                                                id="create_new"
                                                :value="'create_new'"
                                                v-model="form.completion_option"
                                                @change="handleCompletionOptionChange('create_new')"
                                                class="mt-1 text-indigo-600 focus:ring-indigo-500"
                                            />
                                            <div class="flex-1">
                                                <label for="create_new" class="block font-medium text-gray-900 cursor-pointer" @click="handleCompletionOptionChange('create_new')">
                                                    Create as New Item
                                                </label>
                                                <p class="mt-1 text-sm text-gray-600">
                                                    Add this as a new item in your inventory
                                                </p>

                                                <!-- New item creation fields -->
                                                <div v-if="form.completion_option === 'create_new'" class="mt-4 space-y-3" @click.stop>
                                                    <div>
                                                        <InputLabel for="new_item_name" value="Item Name *" />
                                                        <TextInput
                                                            id="new_item_name"
                                                            v-model="form.new_item_name"
                                                            type="text"
                                                            class="mt-1 block w-full"
                                                            required
                                                        />
                                                        <InputError :message="form.errors.new_item_name" class="mt-2" />
                                                    </div>

                                                    <div>
                                                        <InputLabel for="new_item_sku" value="SKU" />
                                                        <TextInput
                                                            id="new_item_sku"
                                                            v-model="form.new_item_sku"
                                                            type="text"
                                                            class="mt-1 block w-full"
                                                        />
                                                        <InputError :message="form.errors.new_item_sku" class="mt-2" />
                                                    </div>

                                                    <div>
                                                        <InputLabel for="new_item_price" value="Price" />
                                                        <TextInput
                                                            id="new_item_price"
                                                            v-model="form.new_item_price"
                                                            type="number"
                                                            step="0.01"
                                                            min="0"
                                                            class="mt-1 block w-full"
                                                        />
                                                        <InputError :message="form.errors.new_item_price" class="mt-2" />
                                                    </div>

                                                    <div>
                                                        <InputLabel for="new_item_notes" value="Notes" />
                                                        <textarea
                                                            id="new_item_notes"
                                                            v-model="form.new_item_notes"
                                                            class="mt-1 block w-full rounded-md border-gray-300 shadow-sm focus:border-indigo-500 focus:ring-indigo-500"
                                                            rows="2"
                                                        ></textarea>
                                                        <InputError :message="form.errors.new_item_notes" class="mt-2" />
                                                    </div>
                                                </div>
                                            </div>
                                        </div>
                                    </div>
                                </div>
                            </div>

                            <div class="flex items-center justify-end gap-4">
                                <PrimaryButton :disabled="form.processing || loadingItems">
                                    <template v-if="form.use_pairing_code">
                                        {{ form.direction === 'incoming' ? 'Create Request & Get Pairing Code' : 'Create Transfer & Get Pairing Code' }}
                                    </template>
                                    <template v-else>
                                        {{ form.direction === 'incoming' ? 'Request Transfer' : 'Send Transfer' }}
                                    </template>
                                </PrimaryButton>
                            </div>
                        </form>
                    </div>
                </div>
            </div>
        </div>
    </AuthenticatedLayout>
</template>

