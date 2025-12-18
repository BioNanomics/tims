<script setup lang="ts">
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import { Head, Link, router, useForm } from '@inertiajs/vue3';
import { ref, computed } from 'vue';
import PrimaryButton from '@/Components/PrimaryButton.vue';
import InputLabel from '@/Components/InputLabel.vue';
import InputError from '@/Components/InputError.vue';

interface Location {
    id: number;
    name: string;
    description: string | null;
}

interface User {
    id: number;
    name: string;
    email: string;
}

interface TrustRelationshipTransaction {
    id: number;
    amount: string;
    type: 'credit' | 'debit' | 'transfer_charge';
    description: string;
    balance_after: string;
    created_at: string;
    performed_by?: User;
    performed_by_location?: Location;
    transfer?: {
        id: number;
    };
}

interface TrustRelationship {
    id: number;
    requester_location_id: number;
    requested_location_id: number;
    status: 'pending' | 'approved' | 'rejected' | 'revoked';
    requested_at: string;
    responded_at: string | null;
    revoked_at: string | null;
    balance?: string;
    balance_for_location?: number;
    charge_setting?: 'always' | 'ask' | 'never';
    emergency_override?: boolean;
    notes?: string | null;
    requester_location?: Location;
    requested_location?: Location;
    other_location?: Location;
    recent_transactions?: TrustRelationshipTransaction[];
}

const props = defineProps<{
    location: Location;
    outgoing: TrustRelationship[];
    incoming: TrustRelationship[];
    availableLocations: Location[];
}>();

const showCreateForm = ref(false);
const expandedRelationshipId = ref<number | null>(null);
const showCreditForm = ref<number | null>(null);
const showDebitForm = ref<number | null>(null);
const showSettingsForm = ref<number | null>(null);

const form = useForm({
    requested_location_id: '',
});

const creditForms = ref<Record<number, any>>({});
const debitForms = ref<Record<number, any>>({});
const settingsForms = ref<Record<number, any>>({});

const submitTrustRequest = () => {
    form.post(route('locations.trust-requests.store', props.location.id), {
        onSuccess: () => {
            form.reset();
            showCreateForm.value = false;
        },
    });
};

const revokeTrust = (trustRelationshipId: number) => {
    if (confirm('Are you sure you want to revoke this trust relationship?')) {
        router.delete(route('locations.trust-relationships.destroy', {
            location: props.location.id,
            trustRelationship: trustRelationshipId
        }));
    }
};

const toggleExpanded = (relationshipId: number) => {
    if (expandedRelationshipId.value === relationshipId) {
        expandedRelationshipId.value = null;
        showCreditForm.value = null;
        showDebitForm.value = null;
        showSettingsForm.value = null;
    } else {
        expandedRelationshipId.value = relationshipId;
    }
};

const getCreditForm = (relationship: TrustRelationship) => {
    if (!creditForms.value[relationship.id]) {
        creditForms.value[relationship.id] = useForm({
            amount: '',
            description: '',
        });
    }
    return creditForms.value[relationship.id];
};

const getDebitForm = (relationship: TrustRelationship) => {
    if (!debitForms.value[relationship.id]) {
        debitForms.value[relationship.id] = useForm({
            amount: '',
            description: '',
        });
    }
    return debitForms.value[relationship.id];
};

const getSettingsForm = (relationship: TrustRelationship) => {
    if (!settingsForms.value[relationship.id]) {
        settingsForms.value[relationship.id] = useForm({
            charge_setting: relationship.charge_setting || 'ask',
            emergency_override: relationship.emergency_override || false,
            notes: relationship.notes || '',
        });
    }
    return settingsForms.value[relationship.id];
};

const submitCredit = (relationship: TrustRelationship) => {
    const form = getCreditForm(relationship);
    const otherLocation = relationship.other_location!;

    form.post(route('locations.trust-accounts.credit', {
        location: props.location.id,
        trustedLocation: otherLocation.id
    }), {
        onSuccess: () => {
            form.reset();
            showCreditForm.value = null;
        },
    });
};

const submitDebit = (relationship: TrustRelationship) => {
    const form = getDebitForm(relationship);
    const otherLocation = relationship.other_location!;

    form.post(route('locations.trust-accounts.debit', {
        location: props.location.id,
        trustedLocation: otherLocation.id
    }), {
        onSuccess: () => {
            form.reset();
            showDebitForm.value = null;
        },
    });
};

const submitSettings = (relationship: TrustRelationship) => {
    const form = getSettingsForm(relationship);
    const otherLocation = relationship.other_location!;

    form.patch(route('locations.trust-accounts.update', {
        location: props.location.id,
        trustedLocation: otherLocation.id
    }), {
        onSuccess: () => {
            showSettingsForm.value = null;
        },
    });
};

const formatBalance = (balance: number) => {
    if (balance > 0) {
        return {
            text: `They owe you $${balance.toFixed(2)}`,
            color: 'text-green-600',
            icon: '↑'
        };
    } else if (balance < 0) {
        return {
            text: `You owe them $${Math.abs(balance).toFixed(2)}`,
            color: 'text-red-600',
            icon: '↓'
        };
    } else {
        return {
            text: 'Balance is even',
            color: 'text-gray-600',
            icon: '='
        };
    }
};

const formatChargeSetting = (setting: string) => {
    const settings = {
        always: 'Always charge',
        ask: 'Ask each time',
        never: 'Never charge',
    };
    return settings[setting as keyof typeof settings] || setting;
};

const formatTransactionType = (type: string) => {
    const types = {
        credit: 'Credit',
        debit: 'Debit',
        transfer_charge: 'Transfer Charge',
    };
    return types[type as keyof typeof types] || type;
};

const getStatusBadgeClass = (status: string) => {
    const classes = {
        pending: 'bg-yellow-100 text-yellow-800',
        approved: 'bg-green-100 text-green-800',
        rejected: 'bg-red-100 text-red-800',
        revoked: 'bg-gray-100 text-gray-800',
    };
    return classes[status as keyof typeof classes] || 'bg-gray-100 text-gray-800';
};
</script>

<template>
    <Head :title="`Trust Relationships - ${location.name}`" />

    <AuthenticatedLayout>
        <template #header>
            <div class="flex items-center justify-between">
                <h2 class="text-xl font-semibold leading-tight text-gray-800">
                    Trust Relationships - {{ location.name }}
                </h2>
                <Link
                    :href="route('locations.show', location.id)"
                    class="rounded-md bg-gray-600 px-4 py-2 text-sm font-semibold text-white shadow-sm hover:bg-gray-500"
                >
                    Back to Location
                </Link>
            </div>
        </template>

        <div class="py-12">
            <div class="mx-auto max-w-7xl sm:px-6 lg:px-8">
                <!-- Create Trust Request Form -->
                <div class="mb-8 overflow-hidden bg-white shadow-sm sm:rounded-lg">
                    <div class="p-6">
                        <div class="mb-4 flex items-center justify-between">
                            <h3 class="text-lg font-semibold text-gray-900">Request Trust Relationship</h3>
                            <button
                                @click="showCreateForm = !showCreateForm"
                                class="text-sm text-indigo-600 hover:text-indigo-500"
                            >
                                {{ showCreateForm ? 'Cancel' : 'New Request' }}
                            </button>
                        </div>
                        <form v-if="showCreateForm" @submit.prevent="submitTrustRequest" class="space-y-4">
                            <div>
                                <InputLabel for="requested_location_id" value="Select Location" />
                                <select
                                    id="requested_location_id"
                                    v-model="form.requested_location_id"
                                    class="mt-1 block w-full rounded-md border-gray-300 shadow-sm focus:border-indigo-500 focus:ring-indigo-500"
                                >
                                    <option value="">Choose a location...</option>
                                    <option
                                        v-for="loc in availableLocations"
                                        :key="loc.id"
                                        :value="loc.id"
                                    >
                                        {{ loc.name }}
                                    </option>
                                </select>
                                <InputError :message="form.errors.requested_location_id" class="mt-2" />
                            </div>
                            <PrimaryButton :disabled="form.processing">
                                Send Trust Request
                            </PrimaryButton>
                        </form>
                    </div>
                </div>

                <!-- Outgoing Trust Requests -->
                <div class="mb-8 overflow-hidden bg-white shadow-sm sm:rounded-lg">
                    <div class="p-6">
                        <h3 class="mb-4 text-lg font-semibold text-gray-900">Outgoing Trust Requests</h3>
                        <div v-if="outgoing.length === 0" class="text-gray-500">
                            No outgoing trust requests.
                        </div>
                        <div v-else class="space-y-4">
                            <div
                                v-for="trust in outgoing"
                                :key="trust.id"
                                class="rounded-lg border border-gray-200"
                            >
                                <!-- Relationship Header -->
                                <div class="flex items-center justify-between p-4">
                                    <div class="flex-1">
                                        <h4 class="font-semibold text-gray-900">
                                            {{ trust.requested_location?.name }}
                                        </h4>
                                        <p class="text-sm text-gray-500">
                                            Requested: {{ new Date(trust.requested_at).toLocaleDateString() }}
                                        </p>

                                        <!-- Balance info for approved relationships -->
                                        <div v-if="trust.status === 'approved' && trust.balance_for_location !== undefined" class="mt-2 flex items-center gap-4">
                                            <div>
                                                <span class="text-xs text-gray-500">Balance: </span>
                                                <span :class="formatBalance(trust.balance_for_location).color" class="font-semibold">
                                                    {{ formatBalance(trust.balance_for_location).text }}
                                                </span>
                                            </div>
                                            <div>
                                                <span class="text-xs text-gray-500">When you send: </span>
                                                <span class="text-sm text-gray-700">{{ formatChargeSetting(trust.charge_setting!) }}</span>
                                            </div>
                                        </div>
                                    </div>
                                    <div class="flex items-center gap-3">
                                        <span
                                            :class="getStatusBadgeClass(trust.status)"
                                            class="rounded-full px-3 py-1 text-xs font-semibold"
                                        >
                                            {{ trust.status }}
                                        </span>
                                        <button
                                            v-if="trust.status === 'approved'"
                                            @click="toggleExpanded(trust.id)"
                                            class="rounded-md bg-indigo-600 px-3 py-1 text-sm text-white hover:bg-indigo-500"
                                        >
                                            {{ expandedRelationshipId === trust.id ? 'Close' : 'Manage Balance' }}
                                        </button>
                                        <button
                                            v-if="trust.status === 'approved'"
                                            @click="revokeTrust(trust.id)"
                                            class="rounded-md bg-red-600 px-3 py-1 text-sm text-white hover:bg-red-500"
                                        >
                                            Revoke
                                        </button>
                                    </div>
                                </div>

                                <!-- Expanded Balance Management Section -->
                                <div v-if="expandedRelationshipId === trust.id && trust.status === 'approved'" class="border-t border-gray-200 bg-gray-50 p-6">
                                    <div class="grid grid-cols-1 gap-6 lg:grid-cols-2">
                                        <!-- Left Column: Forms -->
                                        <div class="space-y-6">
                                            <!-- Credit Form -->
                                            <div class="rounded-lg bg-white p-4 shadow">
                                                <div class="mb-3 flex items-center justify-between">
                                                    <h5 class="font-semibold text-gray-900">Add Credit</h5>
                                                    <button
                                                        @click="showCreditForm = showCreditForm === trust.id ? null : trust.id"
                                                        class="text-sm text-indigo-600 hover:text-indigo-500"
                                                    >
                                                        {{ showCreditForm === trust.id ? 'Cancel' : 'Show Form' }}
                                                    </button>
                                                </div>
                                                <form v-if="showCreditForm === trust.id" @submit.prevent="submitCredit(trust)" class="space-y-3">
                                                    <div>
                                                        <InputLabel for="credit_amount" value="Amount ($)" />
                                                        <input
                                                            id="credit_amount"
                                                            v-model="getCreditForm(trust).amount"
                                                            type="number"
                                                            step="0.01"
                                                            min="0.01"
                                                            class="mt-1 block w-full rounded-md border-gray-300 shadow-sm focus:border-indigo-500 focus:ring-indigo-500"
                                                            required
                                                        />
                                                        <InputError :message="getCreditForm(trust).errors.amount" class="mt-1" />
                                                    </div>
                                                    <div>
                                                        <InputLabel for="credit_description" value="Description (min 3 characters)" />
                                                        <textarea
                                                            id="credit_description"
                                                            v-model="getCreditForm(trust).description"
                                                            rows="2"
                                                            minlength="3"
                                                            class="mt-1 block w-full rounded-md border-gray-300 shadow-sm focus:border-indigo-500 focus:ring-indigo-500"
                                                            required
                                                        ></textarea>
                                                        <InputError :message="getCreditForm(trust).errors.description" class="mt-1" />
                                                    </div>
                                                    <PrimaryButton :disabled="getCreditForm(trust).processing">
                                                        Add Credit
                                                    </PrimaryButton>
                                                </form>
                                            </div>

                                            <!-- Debit Form -->
                                            <div class="rounded-lg bg-white p-4 shadow">
                                                <div class="mb-3 flex items-center justify-between">
                                                    <h5 class="font-semibold text-gray-900">Remove Credit (Debit)</h5>
                                                    <button
                                                        @click="showDebitForm = showDebitForm === trust.id ? null : trust.id"
                                                        class="text-sm text-indigo-600 hover:text-indigo-500"
                                                    >
                                                        {{ showDebitForm === trust.id ? 'Cancel' : 'Show Form' }}
                                                    </button>
                                                </div>
                                                <form v-if="showDebitForm === trust.id" @submit.prevent="submitDebit(trust)" class="space-y-3">
                                                    <div>
                                                        <InputLabel for="debit_amount" value="Amount ($)" />
                                                        <input
                                                            id="debit_amount"
                                                            v-model="getDebitForm(trust).amount"
                                                            type="number"
                                                            step="0.01"
                                                            min="0.01"
                                                            class="mt-1 block w-full rounded-md border-gray-300 shadow-sm focus:border-indigo-500 focus:ring-indigo-500"
                                                            required
                                                        />
                                                        <InputError :message="getDebitForm(trust).errors.amount" class="mt-1" />
                                                    </div>
                                                    <div>
                                                        <InputLabel for="debit_description" value="Description (min 3 characters)" />
                                                        <textarea
                                                            id="debit_description"
                                                            v-model="getDebitForm(trust).description"
                                                            rows="2"
                                                            minlength="3"
                                                            class="mt-1 block w-full rounded-md border-gray-300 shadow-sm focus:border-indigo-500 focus:ring-indigo-500"
                                                            required
                                                        ></textarea>
                                                        <InputError :message="getDebitForm(trust).errors.description" class="mt-1" />
                                                    </div>
                                                    <PrimaryButton :disabled="getDebitForm(trust).processing">
                                                        Remove Credit
                                                    </PrimaryButton>
                                                </form>
                                            </div>

                                            <!-- Settings Form -->
                                            <div class="rounded-lg bg-white p-4 shadow">
                                                <div class="mb-3 flex items-center justify-between">
                                                    <h5 class="font-semibold text-gray-900">Charge Settings</h5>
                                                    <button
                                                        @click="showSettingsForm = showSettingsForm === trust.id ? null : trust.id"
                                                        class="text-sm text-indigo-600 hover:text-indigo-500"
                                                    >
                                                        {{ showSettingsForm === trust.id ? 'Cancel' : 'Edit Settings' }}
                                                    </button>
                                                </div>
                                                <form v-if="showSettingsForm === trust.id" @submit.prevent="submitSettings(trust)" class="space-y-3">
                                                    <div>
                                                        <InputLabel value="When you send items to this location:" />
                                                        <div class="mt-2 space-y-2">
                                                            <label class="flex items-center">
                                                                <input
                                                                    v-model="getSettingsForm(trust).charge_setting"
                                                                    type="radio"
                                                                    value="always"
                                                                    class="rounded-full border-gray-300 text-indigo-600 focus:ring-indigo-500"
                                                                />
                                                                <span class="ml-2 text-sm text-gray-700">Always charge (auto-deduct from balance)</span>
                                                            </label>
                                                            <label class="flex items-center">
                                                                <input
                                                                    v-model="getSettingsForm(trust).charge_setting"
                                                                    type="radio"
                                                                    value="ask"
                                                                    class="rounded-full border-gray-300 text-indigo-600 focus:ring-indigo-500"
                                                                />
                                                                <span class="ml-2 text-sm text-gray-700">Ask each time (show checkbox during transfer)</span>
                                                            </label>
                                                            <label class="flex items-center">
                                                                <input
                                                                    v-model="getSettingsForm(trust).charge_setting"
                                                                    type="radio"
                                                                    value="never"
                                                                    class="rounded-full border-gray-300 text-indigo-600 focus:ring-indigo-500"
                                                                />
                                                                <span class="ml-2 text-sm text-gray-700">Never charge (no effect on balance)</span>
                                                            </label>
                                                        </div>
                                                    </div>
                                                    <PrimaryButton :disabled="getSettingsForm(trust).processing">
                                                        Save Settings
                                                    </PrimaryButton>
                                                </form>
                                                <div v-else class="text-sm text-gray-600">
                                                    Current setting: <span class="font-semibold">{{ formatChargeSetting(trust.charge_setting!) }}</span>
                                                </div>
                                            </div>
                                        </div>

                                        <!-- Right Column: Transaction History -->
                                        <div class="rounded-lg bg-white p-4 shadow">
                                            <h5 class="mb-3 font-semibold text-gray-900">Recent Transactions</h5>
                                            <div v-if="!trust.recent_transactions || trust.recent_transactions.length === 0" class="text-sm text-gray-500">
                                                No transactions yet.
                                            </div>
                                            <div v-else class="space-y-2">
                                                <div
                                                    v-for="transaction in trust.recent_transactions"
                                                    :key="transaction.id"
                                                    class="flex items-start justify-between border-b border-gray-100 pb-2 last:border-0"
                                                >
                                                    <div class="flex-1">
                                                        <div class="flex items-center gap-2">
                                                            <span
                                                                :class="{
                                                                    'text-green-600': transaction.type === 'credit',
                                                                    'text-red-600': transaction.type === 'debit',
                                                                    'text-blue-600': transaction.type === 'transfer_charge'
                                                                }"
                                                                class="font-semibold"
                                                            >
                                                                {{ transaction.type === 'debit' ? '-' : '+' }}${{ parseFloat(transaction.amount).toFixed(2) }}
                                                            </span>
                                                            <span class="text-xs text-gray-500">{{ formatTransactionType(transaction.type) }}</span>
                                                        </div>
                                                        <p class="text-xs text-gray-600">{{ transaction.description }}</p>
                                                        <p class="text-xs text-gray-400">
                                                            {{ new Date(transaction.created_at).toLocaleString() }}
                                                        </p>
                                                    </div>
                                                    <div class="text-right text-xs text-gray-500">
                                                        Balance: ${{ parseFloat(transaction.balance_after).toFixed(2) }}
                                                    </div>
                                                </div>
                                            </div>
                                        </div>
                                    </div>
                                </div>
                            </div>
                        </div>
                    </div>
                </div>

                <!-- Incoming Trust Requests -->
                <div class="overflow-hidden bg-white shadow-sm sm:rounded-lg">
                    <div class="p-6">
                        <div class="mb-4 flex items-center justify-between">
                            <h3 class="text-lg font-semibold text-gray-900">Incoming Trust Requests</h3>
                            <Link
                                :href="route('locations.trust-requests.pending', location.id)"
                                class="text-sm text-indigo-600 hover:text-indigo-500"
                            >
                                Manage Pending Requests
                            </Link>
                        </div>
                        <div v-if="incoming.length === 0" class="text-gray-500">
                            No incoming trust requests.
                        </div>
                        <div v-else class="space-y-4">
                            <div
                                v-for="trust in incoming"
                                :key="trust.id"
                                class="rounded-lg border border-gray-200"
                            >
                                <!-- Relationship Header -->
                                <div class="flex items-center justify-between p-4">
                                    <div class="flex-1">
                                        <h4 class="font-semibold text-gray-900">
                                            {{ trust.requester_location?.name }}
                                        </h4>
                                        <p class="text-sm text-gray-500">
                                            Requested: {{ new Date(trust.requested_at).toLocaleDateString() }}
                                        </p>

                                        <!-- Balance info for approved relationships -->
                                        <div v-if="trust.status === 'approved' && trust.balance_for_location !== undefined" class="mt-2 flex items-center gap-4">
                                            <div>
                                                <span class="text-xs text-gray-500">Balance: </span>
                                                <span :class="formatBalance(trust.balance_for_location).color" class="font-semibold">
                                                    {{ formatBalance(trust.balance_for_location).text }}
                                                </span>
                                            </div>
                                            <div>
                                                <span class="text-xs text-gray-500">When you send: </span>
                                                <span class="text-sm text-gray-700">{{ formatChargeSetting(trust.charge_setting!) }}</span>
                                            </div>
                                        </div>
                                    </div>
                                    <div class="flex items-center gap-3">
                                        <span
                                            :class="getStatusBadgeClass(trust.status)"
                                            class="rounded-full px-3 py-1 text-xs font-semibold"
                                        >
                                            {{ trust.status }}
                                        </span>
                                        <button
                                            v-if="trust.status === 'approved'"
                                            @click="toggleExpanded(trust.id)"
                                            class="rounded-md bg-indigo-600 px-3 py-1 text-sm text-white hover:bg-indigo-500"
                                        >
                                            {{ expandedRelationshipId === trust.id ? 'Close' : 'Manage Balance' }}
                                        </button>
                                        <button
                                            v-if="trust.status === 'approved'"
                                            @click="revokeTrust(trust.id)"
                                            class="rounded-md bg-red-600 px-3 py-1 text-sm text-white hover:bg-red-500"
                                        >
                                            Revoke
                                        </button>
                                    </div>
                                </div>

                                <!-- Expanded Balance Management Section (same as outgoing) -->
                                <div v-if="expandedRelationshipId === trust.id && trust.status === 'approved'" class="border-t border-gray-200 bg-gray-50 p-6">
                                    <div class="grid grid-cols-1 gap-6 lg:grid-cols-2">
                                        <!-- Left Column: Forms -->
                                        <div class="space-y-6">
                                            <!-- Credit Form -->
                                            <div class="rounded-lg bg-white p-4 shadow">
                                                <div class="mb-3 flex items-center justify-between">
                                                    <h5 class="font-semibold text-gray-900">Add Credit</h5>
                                                    <button
                                                        @click="showCreditForm = showCreditForm === trust.id ? null : trust.id"
                                                        class="text-sm text-indigo-600 hover:text-indigo-500"
                                                    >
                                                        {{ showCreditForm === trust.id ? 'Cancel' : 'Show Form' }}
                                                    </button>
                                                </div>
                                                <form v-if="showCreditForm === trust.id" @submit.prevent="submitCredit(trust)" class="space-y-3">
                                                    <div>
                                                        <InputLabel for="credit_amount_in" value="Amount ($)" />
                                                        <input
                                                            id="credit_amount_in"
                                                            v-model="getCreditForm(trust).amount"
                                                            type="number"
                                                            step="0.01"
                                                            min="0.01"
                                                            class="mt-1 block w-full rounded-md border-gray-300 shadow-sm focus:border-indigo-500 focus:ring-indigo-500"
                                                            required
                                                        />
                                                        <InputError :message="getCreditForm(trust).errors.amount" class="mt-1" />
                                                    </div>
                                                    <div>
                                                        <InputLabel for="credit_description_in" value="Description (min 3 characters)" />
                                                        <textarea
                                                            id="credit_description_in"
                                                            v-model="getCreditForm(trust).description"
                                                            rows="2"
                                                            minlength="3"
                                                            class="mt-1 block w-full rounded-md border-gray-300 shadow-sm focus:border-indigo-500 focus:ring-indigo-500"
                                                            required
                                                        ></textarea>
                                                        <InputError :message="getCreditForm(trust).errors.description" class="mt-1" />
                                                    </div>
                                                    <PrimaryButton :disabled="getCreditForm(trust).processing">
                                                        Add Credit
                                                    </PrimaryButton>
                                                </form>
                                            </div>

                                            <!-- Debit Form -->
                                            <div class="rounded-lg bg-white p-4 shadow">
                                                <div class="mb-3 flex items-center justify-between">
                                                    <h5 class="font-semibold text-gray-900">Remove Credit (Debit)</h5>
                                                    <button
                                                        @click="showDebitForm = showDebitForm === trust.id ? null : trust.id"
                                                        class="text-sm text-indigo-600 hover:text-indigo-500"
                                                    >
                                                        {{ showDebitForm === trust.id ? 'Cancel' : 'Show Form' }}
                                                    </button>
                                                </div>
                                                <form v-if="showDebitForm === trust.id" @submit.prevent="submitDebit(trust)" class="space-y-3">
                                                    <div>
                                                        <InputLabel for="debit_amount_in" value="Amount ($)" />
                                                        <input
                                                            id="debit_amount_in"
                                                            v-model="getDebitForm(trust).amount"
                                                            type="number"
                                                            step="0.01"
                                                            min="0.01"
                                                            class="mt-1 block w-full rounded-md border-gray-300 shadow-sm focus:border-indigo-500 focus:ring-indigo-500"
                                                            required
                                                        />
                                                        <InputError :message="getDebitForm(trust).errors.amount" class="mt-1" />
                                                    </div>
                                                    <div>
                                                        <InputLabel for="debit_description_in" value="Description (min 3 characters)" />
                                                        <textarea
                                                            id="debit_description_in"
                                                            v-model="getDebitForm(trust).description"
                                                            rows="2"
                                                            minlength="3"
                                                            class="mt-1 block w-full rounded-md border-gray-300 shadow-sm focus:border-indigo-500 focus:ring-indigo-500"
                                                            required
                                                        ></textarea>
                                                        <InputError :message="getDebitForm(trust).errors.description" class="mt-1" />
                                                    </div>
                                                    <PrimaryButton :disabled="getDebitForm(trust).processing">
                                                        Remove Credit
                                                    </PrimaryButton>
                                                </form>
                                            </div>

                                            <!-- Settings Form -->
                                            <div class="rounded-lg bg-white p-4 shadow">
                                                <div class="mb-3 flex items-center justify-between">
                                                    <h5 class="font-semibold text-gray-900">Charge Settings</h5>
                                                    <button
                                                        @click="showSettingsForm = showSettingsForm === trust.id ? null : trust.id"
                                                        class="text-sm text-indigo-600 hover:text-indigo-500"
                                                    >
                                                        {{ showSettingsForm === trust.id ? 'Cancel' : 'Edit Settings' }}
                                                    </button>
                                                </div>
                                                <form v-if="showSettingsForm === trust.id" @submit.prevent="submitSettings(trust)" class="space-y-3">
                                                    <div>
                                                        <InputLabel value="When you send items to this location:" />
                                                        <div class="mt-2 space-y-2">
                                                            <label class="flex items-center">
                                                                <input
                                                                    v-model="getSettingsForm(trust).charge_setting"
                                                                    type="radio"
                                                                    value="always"
                                                                    class="rounded-full border-gray-300 text-indigo-600 focus:ring-indigo-500"
                                                                />
                                                                <span class="ml-2 text-sm text-gray-700">Always charge (auto-deduct from balance)</span>
                                                            </label>
                                                            <label class="flex items-center">
                                                                <input
                                                                    v-model="getSettingsForm(trust).charge_setting"
                                                                    type="radio"
                                                                    value="ask"
                                                                    class="rounded-full border-gray-300 text-indigo-600 focus:ring-indigo-500"
                                                                />
                                                                <span class="ml-2 text-sm text-gray-700">Ask each time (show checkbox during transfer)</span>
                                                            </label>
                                                            <label class="flex items-center">
                                                                <input
                                                                    v-model="getSettingsForm(trust).charge_setting"
                                                                    type="radio"
                                                                    value="never"
                                                                    class="rounded-full border-gray-300 text-indigo-600 focus:ring-indigo-500"
                                                                />
                                                                <span class="ml-2 text-sm text-gray-700">Never charge (no effect on balance)</span>
                                                            </label>
                                                        </div>
                                                    </div>
                                                    <PrimaryButton :disabled="getSettingsForm(trust).processing">
                                                        Save Settings
                                                    </PrimaryButton>
                                                </form>
                                                <div v-else class="text-sm text-gray-600">
                                                    Current setting: <span class="font-semibold">{{ formatChargeSetting(trust.charge_setting!) }}</span>
                                                </div>
                                            </div>
                                        </div>

                                        <!-- Right Column: Transaction History -->
                                        <div class="rounded-lg bg-white p-4 shadow">
                                            <h5 class="mb-3 font-semibold text-gray-900">Recent Transactions</h5>
                                            <div v-if="!trust.recent_transactions || trust.recent_transactions.length === 0" class="text-sm text-gray-500">
                                                No transactions yet.
                                            </div>
                                            <div v-else class="space-y-2">
                                                <div
                                                    v-for="transaction in trust.recent_transactions"
                                                    :key="transaction.id"
                                                    class="flex items-start justify-between border-b border-gray-100 pb-2 last:border-0"
                                                >
                                                    <div class="flex-1">
                                                        <div class="flex items-center gap-2">
                                                            <span
                                                                :class="{
                                                                    'text-green-600': transaction.type === 'credit',
                                                                    'text-red-600': transaction.type === 'debit',
                                                                    'text-blue-600': transaction.type === 'transfer_charge'
                                                                }"
                                                                class="font-semibold"
                                                            >
                                                                {{ transaction.type === 'debit' ? '-' : '+' }}${{ parseFloat(transaction.amount).toFixed(2) }}
                                                            </span>
                                                            <span class="text-xs text-gray-500">{{ formatTransactionType(transaction.type) }}</span>
                                                        </div>
                                                        <p class="text-xs text-gray-600">{{ transaction.description }}</p>
                                                        <p class="text-xs text-gray-400">
                                                            {{ new Date(transaction.created_at).toLocaleString() }}
                                                        </p>
                                                    </div>
                                                    <div class="text-right text-xs text-gray-500">
                                                        Balance: ${{ parseFloat(transaction.balance_after).toFixed(2) }}
                                                    </div>
                                                </div>
                                            </div>
                                        </div>
                                    </div>
                                </div>
                            </div>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    </AuthenticatedLayout>
</template>



