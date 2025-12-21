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

interface TrustRelationship {
    id: number;
    partner_location: {
        id: number;
        name: string;
    };
    status: 'pending' | 'approved' | 'rejected' | 'revoked';
    date: string;
    balance: number | null;
    transfer_count: number;
    awaiting_approval: boolean;
    is_outgoing: boolean;
}

const props = defineProps<{
    location: Location;
    relationships: TrustRelationship[];
    availableLocations: Location[];
    can: {
        manageTrustRelationshipLifecycle: boolean;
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



const getStatusBadgeClass = (status: string) => {
    const classes = {
        pending: 'bg-yellow-100 text-yellow-800',
        approved: 'bg-green-100 text-green-800',
        rejected: 'bg-red-100 text-red-800',
        revoked: 'bg-gray-100 text-gray-800',
    };
    return classes[status as keyof typeof classes] || 'bg-gray-100 text-gray-800';
};

const approveTrustRequest = (relationshipId: number) => {
    router.post(route('locations.trust-requests.approve', { location: props.location.id, trustRelationship: relationshipId }));
};

const rejectTrustRequest = (relationshipId: number) => {
    router.post(route('locations.trust-requests.reject', { location: props.location.id, trustRelationship: relationshipId }));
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
            <div class="mx-auto max-w-7xl sm:px-6 lg:px-8 space-y-8">
                <!-- Create Trust Request Form -->
                <div v-if="can.manageTrustRelationshipLifecycle" class="overflow-hidden bg-white shadow-sm sm:rounded-lg">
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

                <!-- Trust Relationships Table -->
                <div class="overflow-hidden bg-white shadow-sm sm:rounded-lg">
                    <div class="p-6">
                        <h3 class="mb-4 text-lg font-semibold text-gray-900">Trust Relationships</h3>

                        <div v-if="relationships.length === 0" class="text-center py-8 text-gray-500">
                            No trust relationships yet.
                        </div>

                        <div v-else class="overflow-x-auto">
                            <table class="min-w-full divide-y divide-gray-200">
                                <thead class="bg-gray-50">
                                    <tr>
                                        <th scope="col" class="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">
                                            Partner Location
                                        </th>
                                        <th scope="col" class="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">
                                            Date
                                        </th>
                                        <th scope="col" class="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">
                                            Balance
                                        </th>
                                        <th scope="col" class="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">
                                            Items Transferred
                                        </th>
                                        <th scope="col" class="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">
                                            Status/Actions
                                        </th>
                                    </tr>
                                </thead>
                                <tbody class="bg-white divide-y divide-gray-200">
                                    <tr
                                        v-for="relationship in relationships"
                                        :key="relationship.id"
                                        :class="relationship.status === 'approved' ? 'hover:bg-gray-50 cursor-pointer' : ''"
                                        @click="relationship.status === 'approved' ? router.visit(route('locations.trust-relationships.show', { location: location.id, trustRelationship: relationship.id })) : null"
                                    >
                                        <td class="px-6 py-4 whitespace-nowrap">
                                            <div class="text-sm font-medium text-gray-900">
                                                {{ relationship.partner_location.name }}
                                            </div>
                                        </td>
                                        <td class="px-6 py-4 whitespace-nowrap">
                                            <div class="text-sm text-gray-500">
                                                {{ new Date(relationship.date).toLocaleDateString() }}
                                            </div>
                                        </td>
                                        <td class="px-6 py-4 whitespace-nowrap">
                                            <div v-if="relationship.balance !== null" class="text-sm">
                                                <span :class="formatBalance(relationship.balance).color" class="font-semibold">
                                                    {{ formatBalance(relationship.balance).text }}
                                                </span>
                                            </div>
                                            <div v-else class="text-sm text-gray-400">
                                                —
                                            </div>
                                        </td>
                                        <td class="px-6 py-4 whitespace-nowrap">
                                            <div class="text-sm text-gray-900">
                                                {{ relationship.transfer_count }}
                                            </div>
                                        </td>
                                        <td class="px-6 py-4 whitespace-nowrap text-sm">
                                            <!-- Approved status -->
                                            <span
                                                v-if="relationship.status === 'approved'"
                                                :class="getStatusBadgeClass(relationship.status)"
                                                class="inline-flex rounded-full px-3 py-1 text-xs font-semibold"
                                            >
                                                Approved
                                            </span>

                                            <!-- Pending - awaiting other party -->
                                            <span
                                                v-else-if="relationship.status === 'pending' && !relationship.awaiting_approval"
                                                :class="getStatusBadgeClass(relationship.status)"
                                                class="inline-flex rounded-full px-3 py-1 text-xs font-semibold"
                                            >
                                                Pending
                                            </span>

                                            <!-- Pending - awaiting current user's approval -->
                                            <div v-else-if="relationship.status === 'pending' && relationship.awaiting_approval" class="flex gap-2">
                                                <button
                                                    v-if="can.manageTrustRelationshipLifecycle"
                                                    @click.stop="approveTrustRequest(relationship.id)"
                                                    class="inline-flex items-center rounded-md bg-green-600 px-3 py-1 text-xs font-semibold text-white shadow-sm hover:bg-green-500"
                                                >
                                                    Approve
                                                </button>
                                                <button
                                                    v-if="can.manageTrustRelationshipLifecycle"
                                                    @click.stop="rejectTrustRequest(relationship.id)"
                                                    class="inline-flex items-center rounded-md bg-red-600 px-3 py-1 text-xs font-semibold text-white shadow-sm hover:bg-red-500"
                                                >
                                                    Reject
                                                </button>
                                                <span
                                                    v-if="!can.manageTrustRelationshipLifecycle"
                                                    :class="getStatusBadgeClass(relationship.status)"
                                                    class="inline-flex rounded-full px-3 py-1 text-xs font-semibold"
                                                >
                                                    Pending Approval
                                                </span>
                                            </div>

                                            <!-- Other statuses -->
                                            <span
                                                v-else
                                                :class="getStatusBadgeClass(relationship.status)"
                                                class="inline-flex rounded-full px-3 py-1 text-xs font-semibold capitalize"
                                            >
                                                {{ relationship.status }}
                                            </span>
                                        </td>
                                    </tr>
                                </tbody>
                            </table>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    </AuthenticatedLayout>
</template>



