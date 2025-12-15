<script setup lang="ts">
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import { Head, Link, useForm, router } from '@inertiajs/vue3';
import PrimaryButton from '@/Components/PrimaryButton.vue';
import SecondaryButton from '@/Components/SecondaryButton.vue';
import TextInput from '@/Components/TextInput.vue';
import InputLabel from '@/Components/InputLabel.vue';
import InputError from '@/Components/InputError.vue';
import { ref, onMounted } from 'vue';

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

const form = useForm({
    token: tokenFromUrl || tokenFromProps || '',
    pairing_code: '',
    item_id: '',
    quantity: 1,
});

const transferInfo = ref<TransferInfo | null>(null);
const lookupError = ref<string | null>(null);
const lookingUp = ref(false);

const lookupCode = async (token?: string) => {
    const codeToLookup = token || form.token || form.pairing_code;
    if (!codeToLookup || (codeToLookup.length < 6)) return;

    lookingUp.value = true;
    lookupError.value = null;
    transferInfo.value = null;

    try {
        const response = await window.axios.post(
            route('locations.transfers.lookup-code', props.location.id),
            {
                token: codeToLookup.length > 6 ? codeToLookup : undefined,
                pairing_code: codeToLookup.length === 6 ? codeToLookup.toUpperCase() : undefined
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

const resetLookup = () => {
    transferInfo.value = null;
    lookupError.value = null;
    form.token = '';
    form.pairing_code = '';
    form.item_id = '';
    form.quantity = 1;
};

const submit = () => {
    if (form.pairing_code) {
        form.pairing_code = form.pairing_code.toUpperCase();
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
                <Link :href="route('locations.transfers.index', location.id)">
                    <svg class="h-6 w-6 text-gray-600" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M15 19l-7-7 7-7" />
                    </svg>
                </Link>
                <h2 class="text-xl font-semibold leading-tight text-gray-800">Join Transfer with Pairing Code</h2>
            </div>
        </template>
        <div class="py-12">
            <div class="mx-auto max-w-xl sm:px-6 lg:px-8">
                <div class="overflow-hidden bg-white shadow-sm sm:rounded-lg">
                    <div class="p-6">
                        <!-- Loading state while looking up token -->
                        <div v-if="lookingUp && !transferInfo" class="text-center py-8">
                            <div class="mx-auto mb-4 flex h-16 w-16 items-center justify-center rounded-full bg-indigo-100">
                                <svg class="animate-spin h-8 w-8 text-indigo-600" xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24">
                                    <circle class="opacity-25" cx="12" cy="12" r="10" stroke="currentColor" stroke-width="4"></circle>
                                    <path class="opacity-75" fill="currentColor" d="M4 12a8 8 0 018-8V0C5.373 0 0 5.373 0 12h4zm2 5.291A7.962 7.962 0 014 12H0c0 3.042 1.135 5.824 3 7.938l3-2.647z"></path>
                                </svg>
                            </div>
                            <p class="text-sm text-gray-500">Looking up transfer...</p>
                        </div>

                        <!-- Step 1: Enter Pairing Code (only show if no token in URL) -->
                        <div v-else-if="!transferInfo && !tokenFromUrl">
                            <div class="mb-6 text-center">
                                <div class="mx-auto mb-4 flex h-16 w-16 items-center justify-center rounded-full bg-indigo-100">
                                    <svg class="h-8 w-8 text-indigo-600" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M15 7a2 2 0 012 2m4 0a6 6 0 01-7.743 5.743L11 17H9v2H7v2H4a1 1 0 01-1-1v-2.586a1 1 0 01.293-.707l5.964-5.964A6 6 0 1721 9z" />
                                    </svg>
                                </div>
                                <h3 class="text-lg font-medium text-gray-900">Enter Pairing Code</h3>
                                <p class="mt-2 text-sm text-gray-500">
                                    Enter the 6-character pairing code provided by the other location to join their transfer request.
                                </p>
                            </div>

                            <div class="space-y-6">
                                <div>
                                    <InputLabel for="pairing_code" value="Pairing Code *" class="sr-only" />
                                    <TextInput
                                        id="pairing_code"
                                        v-model="form.pairing_code"
                                        type="text"
                                        class="mt-1 block w-full text-center text-2xl font-mono tracking-widest uppercase"
                                        placeholder="ABC123"
                                        maxlength="6"
                                        required
                                        autofocus
                                        @input="form.pairing_code = form.pairing_code.toUpperCase()"
                                    />
                                    <p v-if="lookupError" class="mt-2 text-center text-sm text-red-600">{{ lookupError }}</p>
                                </div>

                                <div class="flex items-center justify-center">
                                    <PrimaryButton
                                        type="button"
                                        :disabled="lookingUp || form.pairing_code.length !== 6"
                                        @click="lookupCode"
                                    >
                                        {{ lookingUp ? 'Looking up...' : 'Lookup Transfer' }}
                                    </PrimaryButton>
                                </div>
                            </div>
                        </div>

                        <!-- Error state -->
                        <div v-else-if="lookupError && !transferInfo" class="text-center py-8">
                            <div class="mx-auto mb-4 flex h-16 w-16 items-center justify-center rounded-full bg-red-100">
                                <svg class="h-8 w-8 text-red-600" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 8v4m0 4h.01M21 12a9 9 0 11-18 0 9 9 0 0118 0z" />
                                </svg>
                            </div>
                            <p class="text-sm text-red-600 mb-4">{{ lookupError }}</p>
                            <SecondaryButton @click="resetLookup">
                                Try Again
                            </SecondaryButton>
                        </div>

                        <!-- Step 2: Transfer Details & Item Selection (if needed) -->
                        <div v-else-if="transferInfo">
                            <div class="mb-6">
                                <div class="flex items-center justify-between">
                                    <h3 class="text-lg font-medium text-gray-900">Transfer Found</h3>
                                    <button type="button" @click="resetLookup" class="text-sm text-gray-500 hover:text-gray-700">
                                        ← Enter different code
                                    </button>
                                </div>

                                <!-- Transfer Summary -->
                                <div class="mt-4 rounded-lg bg-gray-50 p-4">
                                    <dl class="space-y-2 text-sm">
                                        <div class="flex justify-between">
                                            <dt class="text-gray-500">Pairing Code:</dt>
                                            <dd class="font-mono font-medium">{{ form.pairing_code }}</dd>
                                        </div>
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
                                            <dd class="text-amber-600">{{ location.name }} (you)</dd>
                                        </div>
                                        <div v-if="transferInfo.destination_location" class="flex justify-between">
                                            <dt class="text-gray-500">To:</dt>
                                            <dd>{{ transferInfo.destination_location.name }}</dd>
                                        </div>
                                        <div v-else class="flex justify-between">
                                            <dt class="text-gray-500">To:</dt>
                                            <dd class="text-amber-600">{{ location.name }} (you)</dd>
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
                                        <p class="text-sm text-amber-700">
                                            <strong>You are joining as the sender.</strong> Please select the item and quantity to send.
                                        </p>
                                    </div>

                                    <div class="space-y-4">
                                        <div>
                                            <InputLabel for="item_id" value="Item to Send *" />
                                            <select
                                                id="item_id"
                                                v-model="form.item_id"
                                                class="mt-1 block w-full rounded-md border-gray-300 shadow-sm focus:border-indigo-500 focus:ring-indigo-500"
                                                required
                                            >
                                                <option value="">Select an item</option>
                                                <option v-for="item in items" :key="item.id" :value="item.id">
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
                                    </div>
                                </div>

                                <!-- Confirmation for receiver joining -->
                                <div v-else-if="transferInfo.needs_destination">
                                    <div class="rounded-md bg-green-50 border border-green-200 p-4">
                                        <p class="text-sm text-green-700">
                                            <strong>You are joining as the receiver.</strong> Click below to accept this transfer.
                                        </p>
                                    </div>
                                </div>

                                <!-- Already involved -->
                                <div v-else>
                                    <div class="rounded-md bg-blue-50 border border-blue-200 p-4">
                                        <p class="text-sm text-blue-700">
                                            Your location is already part of this transfer. Click below to confirm your approval.
                                        </p>
                                    </div>
                                </div>

                                <InputError :message="form.errors.pairing_code" class="mt-2" />

                                <div class="flex items-center justify-center gap-4">
                                    <SecondaryButton type="button" @click="resetLookup">
                                        Cancel
                                    </SecondaryButton>
                                    <PrimaryButton
                                        :disabled="form.processing || (transferInfo.needs_source && !form.item_id)"
                                    >
                                        {{ transferInfo.needs_source ? 'Send Items' : 'Accept Transfer' }}
                                    </PrimaryButton>
                                </div>
                            </form>
                        </div>

                        <div class="mt-6 border-t pt-6">
                            <p class="text-center text-sm text-gray-500">
                                Don't have a pairing code?
                                <Link :href="route('locations.transfers.create', location.id)" class="text-indigo-600 hover:text-indigo-500">
                                    Create a new transfer
                                </Link>
                            </p>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    </AuthenticatedLayout>
</template>

