<script setup lang="ts">
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import { Head, Link, useForm } from '@inertiajs/vue3';
import PrimaryButton from '@/Components/PrimaryButton.vue';
import DangerButton from '@/Components/DangerButton.vue';
import SecondaryButton from '@/Components/SecondaryButton.vue';
import TextInput from '@/Components/TextInput.vue';
import InputLabel from '@/Components/InputLabel.vue';
import InputError from '@/Components/InputError.vue';

interface Location {
    id: number;
    name: string;
}

interface User {
    id: number;
    name: string;
}

interface Transfer {
    id: number;
    source_location_id: number;
    destination_location_id: number;
    transfer_type: string;
    status: string;
    quantity_requested: number;
    quantity_approved: number | null;
    expected_return_at: string | null;
    actual_return_at: string | null;
    notes: string | null;
    source_location: Location;
    destination_location: Location;
    requested_by: User;
    approved_by: User | null;
    created_at: string;
}

interface Item {
    id: number;
    name: string;
    sku: string;
    quantity_on_hand: number;
}

const props = defineProps<{
    location: Location;
    transfer: Transfer;
    destinationItems: Item[];
    trustAccountBalance: number | null;
    otherLocationName: string;
    transferValue: number;
    canApprove: boolean;
    canCancel: boolean;
    canComplete: boolean;
    isSource: boolean;
    isDestination: boolean;
    isGlobalAdmin: boolean;
}>();

const formatCurrency = (amount: number | null) => {
    if (amount === null) return 'N/A';
    return new Intl.NumberFormat('en-US', { style: 'currency', currency: 'USD' }).format(amount);
};

const approveForm = useForm({
    quantity_approved: props.transfer.quantity_requested,
});

const completeForm = useForm({
    create_new_item: true,
    merge_with_item_id: null as number | null,
});

const approve = () => {
    approveForm.post(route('locations.transfers.approve', [props.location.id, props.transfer.id]));
};

const reject = () => {
    if (confirm('Are you sure you want to reject this transfer?')) {
        useForm({}).post(route('locations.transfers.reject', [props.location.id, props.transfer.id]));
    }
};

const cancel = () => {
    if (confirm('Are you sure you want to cancel this transfer?')) {
        useForm({}).post(route('locations.transfers.cancel', [props.location.id, props.transfer.id]));
    }
};

const complete = () => {
    completeForm.post(route('locations.transfers.complete', [props.location.id, props.transfer.id]));
};

const returnLoan = () => {
    if (confirm('Mark this loan as returned?')) {
        useForm({}).post(route('locations.transfers.return', [props.location.id, props.transfer.id]));
    }
};

const getStatusColor = (status: string) => {
    const colors: Record<string, string> = {
        pending: 'bg-yellow-100 text-yellow-800',
        approved: 'bg-blue-100 text-blue-800',
        completed: 'bg-green-100 text-green-800',
        rejected: 'bg-red-100 text-red-800',
        cancelled: 'bg-gray-100 text-gray-800',
        returned: 'bg-purple-100 text-purple-800',
    };
    return colors[status] || 'bg-gray-100 text-gray-800';
};
</script>

<template>
    <Head :title="`Transfer #${transfer.id} - ${location.name}`" />
    <AuthenticatedLayout>
        <template #header>
            <div class="flex items-center gap-4">
                <Link :href="route('locations.transfers.index', location.id)">
                    <svg class="h-6 w-6 text-gray-600" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M15 19l-7-7 7-7" />
                    </svg>
                </Link>
                <h2 class="text-xl font-semibold leading-tight text-gray-800">Transfer #{{ transfer.id }}</h2>
                <span :class="['px-3 py-1 rounded-full text-sm font-medium', getStatusColor(transfer.status)]">
                    {{ transfer.status.toUpperCase() }}
                </span>
            </div>
        </template>
        <div class="py-12">
            <div class="mx-auto max-w-7xl sm:px-6 lg:px-8 space-y-6">
                <!-- Transfer Details -->
                <div class="overflow-hidden bg-white shadow-sm sm:rounded-lg">
                    <div class="p-6">
                        <h3 class="text-lg font-medium text-gray-900 mb-4">Transfer Details</h3>
                        <dl class="grid grid-cols-1 gap-4 sm:grid-cols-2">
                            <div>
                                <dt class="text-sm font-medium text-gray-500">From</dt>
                                <dd class="mt-1 text-sm text-gray-900">{{ transfer.source_location.name }}</dd>
                            </div>
                            <div>
                                <dt class="text-sm font-medium text-gray-500">To</dt>
                                <dd class="mt-1 text-sm text-gray-900">{{ transfer.destination_location.name }}</dd>
                            </div>
                            <div>
                                <dt class="text-sm font-medium text-gray-500">Type</dt>
                                <dd class="mt-1 text-sm text-gray-900">{{ transfer.transfer_type }}</dd>
                            </div>
                            <div>
                                <dt class="text-sm font-medium text-gray-500">Requested By</dt>
                                <dd class="mt-1 text-sm text-gray-900">{{ transfer.requested_by.name }}</dd>
                            </div>
                            <div>
                                <dt class="text-sm font-medium text-gray-500">Quantity Requested</dt>
                                <dd class="mt-1 text-sm text-gray-900">{{ transfer.quantity_requested }}</dd>
                            </div>
                            <div v-if="transfer.quantity_approved">
                                <dt class="text-sm font-medium text-gray-500">Quantity Approved</dt>
                                <dd class="mt-1 text-sm text-gray-900">{{ transfer.quantity_approved }}</dd>
                            </div>
                            <div v-if="transfer.notes">
                                <dt class="text-sm font-medium text-gray-500">Notes</dt>
                                <dd class="mt-1 text-sm text-gray-900">{{ transfer.notes }}</dd>
                            </div>
                        </dl>
                    </div>
                </div>

                <!-- Trust Account Balance -->
                <div class="overflow-hidden bg-white shadow-sm sm:rounded-lg">
                    <div class="p-6">
                        <h3 class="text-lg font-medium text-gray-900 mb-4">Trust Account Balance</h3>
                        <div class="flex items-center justify-between">
                            <div>
                                <p class="text-sm text-gray-600">Your balance with {{ otherLocationName }}</p>
                                <p class="text-2xl font-semibold" :class="trustAccountBalance !== null && trustAccountBalance >= 0 ? 'text-green-600' : 'text-red-600'">
                                    {{ formatCurrency(trustAccountBalance) }}
                                </p>
                                <p class="text-xs text-gray-500 mt-1">
                                    <template v-if="trustAccountBalance !== null && trustAccountBalance > 0">
                                        {{ otherLocationName }} owes you
                                    </template>
                                    <template v-else-if="trustAccountBalance !== null && trustAccountBalance < 0">
                                        You owe {{ otherLocationName }}
                                    </template>
                                    <template v-else>
                                        Accounts are balanced
                                    </template>
                                </p>
                            </div>
                            <div v-if="transfer.status === 'pending' && transferValue > 0" class="text-right text-sm text-gray-500">
                                <p class="font-medium">Transfer Impact:</p>
                                <p v-if="isSource" class="text-green-600">+{{ formatCurrency(transferValue) }} (they will owe you)</p>
                                <p v-else class="text-red-600">-{{ formatCurrency(transferValue) }} (you will owe them)</p>
                            </div>
                        </div>
                    </div>
                </div>

                <!-- Pending Actions (Source can approve/reject, or global admin from either side) -->
                <div v-if="canApprove" class="overflow-hidden bg-white shadow-sm sm:rounded-lg">
                    <div class="p-6">
                        <h3 class="text-lg font-medium text-gray-900 mb-4">
                            Approve Transfer
                            <span v-if="isGlobalAdmin && !isSource" class="text-sm font-normal text-indigo-600">(Admin Override)</span>
                        </h3>
                        <form @submit.prevent="approve" class="space-y-4">
                            <div>
                                <InputLabel for="quantity_approved" value="Quantity to Approve" />
                                <TextInput
                                    id="quantity_approved"
                                    v-model="approveForm.quantity_approved"
                                    type="number"
                                    min="1"
                                    :max="transfer.quantity_requested"
                                    class="mt-1 block w-full"
                                />
                                <InputError :message="approveForm.errors.quantity_approved" class="mt-2" />
                            </div>
                            <div class="flex gap-3">
                                <PrimaryButton :disabled="approveForm.processing">Approve</PrimaryButton>
                                <DangerButton @click="reject" type="button">Reject</DangerButton>
                            </div>
                        </form>
                    </div>
                </div>

                <!-- Pending - Requester can cancel their own request -->
                <div v-if="canCancel && transfer.status === 'pending'" class="overflow-hidden bg-white shadow-sm sm:rounded-lg">
                    <div class="p-6">
                        <h3 class="text-lg font-medium text-gray-900 mb-4">Cancel Request</h3>
                        <p class="text-sm text-gray-600 mb-4">You can cancel this transfer request if it's no longer needed.</p>
                        <SecondaryButton @click="cancel">Cancel Request</SecondaryButton>
                    </div>
                </div>

                <!-- Approved Actions (Destination can complete/receive items) -->
                <div v-if="canComplete" class="overflow-hidden bg-white shadow-sm sm:rounded-lg">
                    <div class="p-6">
                        <h3 class="text-lg font-medium text-gray-900 mb-4">Receive Items</h3>
                        <p class="text-sm text-gray-600 mb-4">Receive {{ transfer.quantity_approved }} items from {{ transfer.source_location?.name || 'source location' }}.</p>
                        <form @submit.prevent="complete" class="space-y-4">
                            <div class="flex items-center gap-2">
                                <input type="checkbox" id="create_new_item" v-model="completeForm.create_new_item" class="rounded border-gray-300">
                                <label for="create_new_item" class="text-sm text-gray-700">Create as new item in this location</label>
                            </div>
                            <!-- Merge with existing item dropdown -->
                            <div v-if="!completeForm.create_new_item && destinationItems.length > 0" class="mt-4">
                                <InputLabel for="merge_with_item_id" value="Merge with existing item *" />
                                <select
                                    id="merge_with_item_id"
                                    v-model="completeForm.merge_with_item_id"
                                    class="mt-1 block w-full border-gray-300 rounded-md shadow-sm focus:border-indigo-500 focus:ring-indigo-500"
                                    required
                                >
                                    <option :value="null">Select an item to merge with</option>
                                    <option v-for="item in destinationItems" :key="item.id" :value="item.id">
                                        {{ item.name }} ({{ item.sku }}) - Qty: {{ item.quantity_on_hand }}
                                    </option>
                                </select>
                                <InputError :message="completeForm.errors.merge_with_item_id" class="mt-2" />
                            </div>
                            <div v-if="!completeForm.create_new_item && destinationItems.length === 0" class="mt-4 text-sm text-yellow-600">
                                No existing items in this location. Please create as new item.
                            </div>
                            <PrimaryButton :disabled="completeForm.processing || (!completeForm.create_new_item && !completeForm.merge_with_item_id)">Complete Transfer</PrimaryButton>
                        </form>
                    </div>
                </div>

                <!-- Source can cancel approved transfers -->
                <div v-if="canCancel && transfer.status === 'approved'" class="overflow-hidden bg-white shadow-sm sm:rounded-lg">
                    <div class="p-6">
                        <h3 class="text-lg font-medium text-gray-900 mb-4">Transfer Status</h3>
                        <p class="text-sm text-gray-600 mb-4">This transfer has been approved and is waiting to be completed by the destination.</p>
                        <SecondaryButton @click="cancel">Cancel Transfer</SecondaryButton>
                    </div>
                </div>

                <!-- Loan Return Actions (Source can mark as returned) -->
                <div v-if="transfer.status === 'completed' && transfer.transfer_type === 'loan' && transfer.source_location_id === location.id && !transfer.actual_return_at" class="overflow-hidden bg-white shadow-sm sm:rounded-lg">
                    <div class="p-6">
                        <h3 class="text-lg font-medium text-gray-900 mb-4">Loan Return</h3>
                        <p class="text-sm text-gray-600 mb-4">Mark this loan as returned when items are received back.</p>
                        <PrimaryButton @click="returnLoan">Mark as Returned</PrimaryButton>
                    </div>
                </div>

                <!-- Loan Already Returned -->
                <div v-if="transfer.transfer_type === 'loan' && transfer.actual_return_at" class="overflow-hidden bg-white shadow-sm sm:rounded-lg">
                    <div class="p-6">
                        <h3 class="text-lg font-medium text-gray-900 mb-4">Loan Returned</h3>
                        <p class="text-sm text-gray-600">This loan was returned on {{ new Date(transfer.actual_return_at).toLocaleDateString() }}.</p>
                    </div>
                </div>
            </div>
        </div>
    </AuthenticatedLayout>
</template>

