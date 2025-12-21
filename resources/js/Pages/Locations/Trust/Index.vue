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
    can: {
        manageTrustRelationships: boolean;
    };
}>();

const showCreateForm = ref(false);

const form = useForm({
    requested_location_id: '',
});

const submitTrustRequest = () => {
    form.post(route('locations.trust-requests.store', props.location.id), {
        onSuccess: () => {
            form.reset();
            showCreateForm.value = false;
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
                <div v-if="can.manageTrustRelationships" class="mb-8 overflow-hidden bg-white shadow-sm sm:rounded-lg">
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
                            <Link
                                v-for="trust in outgoing"
                                :key="trust.id"
                                :href="trust.status === 'approved' ? route('locations.trust-relationships.show', { location: location.id, trustRelationship: trust.id }) : '#'"
                                :class="[
                                    'block rounded-lg border border-gray-200 p-4 transition-colors',
                                    trust.status === 'approved' ? 'hover:bg-gray-50 cursor-pointer' : 'cursor-default'
                                ]"
                            >
                                <div class="flex items-center justify-between">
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
                                        <span v-if="trust.status === 'approved'" class="text-gray-400">
                                            →
                                        </span>
                                    </div>
                                </div>
                            </Link>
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
                            <Link
                                v-for="trust in incoming"
                                :key="trust.id"
                                :href="trust.status === 'approved' ? route('locations.trust-relationships.show', { location: location.id, trustRelationship: trust.id }) : '#'"
                                :class="[
                                    'block rounded-lg border border-gray-200 p-4 transition-colors',
                                    trust.status === 'approved' ? 'hover:bg-gray-50 cursor-pointer' : 'cursor-default'
                                ]"
                            >
                                <div class="flex items-center justify-between">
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
                                        <span v-if="trust.status === 'approved'" class="text-gray-400">
                                            →
                                        </span>
                                    </div>
                                </div>
                            </Link>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    </AuthenticatedLayout>
</template>



