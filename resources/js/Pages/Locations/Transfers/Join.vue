<script setup lang="ts">
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import { Head, Link, useForm, router } from '@inertiajs/vue3';
import PrimaryButton from '@/Components/PrimaryButton.vue';
import SecondaryButton from '@/Components/SecondaryButton.vue';
import TextInput from '@/Components/TextInput.vue';
import InputLabel from '@/Components/InputLabel.vue';
import InputError from '@/Components/InputError.vue';
import SearchableSelect from '@/Components/SearchableSelect.vue';
import type { SearchableOption } from '@/Components/SearchableSelect.vue';
import { ref, onMounted, computed, watch } from 'vue';
import TakeFromSelect from '@/Components/Locations/Transfers/TakeFromSelect.vue';
import { resolveTakeFrom, takeFromError } from '@/Utils/takeFrom';
import type { StorageLocationChoice } from '@/Utils/receiptStorageLocation';
import { formatDate } from '@/Utils/dateUtils';

interface Location {
    id: number;
    name: string;
}

interface Item {
    id: number;
    name: string;
    sku: string | null;
    quantity_on_hand: number;
    // For items tracked per storage location: where outgoing stock can be taken from
    source_storage_location_choices?: StorageLocationChoice[];
    available_quantity?: number;
    price?: number | null;
    notes?: string | null;
}

interface SelectedItem {
    item_id: number;
    quantity: number;
    item: Item;
    transfer_type: 'permanent' | 'loan';
    expected_return_at: string;
    source_storage_location_id: number | null;
}

interface TransferInfo {
    id: number;
    transfer_type: string;
    notes: string | null;
    source_location: Location | null;
    destination_location: Location | null;
    needs_source: boolean;
    needs_destination: boolean;
    is_existing_source: boolean;
    is_existing_destination: boolean;
    items: { name: string; quantity: number }[];
    quantity_requested: number;
}

const props = defineProps<{
    location: Location;
    items: Item[];
    token?: string | null; // Token passed from controller (for auto-redirect from join link)
}>();

// Get token from URL parameter or props (from session flash)
const urlParams = new URLSearchParams(window.location.search);
const tokenFromUrl = urlParams.get('token');
const tokenFromProps = props.token;

// Multi-item selection support
const selectedItems = ref<SelectedItem[]>([]);
const currentItemId = ref<number | string | null>(null);
const currentQuantity = ref<number>(1);
const currentTransferType = ref<'permanent' | 'loan'>('permanent');
const currentExpectedReturnAt = ref<string>('');

const form = useForm({
    token: tokenFromUrl || tokenFromProps || '',
    item_id: '', // Legacy single-item support
    quantity: 1, // Legacy single-item support
    items: [] as { item_id: number; quantity: number; transfer_type: string; expected_return_at: string | null; source_storage_location_id: number | null }[],
});

const transferInfo = ref<TransferInfo | null>(null);
const lookupError = ref<string | null>(null);
const lookingUp = ref(false);

// Convert items to SearchableOption format
const searchableItems = computed<SearchableOption[]>(() => {
    return props.items
        .filter(item => {
            const availableQty = item.available_quantity ?? item.quantity_on_hand;
            return availableQty > 0;
        })
        .map(item => ({
            id: item.id,
            name: item.name,
            sku: item.sku,
            vendor_item_numbers: [], // Not needed for join form
            quantity_on_hand: item.quantity_on_hand,
            available_quantity: item.available_quantity,
            price: item.price,
            notes: item.notes,
        }));
});

// Get current item for quantity validation
const currentItem = computed(() => {
    if (!currentItemId.value) return null;
    return props.items.find(item => item.id === Number(currentItemId.value));
});

// "Take from" for the item being added (only offered when it has 2+ storage locations)
const currentTakeFromId = ref<number | null>(null);
const currentTakeFromChoices = computed(() => currentItem.value?.source_storage_location_choices ?? []);
watch(currentTakeFromChoices, (choices) => {
    if (choices.length > 0) currentTakeFromId.value = resolveTakeFrom(choices, currentTakeFromId.value);
}, { immediate: true });

// Compute max available quantity for currently selected item
const maxAvailableQuantity = computed(() => {
    if (!currentItem.value) return null;
    const baseQty = currentItem.value.available_quantity ?? currentItem.value.quantity_on_hand;
    // Subtract any quantity already added for this item
    const alreadyAdded = selectedItems.value
        .filter(si => si.item_id === currentItem.value!.id)
        .reduce((sum, si) => sum + si.quantity, 0);
    return baseQty - alreadyAdded;
});

// Get total quantity of all selected items
const totalSelectedQuantity = computed(() =>
    selectedItems.value.reduce((sum, si) => sum + si.quantity, 0)
);

// Client-side quantity validation for current selection
const quantityError = computed<string | undefined>(() => {
    if (!currentItem.value || !currentQuantity.value) return undefined;
    const max = maxAvailableQuantity.value;
    if (max !== null && currentQuantity.value > max) {
        return `Cannot transfer ${currentQuantity.value} units. Only ${max} units available.`;
    }
    return takeFromError(
        currentTakeFromChoices.value, currentTakeFromId.value, currentItem.value.id, currentQuantity.value, selectedItems.value,
    );
});

// Check if the "Add an item" form is filled out and valid
const hasValidPendingItem = computed(() => {
    return currentItemId.value &&
           currentQuantity.value > 0 &&
           !quantityError.value &&
           (currentTransferType.value !== 'loan' || currentExpectedReturnAt.value);
});

// Check if we have items to transfer
const hasItemsToTransfer = computed(() => {
    return selectedItems.value.length > 0 || hasValidPendingItem.value;
});

// Add item to the selection
const addItem = () => {
    if (!currentItemId.value || !currentQuantity.value || quantityError.value) return;
    // Validate loan items have expected return date
    if (currentTransferType.value === 'loan' && !currentExpectedReturnAt.value) {
        return;
    }
    const item = props.items.find(i => i.id === Number(currentItemId.value));
    if (!item) return;

    const takeFromId = currentTakeFromChoices.value.length > 1 ? currentTakeFromId.value : null;

    // Same item, type and storage location already in the list: just add quantity
    const existing = selectedItems.value.find(
        si => si.item_id === item.id && si.transfer_type === currentTransferType.value
            && (si.source_storage_location_id ?? null) === takeFromId
    );
    if (existing) {
        existing.quantity += currentQuantity.value;
    } else {
        selectedItems.value.push({
            item_id: item.id,
            quantity: currentQuantity.value,
            item: item,
            transfer_type: currentTransferType.value,
            expected_return_at: currentTransferType.value === 'loan' ? currentExpectedReturnAt.value : '',
            source_storage_location_id: takeFromId,
        });
    }

    // Reset selection
    currentItemId.value = null;
    currentQuantity.value = 1;
    currentTransferType.value = 'permanent';
    currentExpectedReturnAt.value = '';
    currentTakeFromId.value = null;
};

// Remove item from selection
const removeItem = (index: number) => {
    selectedItems.value.splice(index, 1);
};

const lookupCode = async (token?: string) => {
    const codeToLookup = token || form.token;
    if (!codeToLookup || (codeToLookup.length < 6)) return;

    lookingUp.value = true;
    lookupError.value = null;
    transferInfo.value = null;

    try {
        const response = await window.axios.post(
            route('locations.transfers.lookup-code', props.location.id),
            {
                token: codeToLookup
            }
        );

        transferInfo.value = response.data.transfer;
    } catch (error: any) {
        if (error.response?.data?.error) {
            lookupError.value = error.response.data.error;
        } else {
            lookupError.value = 'Failed to lookup transfer';
        }
    } finally {
        lookingUp.value = false;
    }
};

const submit = () => {
    // An item that's filled in but can't be added as entered must not be left off without a word.
    if (quantityError.value) {
        document.getElementById('pending-item-error')?.scrollIntoView({ block: 'center' });
        return;
    }

    // Auto-add item if user filled out the form but forgot to click "Add"
    if (hasValidPendingItem.value) {
        addItem();
    }

    // Convert selectedItems to items[] array for multi-item support
    if (selectedItems.value.length > 0) {
        form.items = selectedItems.value.map(si => ({
            item_id: si.item_id,
            quantity: si.quantity,
            transfer_type: si.transfer_type,
            expected_return_at: si.expected_return_at || null,
            source_storage_location_id: si.source_storage_location_id,
        }));
        // Clear legacy single-item fields
        form.item_id = '';
        form.quantity = 0;
    }

    form.post(route('locations.transfers.join.submit', props.location.id));
};

// Auto-lookup if token is in URL or props
onMounted(() => {
    const token = tokenFromUrl || tokenFromProps;
    if (token) {
        lookupCode(token);
    }
});
</script>

<template>
    <Head :title="`Join Transfer - ${location.name}`" />
    <AuthenticatedLayout>
        <template #header>
            <div class="flex items-center gap-4">
                <Link aria-label="Back to transfers" :href="route('locations.transfers.index', location.id)">
                    <svg class="h-6 w-6 text-gray-600" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M15 19l-7-7 7-7" />
                    </svg>
                </Link>
                <h2 class="text-xl font-semibold leading-tight text-gray-800">Join Transfer</h2>
            </div>
        </template>
        <div class="py-12">
            <div class="mx-auto max-w-xl sm:px-6 lg:px-8">
                <div class="overflow-hidden bg-surface shadow-sm sm:rounded-lg">
                    <div class="p-6">
                        <!-- Loading state while looking up token -->
                        <div v-if="lookingUp && !transferInfo" class="text-center py-8">
                            <div class="mx-auto mb-4 flex h-16 w-16 items-center justify-center rounded-full bg-brand-100">
                                <svg class="animate-spin h-8 w-8 text-link" xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24">
                                    <circle class="opacity-25" cx="12" cy="12" r="10" stroke="currentColor" stroke-width="4"></circle>
                                    <path class="opacity-75" fill="currentColor" d="M4 12a8 8 0 018-8V0C5.373 0 0 5.373 0 12h4zm2 5.291A7.962 7.962 0 014 12H0c0 3.042 1.135 5.824 3 7.938l3-2.647z"></path>
                                </svg>
                            </div>
                            <p class="text-sm text-gray-500">Looking up transfer...</p>
                        </div>

                        <!-- No token provided -->
                        <div v-else-if="!transferInfo && !tokenFromUrl && !tokenFromProps" class="text-center py-8">
                            <div class="mx-auto mb-4 flex h-16 w-16 items-center justify-center rounded-full bg-amber-100">
                                <svg class="h-8 w-8 text-amber-fg" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M13 16h-1v-4h-1m1-4h.01M21 12a9 9 0 11-18 0 9 9 0 0118 0z" />
                                </svg>
                            </div>
                            <h3 class="text-lg font-medium text-gray-900 mb-2">No Transfer Link Provided</h3>
                            <p class="text-sm text-gray-600 mb-4">
                                This page is accessed via a transfer join link. Please use the link provided to you.
                            </p>
                            <Link :href="route('locations.transfers.index', props.location.id)" class="text-link hover:text-brand-800">
                                ← Back to Transfers
                            </Link>
                        </div>

                        <!-- Error state -->
                        <div v-else-if="lookupError && !transferInfo" class="text-center py-8">
                            <div class="mx-auto mb-4 flex h-16 w-16 items-center justify-center rounded-full bg-red-100">
                                <svg class="h-8 w-8 text-red-fg" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 8v4m0 4h.01M21 12a9 9 0 11-18 0 9 9 0 0118 0z" />
                                </svg>
                            </div>
                            <p class="text-sm text-red-fg mb-4">{{ lookupError }}</p>
                            <Link :href="route('locations.transfers.index', props.location.id)" class="text-link hover:text-brand-800">
                                ← Back to Transfers
                            </Link>
                        </div>

                        <!-- Transfer Details & Item Selection -->
                        <div v-else-if="transferInfo">
                            <div class="mb-6">
                                <h3 class="text-lg font-medium text-gray-900">Transfer Found</h3>

                                <!-- Transfer Summary -->
                                <div class="mt-4 rounded-lg bg-gray-50 p-4">
                                    <dl class="space-y-2 text-sm">
                                        <div class="flex justify-between">
                                            <dt class="text-gray-500">Transfer Type:</dt>
                                            <dd class="capitalize">{{ transferInfo.transfer_type }}</dd>
                                        </div>
                                        <div v-if="transferInfo.source_location" class="flex justify-between">
                                            <dt class="text-gray-500">From:</dt>
                                            <dd>{{ transferInfo.source_location.name }}</dd>
                                        </div>
                                        <div v-else class="flex justify-between">
                                            <dt class="text-gray-500">From:</dt>
                                            <dd class="text-amber-fg">{{ location.name }} (you)</dd>
                                        </div>
                                        <div v-if="transferInfo.destination_location" class="flex justify-between">
                                            <dt class="text-gray-500">To:</dt>
                                            <dd>{{ transferInfo.destination_location.name }}</dd>
                                        </div>
                                        <div v-else class="flex justify-between">
                                            <dt class="text-gray-500">To:</dt>
                                            <dd class="text-amber-fg">{{ location.name }} (you)</dd>
                                        </div>
                                        <div v-if="transferInfo.items.length > 0">
                                            <dt class="text-gray-500">Items:</dt>
                                            <dd class="mt-1">
                                                <ul class="list-disc list-inside">
                                                    <li v-for="(item, idx) in transferInfo.items" :key="idx">
                                                        {{ item.name }} (Qty: {{ item.quantity }})
                                                    </li>
                                                </ul>
                                            </dd>
                                        </div>
                                        <div v-if="transferInfo.notes" class="flex justify-between">
                                            <dt class="text-gray-500">Notes:</dt>
                                            <dd>{{ transferInfo.notes }}</dd>
                                        </div>
                                    </dl>
                                </div>
                            </div>

                            <form @submit.prevent="submit" class="space-y-6">
                                <!-- Item Selection (only if joining as sender) -->
                                <div v-if="transferInfo.needs_source">
                                    <div class="mb-4 rounded-md bg-amber-50 border border-amber-200 p-4">
                                        <p class="text-sm text-amber-fg">
                                            <strong>You are joining as the sender.</strong> Please select the items and quantities to send.
                                        </p>
                                    </div>

                                    <InputLabel value="Items to Send *" />

                                    <!-- Selected Items List -->
                                    <div v-if="selectedItems.length > 0" class="mt-2 mb-4 space-y-2">
                                        <div v-for="(selected, index) in selectedItems" :key="`${selected.item_id}-${selected.transfer_type}`"
                                             class="flex items-center gap-3 p-3 bg-gray-50 rounded-lg border border-gray-200">
                                            <div class="flex-1">
                                                <span class="font-medium text-gray-900">{{ selected.item.name }}</span>
                                                <span v-if="selected.item.sku" class="text-gray-500 text-sm"> ({{ selected.item.sku }})</span>
                                                <span :class="selected.transfer_type === 'loan' ? 'bg-amber-100 text-amber-800' : 'bg-green-100 text-green-800'"
                                                      class="ml-2 inline-flex items-center px-2 py-0.5 rounded text-xs font-medium">
                                                    {{ selected.transfer_type === 'loan' ? 'Loan' : 'Permanent' }}
                                                </span>
                                                <span v-if="selected.transfer_type === 'loan' && selected.expected_return_at" class="text-gray-500 text-xs ml-1">
                                                    (Return: {{ formatDate(selected.expected_return_at, 'short') }})
                                                </span>
                                            </div>
                                            <TakeFromSelect
                                                :id="`source_storage_location_${index}`"
                                                v-model="selected.source_storage_location_id"
                                                :choices="selected.item.source_storage_location_choices ?? []"
                                                :error="(form.errors as Record<string, string>)[`items.${index}.source_storage_location_id`]"
                                                class="w-48"
                                            />
                                            <div class="flex items-center gap-2">
                                                <label class="text-sm text-gray-500">Qty:</label>
                                                <input type="number" v-model.number="selected.quantity" min="1"
                                                       :max="selected.item.available_quantity ?? selected.item.quantity_on_hand"
                                                       class="w-20 rounded-md border-gray-500 shadow-sm focus:border-brand-500 focus:ring-brand-500 text-sm" />
                                            </div>
                                            <button aria-label="Remove item" type="button" @click="removeItem(index)"
                                                    class="text-red-fg hover:text-red-800 p-1">
                                                <svg class="h-5 w-5" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M6 18L18 6M6 6l12 12" />
                                                </svg>
                                            </button>
                                        </div>
                                        <p class="text-sm text-gray-600">
                                            Total: {{ selectedItems.length }} item(s), {{ totalSelectedQuantity }} unit(s)
                                        </p>
                                    </div>

                                    <!-- Add Item Form -->
                                    <div class="mt-2 p-4 border border-dashed border-gray-300 rounded-lg bg-gray-50">
                                        <p class="text-sm font-medium text-gray-700 mb-3">Add an item:</p>
                                        <div class="space-y-3">
                                            <div class="flex flex-col sm:flex-row gap-3">
                                                <div class="flex-1">
                                                    <SearchableSelect
                                                        v-model="currentItemId"
                                                        :options="searchableItems"
                                                        placeholder="Select an item"
                                                        empty-message="No items available"
                                                    />
                                                </div>
                                                <div class="w-full sm:w-24">
                                                    <input type="number" v-model.number="currentQuantity" min="1"
                                                           :max="maxAvailableQuantity ?? undefined"
                                                           placeholder="Qty"
                                                           class="block w-full rounded-md border-gray-500 shadow-sm focus:border-brand-500 focus:ring-brand-500 min-h-[44px]"
                                                           :class="{ 'border-red-300': quantityError }" />
                                                </div>
                                            </div>
                                            <TakeFromSelect
                                                v-model="currentTakeFromId"
                                                id="current_source_storage_location"
                                                :choices="currentTakeFromChoices"
                                            />
                                            <!-- Per-item transfer type -->
                                            <div class="flex flex-col sm:flex-row gap-3 items-end">
                                                <div class="flex-1">
                                                    <label class="block text-xs text-gray-500 mb-1">Transfer Type</label>
                                                    <select v-model="currentTransferType"
                                                            class="block w-full rounded-md border-gray-500 shadow-sm focus:border-brand-500 focus:ring-brand-500 text-sm">
                                                        <option value="permanent">Permanent</option>
                                                        <option value="loan">Loan (Temporary)</option>
                                                    </select>
                                                </div>
                                                <div v-if="currentTransferType === 'loan'" class="flex-1">
                                                    <label class="block text-xs text-gray-500 mb-1">Expected Return Date *</label>
                                                    <input type="date" v-model="currentExpectedReturnAt"
                                                           :min="new Date().toISOString().split('T')[0]"
                                                           class="block w-full rounded-md border-gray-500 shadow-sm focus:border-brand-500 focus:ring-brand-500 text-sm" />
                                                </div>
                                                <button type="button" @click="addItem"
                                                        :disabled="!currentItemId || !currentQuantity || !!quantityError || (currentTransferType === 'loan' && !currentExpectedReturnAt)"
                                                        class="inline-flex items-center justify-center px-4 py-2 bg-brand-600 border border-transparent rounded-md font-semibold text-xs text-white uppercase tracking-widest hover:bg-brand-700 focus:bg-brand-700 active:bg-brand-700 focus:outline-none focus:ring-2 focus:ring-brand-500 focus:ring-offset-2 transition ease-in-out duration-150 disabled:opacity-50 disabled:cursor-not-allowed min-h-[44px] w-full sm:w-auto">
                                                    <svg class="h-4 w-4 mr-1" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 4v16m8-8H4" />
                                                    </svg>
                                                    Add
                                                </button>
                                            </div>
                                        </div>
                                        <p v-if="currentItem && maxAvailableQuantity !== null" class="mt-2 text-sm text-gray-500">
                                            Available: {{ maxAvailableQuantity }} units
                                        </p>
                                        <InputError id="pending-item-error" :message="quantityError" class="mt-2" />
                                    </div>
                                    <InputError :message="form.errors.items || form.errors.item_id" class="mt-2" />
                                </div>

                                <!-- Confirmation for receiver joining -->
                                <div v-else-if="transferInfo.needs_destination">
                                    <div class="rounded-md bg-green-50 border border-green-200 p-4">
                                        <p class="text-sm text-green-fg">
                                            <strong>You are joining as the receiver.</strong> Click below to accept this transfer.
                                        </p>
                                    </div>
                                </div>

                                <!-- Already involved -->
                                <div v-else>
                                    <div class="rounded-md bg-blue-50 border border-blue-200 p-4">
                                        <p class="text-sm text-blue-fg">
                                            Your location is already part of this transfer. Click below to confirm your approval.
                                        </p>
                                    </div>
                                </div>

                                <InputError :message="form.errors.token || (form.errors as Record<string, string>).error" class="mt-2" />

                                <div class="flex flex-col sm:flex-row items-stretch sm:items-center justify-center gap-4">
                                    <Link :href="route('locations.transfers.index', props.location.id)" class="w-full sm:w-auto">
                                        <SecondaryButton type="button" class="w-full min-h-[44px] justify-center">
                                            Cancel
                                        </SecondaryButton>
                                    </Link>
                                    <PrimaryButton
                                        :disabled="form.processing || (transferInfo.needs_source && !hasItemsToTransfer)"
                                        class="w-full sm:w-auto min-h-[44px] justify-center"
                                    >
                                        {{ transferInfo.needs_source ? 'Send Items' : 'Accept Transfer' }}
                                    </PrimaryButton>
                                </div>
                            </form>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    </AuthenticatedLayout>
</template>

