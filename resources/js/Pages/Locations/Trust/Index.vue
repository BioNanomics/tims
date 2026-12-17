<script setup lang="ts">
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import { Head, Link, router, useForm } from '@inertiajs/vue3';
import { ref } from 'vue';
import BackButton from '@/Components/BackButton.vue';
import PrimaryButton from '@/Components/PrimaryButton.vue';
import SecondaryButton from '@/Components/SecondaryButton.vue';
import InputLabel from '@/Components/InputLabel.vue';
import InputError from '@/Components/InputError.vue';
import QrcodeVue from 'qrcode.vue';
import { getTrustStatusBadgeClass } from '@/Utils/statusColors';
import { formatDate } from '@/Utils/dateUtils';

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
    is_refinery: boolean;
}

interface InvitationToken {
    id: number;
    token: string;
    url: string;
    expires_at: string;
    max_uses: number | null;
    uses_count: number;
    created_by: string | null;
    created_at: string;
}

const props = defineProps<{
    location: Location;
    relationships: TrustRelationship[];
    invitationTokens: InvitationToken[];
    can: {
        manageTrustRelationshipLifecycle: boolean;
    };
}>();

// Invitation link modal state
const showCreateLinkModal = ref(false);
const showGeneratedLinkModal = ref(false);
const generatedLinkUrl = ref('');
const generatedLinkCopied = ref(false);
const qrCodeCopied = ref(false);

const invitationLinkForm = useForm({
    expires_in_days: 7,
    max_uses: 1,
});

const createInvitationLink = () => {
    invitationLinkForm.post(route('locations.trust-invitation-tokens.store', props.location.id), {
        preserveScroll: true,
        onSuccess: () => {
            showCreateLinkModal.value = false;
            invitationLinkForm.reset();

            // Get the newly created invitation link (it will be the first one in the list after creation)
            const newLink = props.invitationTokens[0];
            if (newLink) {
                generatedLinkUrl.value = newLink.url;
                generatedLinkCopied.value = false;
                qrCodeCopied.value = false;
                showGeneratedLinkModal.value = true;
            }
        },
    });
};

const copyGeneratedLink = () => {
    navigator.clipboard.writeText(generatedLinkUrl.value);
    generatedLinkCopied.value = true;
    setTimeout(() => {
        generatedLinkCopied.value = false;
    }, 2000);
};

const copyQRCode = async () => {
    try {
        const canvas = document.querySelector('.qr-code-canvas') as HTMLCanvasElement;
        if (!canvas) return;

        canvas.toBlob(async (blob) => {
            if (!blob) return;

            await navigator.clipboard.write([
                new ClipboardItem({
                    'image/png': blob
                })
            ]);

            qrCodeCopied.value = true;
            setTimeout(() => {
                qrCodeCopied.value = false;
            }, 2000);
        });
    } catch (error) {
        console.error('Failed to copy QR code:', error);
    }
};

const revokeInvitationLink = (tokenId: number) => {
    if (confirm('Are you sure you want to revoke this invitation link? It will no longer work.')) {
        router.delete(route('locations.trust-invitation-tokens.destroy', { location: props.location.id, token: tokenId }));
    }
};

const showExistingLinkQR = (token: InvitationToken) => {
    generatedLinkUrl.value = token.url;
    generatedLinkCopied.value = false;
    qrCodeCopied.value = false;
    showGeneratedLinkModal.value = true;
};

const formatBalance = (balance: number) => {
    if (balance > 0) {
        return {
            text: `They owe you $${balance.toFixed(2)}`,
            color: 'text-green-fg',
            icon: '↑'
        };
    } else if (balance < 0) {
        return {
            text: `You owe them $${Math.abs(balance).toFixed(2)}`,
            color: 'text-red-fg',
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

// Approval modal state
const showApprovalModal = ref(false);
const approvalRelationshipId = ref<number | null>(null);
const approvalPartnerName = ref('');

const approvalForm = useForm({
    charge_setting: 'ask' as 'always' | 'ask' | 'never',
    allow_inventory_browsing: false,
});

const openApprovalModal = (relationship: TrustRelationship) => {
    approvalRelationshipId.value = relationship.id;
    approvalPartnerName.value = relationship.partner_location.name;
    approvalForm.reset();
    showApprovalModal.value = true;
};

const submitApproval = () => {
    if (!approvalRelationshipId.value) return;

    approvalForm.patch(route('trust-relationships.approve', { trustRelationship: approvalRelationshipId.value }), {
        onSuccess: () => {
            showApprovalModal.value = false;
            approvalRelationshipId.value = null;
        },
    });
};

const rejectTrustRequest = (relationshipId: number) => {
    router.patch(route('trust-relationships.reject', { trustRelationship: relationshipId }));
};
</script>

<template>
    <Head :title="`Trust Relationships - ${location.name}`" />

    <AuthenticatedLayout>
        <template #header>
            <div class="flex items-center gap-4">
                <BackButton :href="route('locations.show', location.id)" aria-label="Back to location" />
                <h2 class="text-xl font-semibold leading-tight text-gray-800">
                    Trust Relationships - {{ location.name }}
                </h2>
            </div>
        </template>

        <div class="py-12">
            <div class="mx-auto max-w-7xl sm:px-6 lg:px-8 space-y-8">
                <!-- Invitation Links Section -->
                <div v-if="can.manageTrustRelationshipLifecycle" class="overflow-hidden bg-surface shadow-sm sm:rounded-lg">
                    <div class="p-6">
                        <div class="mb-4">
                            <h3 class="text-lg font-semibold text-gray-900">Invite Locations to Trust</h3>
                            <p class="mt-1 text-sm text-gray-500">
                                Generate a shareable link or QR code to invite other locations to establish a trust relationship.
                            </p>
                            <div class="mt-3">
                                <PrimaryButton @click="showCreateLinkModal = true">
                                    Generate Invitation Link
                                </PrimaryButton>
                            </div>
                        </div>

                        <!-- Active Invitation Links -->
                        <div v-if="invitationTokens.length > 0" class="mt-6">
                            <h4 class="text-sm font-medium text-gray-700 mb-3">Active Invitation Links</h4>

                            <!-- Desktop Table View (hidden on mobile) -->
                            <div class="hidden md:block overflow-x-auto">
                                <table class="min-w-full divide-y divide-gray-200">
                                    <thead class="bg-gray-50">
                                        <tr>
                                            <th scope="col" class="px-4 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">Created</th>
                                            <th scope="col" class="px-4 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">Expires</th>
                                            <th scope="col" class="px-4 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">Uses</th>
                                            <th scope="col" class="px-4 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">Actions</th>
                                        </tr>
                                    </thead>
                                    <tbody class="bg-surface divide-y divide-gray-200">
                                        <tr v-for="token in invitationTokens" :key="token.id">
                                            <td class="px-4 py-3 whitespace-nowrap text-sm text-gray-500">
                                                {{ formatDate(token.created_at, 'short') }}
                                                <span v-if="token.created_by" class="text-gray-500">by {{ token.created_by }}</span>
                                            </td>
                                            <td class="px-4 py-3 whitespace-nowrap text-sm text-gray-500">
                                                {{ formatDate(token.expires_at, 'short') }}
                                            </td>
                                            <td class="px-4 py-3 whitespace-nowrap text-sm text-gray-500">
                                                {{ token.uses_count }} / {{ token.max_uses ?? '∞' }}
                                            </td>
                                            <td class="px-4 py-3 whitespace-nowrap text-sm">
                                                <div class="flex gap-2">
                                                    <button
                                                        @click="showExistingLinkQR(token)"
                                                        class="text-link hover:text-brand-900"
                                                    >
                                                        View Link/QR
                                                    </button>
                                                    <button
                                                        @click="revokeInvitationLink(token.id)"
                                                        class="text-red-fg hover:text-red-900"
                                                    >
                                                        Revoke
                                                    </button>
                                                </div>
                                            </td>
                                        </tr>
                                    </tbody>
                                </table>
                            </div>

                            <!-- Mobile Card View (visible only on mobile) -->
                            <div class="md:hidden space-y-3">
                                <div
                                    v-for="token in invitationTokens"
                                    :key="token.id"
                                    class="bg-surface border border-gray-200 rounded-lg p-4"
                                >
                                    <!-- Details Grid -->
                                    <div class="grid grid-cols-2 gap-3 text-sm mb-4">
                                        <div>
                                            <span class="text-gray-500 text-xs">Created</span>
                                            <p class="font-medium text-gray-900">
                                                {{ formatDate(token.created_at, 'short') }}
                                            </p>
                                            <p v-if="token.created_by" class="text-xs text-gray-500">by {{ token.created_by }}</p>
                                        </div>
                                        <div>
                                            <span class="text-gray-500 text-xs">Expires</span>
                                            <p class="font-medium text-gray-900">{{ formatDate(token.expires_at, 'short') }}</p>
                                        </div>
                                        <div class="col-span-2">
                                            <span class="text-gray-500 text-xs">Uses</span>
                                            <p class="font-medium text-gray-900">{{ token.uses_count }} / {{ token.max_uses ?? '∞' }}</p>
                                        </div>
                                    </div>

                                    <!-- Action Buttons -->
                                    <div class="flex flex-col gap-2">
                                        <button
                                            @click="showExistingLinkQR(token)"
                                            class="w-full min-h-[44px] px-4 py-2 bg-brand-600 text-white rounded-md hover:bg-brand-700 active:bg-brand-700 font-medium"
                                        >
                                            View Link/QR
                                        </button>
                                        <button
                                            @click="revokeInvitationLink(token.id)"
                                            class="w-full min-h-[44px] px-4 py-2 bg-surface border border-red-300 text-red-fg rounded-md hover:bg-red-50 active:bg-red-100 font-medium"
                                        >
                                            Revoke
                                        </button>
                                    </div>
                                </div>
                            </div>
                        </div>
                    </div>
                </div>

                <!-- Trust Relationships Table -->
                <div class="overflow-hidden bg-surface shadow-sm sm:rounded-lg">
                    <div class="p-6">
                        <h3 class="mb-4 text-lg font-semibold text-gray-900">Trust Relationships</h3>

                        <div v-if="relationships.length === 0" class="text-center py-8 text-gray-500">
                            No trust relationships yet.
                        </div>

                        <!-- Desktop Table View (hidden on mobile) -->
                        <div v-if="relationships.length > 0" class="hidden md:block overflow-x-auto">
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
                                <tbody class="bg-surface divide-y divide-gray-200">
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
                                            <span
                                                v-if="relationship.is_refinery"
                                                class="mt-1 inline-flex rounded-full bg-brand-100 px-2 py-0.5 text-xs font-semibold text-brand-800"
                                            >
                                                Required REFINERY relationship
                                            </span>
                                        </td>
                                        <td class="px-6 py-4 whitespace-nowrap">
                                            <div class="text-sm text-gray-500">
                                                {{ formatDate(relationship.date, 'short') }}
                                            </div>
                                        </td>
                                        <td class="px-6 py-4 whitespace-nowrap">
                                            <div v-if="relationship.balance !== null" class="text-sm">
                                                <span :class="formatBalance(relationship.balance).color" class="font-semibold">
                                                    {{ formatBalance(relationship.balance).text }}
                                                </span>
                                            </div>
                                            <div v-else class="text-sm text-gray-500">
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
                                                :class="getTrustStatusBadgeClass(relationship.status)"
                                                class="inline-flex rounded-full px-3 py-1 text-xs font-semibold"
                                            >
                                                Approved
                                            </span>

                                            <!-- Pending - awaiting other party -->
                                            <span
                                                v-else-if="relationship.status === 'pending' && !relationship.awaiting_approval"
                                                :class="getTrustStatusBadgeClass(relationship.status)"
                                                class="inline-flex rounded-full px-3 py-1 text-xs font-semibold"
                                            >
                                                Pending
                                            </span>

                                            <!-- Pending - awaiting current user's approval -->
                                            <div v-else-if="relationship.status === 'pending' && relationship.awaiting_approval" class="flex gap-2">
                                                <button
                                                    v-if="can.manageTrustRelationshipLifecycle"
                                                    @click.stop="openApprovalModal(relationship)"
                                                    class="inline-flex items-center rounded-md bg-green-600 px-3 py-1 text-xs font-semibold text-white shadow-sm hover:bg-green-700"
                                                >
                                                    Approve
                                                </button>
                                                <button
                                                    v-if="can.manageTrustRelationshipLifecycle"
                                                    @click.stop="rejectTrustRequest(relationship.id)"
                                                    class="inline-flex items-center rounded-md bg-red-600 px-3 py-1 text-xs font-semibold text-white shadow-sm hover:bg-red-700"
                                                >
                                                    Reject
                                                </button>
                                                <span
                                                    v-if="!can.manageTrustRelationshipLifecycle"
                                                    :class="getTrustStatusBadgeClass(relationship.status)"
                                                    class="inline-flex rounded-full px-3 py-1 text-xs font-semibold"
                                                >
                                                    Pending Approval
                                                </span>
                                            </div>

                                            <!-- Other statuses -->
                                            <span
                                                v-else
                                                :class="getTrustStatusBadgeClass(relationship.status)"
                                                class="inline-flex rounded-full px-3 py-1 text-xs font-semibold capitalize"
                                            >
                                                {{ relationship.status }}
                                            </span>
                                        </td>
                                    </tr>
                                </tbody>
                            </table>
                        </div>

                        <!-- Mobile Card View (visible only on mobile) -->
                        <div v-if="relationships.length > 0" class="md:hidden space-y-4">
                            <div
                                v-for="relationship in relationships"
                                :key="relationship.id"
                                class="bg-surface border border-gray-200 rounded-lg p-4"
                                :class="relationship.status === 'approved' ? 'cursor-pointer active:bg-gray-50' : ''"
                                @click="relationship.status === 'approved' ? router.visit(route('locations.trust-relationships.show', { location: location.id, trustRelationship: relationship.id })) : null"
                            >
                                <!-- Partner Location -->
                                <div class="mb-3">
                                    <span class="text-gray-500 text-xs">Partner Location</span>
                                    <p class="font-semibold text-gray-900">{{ relationship.partner_location.name }}</p>
                                    <span
                                        v-if="relationship.is_refinery"
                                        class="mt-1 inline-flex rounded-full bg-brand-100 px-2 py-0.5 text-xs font-semibold text-brand-800"
                                    >
                                        Required REFINERY relationship
                                    </span>
                                </div>

                                <!-- Details Grid -->
                                <div class="grid grid-cols-2 gap-3 text-sm mb-3">
                                    <div>
                                        <span class="text-gray-500 text-xs">Date</span>
                                        <p class="font-medium text-gray-900">{{ formatDate(relationship.date, 'short') }}</p>
                                    </div>
                                    <div>
                                        <span class="text-gray-500 text-xs">Items Transferred</span>
                                        <p class="font-medium text-gray-900">{{ relationship.transfer_count }}</p>
                                    </div>
                                </div>

                                <!-- Balance -->
                                <div class="mb-3">
                                    <span class="text-gray-500 text-xs">Balance</span>
                                    <div v-if="relationship.balance !== null">
                                        <p :class="formatBalance(relationship.balance).color" class="font-semibold">
                                            {{ formatBalance(relationship.balance).text }}
                                        </p>
                                    </div>
                                    <p v-else class="text-gray-500">—</p>
                                </div>

                                <!-- Status/Actions -->
                                <div>
                                    <span class="text-gray-500 text-xs">Status</span>
                                    <div class="mt-1">
                                        <!-- Approved status -->
                                        <span
                                            v-if="relationship.status === 'approved'"
                                            :class="getTrustStatusBadgeClass(relationship.status)"
                                            class="inline-flex rounded-full px-3 py-1 text-xs font-semibold"
                                        >
                                            Approved
                                        </span>

                                        <!-- Pending - awaiting other party -->
                                        <span
                                            v-else-if="relationship.status === 'pending' && !relationship.awaiting_approval"
                                            :class="getTrustStatusBadgeClass(relationship.status)"
                                            class="inline-flex rounded-full px-3 py-1 text-xs font-semibold"
                                        >
                                            Pending
                                        </span>

                                        <!-- Pending - awaiting current user's approval -->
                                        <div v-else-if="relationship.status === 'pending' && relationship.awaiting_approval" class="flex flex-col gap-2">
                                            <button
                                                v-if="can.manageTrustRelationshipLifecycle"
                                                @click.stop="openApprovalModal(relationship)"
                                                class="inline-flex items-center justify-center rounded-md bg-green-600 px-4 py-2 text-sm font-semibold text-white shadow-sm hover:bg-green-700 min-h-[44px]"
                                            >
                                                Approve
                                            </button>
                                            <button
                                                v-if="can.manageTrustRelationshipLifecycle"
                                                @click.stop="rejectTrustRequest(relationship.id)"
                                                class="inline-flex items-center justify-center rounded-md bg-red-600 px-4 py-2 text-sm font-semibold text-white shadow-sm hover:bg-red-700 min-h-[44px]"
                                            >
                                                Reject
                                            </button>
                                            <span
                                                v-if="!can.manageTrustRelationshipLifecycle"
                                                :class="getTrustStatusBadgeClass(relationship.status)"
                                                class="inline-flex rounded-full px-3 py-1 text-xs font-semibold"
                                            >
                                                Pending Approval
                                            </span>
                                        </div>

                                        <!-- Other statuses -->
                                        <span
                                            v-else
                                            :class="getTrustStatusBadgeClass(relationship.status)"
                                            class="inline-flex rounded-full px-3 py-1 text-xs font-semibold capitalize"
                                        >
                                            {{ relationship.status }}
                                        </span>
                                    </div>
                                </div>
                            </div>
                        </div>
                    </div>
                </div>
            </div>
        </div>

        <!-- Create Invitation Link Modal -->
        <div v-if="showCreateLinkModal" class="fixed inset-0 z-50 overflow-y-auto">
            <div class="flex min-h-screen items-center justify-center p-4">
                <div class="fixed inset-0 bg-gray-500 bg-opacity-75" @click="showCreateLinkModal = false"></div>
                <div class="relative bg-surface rounded-lg shadow-xl max-w-md w-full p-6">
                    <h3 class="text-lg font-medium text-gray-900 mb-4">Create Invitation Link</h3>
                    <form @submit.prevent="createInvitationLink">
                        <div class="space-y-4">
                            <div>
                                <InputLabel for="expires_in_days" value="Expires In (days)" />
                                <input
                                    id="expires_in_days"
                                    type="number"
                                    v-model="invitationLinkForm.expires_in_days"
                                    min="1"
                                    max="90"
                                    class="mt-1 block w-full rounded-md border-gray-500 shadow-sm focus:border-brand-500 focus:ring-brand-500"
                                />
                                <InputError :message="invitationLinkForm.errors.expires_in_days" class="mt-2" />
                            </div>
                            <div>
                                <InputLabel for="max_uses" value="Maximum Uses (0 for unlimited)" />
                                <input
                                    id="max_uses"
                                    type="number"
                                    v-model="invitationLinkForm.max_uses"
                                    min="0"
                                    class="mt-1 block w-full rounded-md border-gray-500 shadow-sm focus:border-brand-500 focus:ring-brand-500"
                                />
                                <InputError :message="invitationLinkForm.errors.max_uses" class="mt-2" />
                                <p class="mt-1 text-xs text-gray-500">Set to 0 for unlimited uses, or 1 for single-use.</p>
                            </div>
                        </div>
                        <div class="mt-6 flex justify-end gap-3">
                            <SecondaryButton @click="showCreateLinkModal = false">Cancel</SecondaryButton>
                            <PrimaryButton :disabled="invitationLinkForm.processing">Create Link</PrimaryButton>
                        </div>
                    </form>
                </div>
            </div>
        </div>

        <!-- Generated Link Modal -->
        <div v-if="showGeneratedLinkModal" class="fixed inset-0 z-50 overflow-y-auto">
            <div class="flex min-h-screen items-center justify-center p-4">
                <div class="fixed inset-0 bg-gray-500 bg-opacity-75" @click="showGeneratedLinkModal = false"></div>
                <div class="relative bg-surface rounded-lg shadow-xl max-w-3xl w-full p-6">
                    <div class="flex items-center justify-between mb-4">
                        <h3 class="text-lg font-medium text-gray-900">Trust Invitation Link</h3>
                        <button aria-label="Close" @click="showGeneratedLinkModal = false" class="text-gray-500 hover:text-gray-700">
                            <svg class="h-6 w-6" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M6 18L18 6M6 6l12 12" />
                            </svg>
                        </button>
                    </div>

                    <p class="text-sm text-gray-600 mb-4">
                        Share this link or QR code with another location to invite them to establish a trust relationship with you.
                    </p>

                    <div class="grid grid-cols-1 md:grid-cols-2 gap-6">
                        <!-- Left column: Link -->
                        <div class="bg-gray-50 rounded-lg p-4 border border-gray-200">
                            <label class="block text-xs font-medium text-gray-700 mb-2">Invitation Link</label>
                            <div class="space-y-3">
                                <div class="flex items-center gap-2">
                                    <input
                                        type="text"
                                        :value="generatedLinkUrl"
                                        readonly
                                        class="flex-1 text-sm bg-surface border border-gray-500 rounded-md px-3 py-2 focus:outline-none focus-visible:ring-2 focus-visible:ring-brand-500"
                                    />
                                </div>
                                <button
                                    @click="copyGeneratedLink"
                                    class="w-full inline-flex items-center justify-center gap-2 rounded-md bg-brand-600 px-4 py-2 text-sm font-semibold text-white shadow-sm hover:bg-brand-700"
                                >
                                    <svg class="h-4 w-4" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M8 16H6a2 2 0 01-2-2V6a2 2 0 012-2h8a2 2 0 012 2v2m-6 12h8a2 2 0 002-2v-8a2 2 0 00-2-2h-8a2 2 0 00-2 2v8a2 2 0 002 2z" />
                                    </svg>
                                    {{ generatedLinkCopied ? 'Copied!' : 'Copy Link' }}
                                </button>
                            </div>
                        </div>

                        <!-- Right column: QR Code -->
                        <div class="bg-gray-50 rounded-lg p-4 border border-gray-200">
                            <label class="block text-xs font-medium text-gray-700 mb-2">QR Code</label>
                            <div class="space-y-3">
                                <div class="theme-static-light flex justify-center bg-surface p-4 rounded-lg border border-gray-200">
                                    <QrcodeVue
                                        :value="generatedLinkUrl"
                                        :size="200"
                                        level="H"
                                        render-as="canvas"
                                        class="qr-code-canvas"
                                    />
                                </div>
                                <button
                                    @click="copyQRCode"
                                    class="w-full inline-flex items-center justify-center gap-2 rounded-md bg-brand-600 px-4 py-2 text-sm font-semibold text-white shadow-sm hover:bg-brand-700"
                                >
                                    <svg class="h-4 w-4" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M4 16l4.586-4.586a2 2 0 012.828 0L16 16m-2-2l1.586-1.586a2 2 0 012.828 0L20 14m-6-6h.01M6 20h12a2 2 0 002-2V6a2 2 0 00-2-2H6a2 2 0 00-2 2v12a2 2 0 002 2z" />
                                    </svg>
                                    {{ qrCodeCopied ? 'Copied!' : 'Copy QR Code' }}
                                </button>
                            </div>
                        </div>
                    </div>

                    <div class="mt-6 flex justify-end">
                        <PrimaryButton @click="showGeneratedLinkModal = false">Done</PrimaryButton>
                    </div>
                </div>
            </div>
        </div>

        <!-- Approval Settings Modal -->
        <div v-if="showApprovalModal" class="fixed inset-0 z-50 overflow-y-auto">
            <div class="flex min-h-screen items-center justify-center p-4">
                <div class="fixed inset-0 bg-gray-500 bg-opacity-75" @click="showApprovalModal = false"></div>
                <div class="relative bg-surface rounded-lg shadow-xl max-w-md w-full p-6">
                    <h3 class="text-lg font-medium text-gray-900 mb-4">Configure Trust Relationship Settings</h3>
                    <p class="text-sm text-gray-500 mb-6">
                        Configure how your location will handle transfers with {{ approvalPartnerName }}.
                    </p>

                    <form @submit.prevent="submitApproval" class="space-y-6">
                        <!-- Charge Setting -->
                        <div>
                            <InputLabel value="Charge Setting" class="text-sm font-medium text-gray-700" />
                            <p class="text-xs text-gray-500 mb-2">
                                When you send items to {{ approvalPartnerName }}, how should charges be handled?
                            </p>
                            <div class="space-y-2">
                                <label class="flex items-center">
                                    <input
                                        type="radio"
                                        v-model="approvalForm.charge_setting"
                                        value="always"
                                        class="mr-2 text-link focus:ring-brand-500"
                                    />
                                    <span class="text-sm text-gray-700">Always charge</span>
                                </label>
                                <label class="flex items-center">
                                    <input
                                        type="radio"
                                        v-model="approvalForm.charge_setting"
                                        value="ask"
                                        class="mr-2 text-link focus:ring-brand-500"
                                    />
                                    <span class="text-sm text-gray-700">Ask each time</span>
                                </label>
                                <label class="flex items-center">
                                    <input
                                        type="radio"
                                        v-model="approvalForm.charge_setting"
                                        value="never"
                                        class="mr-2 text-link focus:ring-brand-500"
                                    />
                                    <span class="text-sm text-gray-700">Never charge</span>
                                </label>
                            </div>
                            <InputError :message="approvalForm.errors.charge_setting" class="mt-2" />
                        </div>

                        <!-- Allow Inventory Browsing Setting -->
                        <div>
                            <label class="flex items-start">
                                <input
                                    type="checkbox"
                                    v-model="approvalForm.allow_inventory_browsing"
                                    class="mt-1 mr-3 rounded text-link focus:ring-brand-500"
                                />
                                <div>
                                    <span class="text-sm font-medium text-gray-700">Allow Inventory Browsing</span>
                                    <p class="text-xs text-gray-500">
                                        Allow {{ approvalPartnerName }} to browse your inventory in read-only mode. They will be able to view your items but cannot modify them.
                                    </p>
                                </div>
                            </label>
                            <InputError :message="approvalForm.errors.allow_inventory_browsing" class="mt-2" />
                        </div>

                        <div class="flex justify-end gap-3 pt-4 border-t">
                            <SecondaryButton @click="showApprovalModal = false">Cancel</SecondaryButton>
                            <PrimaryButton :disabled="approvalForm.processing">
                                Approve Trust Relationship
                            </PrimaryButton>
                        </div>
                    </form>
                </div>
            </div>
        </div>
    </AuthenticatedLayout>
</template>
