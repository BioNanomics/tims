<script setup lang="ts">
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import { Head, Link, router, useForm } from '@inertiajs/vue3';
import { ref, computed } from 'vue';
import PrimaryButton from '@/Components/PrimaryButton.vue';
import InputLabel from '@/Components/InputLabel.vue';
import InputError from '@/Components/InputError.vue';
import { formatPhoneForDisplay, formatPhoneForTel } from '@/Utils/phoneUtils';
import { formatCurrency } from '@/Utils/currencyUtils';
import { getTrustStatusBadgeClass } from '@/Utils/statusColors';
import { formatDate } from '@/Utils/dateUtils';

interface Location {
    id: number;
    name: string;
    description: string | null;
}

interface PartnerLocation {
    id: number;
    name: string;
    description: string | null;
    contact_email: string | null;
    contact_phone: string | null;
}

interface PartnerContact {
    id: number;
    name: string;
    role: string | null;
    email: string | null;
    phone: string | null;
    notes: string | null;
}

interface User {
    id: number;
    name: string;
    email: string;
}

interface TransactionParty {
    id: number;
    name: string;
}

interface TrustRelationshipTransaction {
    id: number;
    amount: string;
    type: 'credit' | 'debit' | 'transfer_charge' | 'audit';
    description: string;
    /** Balance after this transaction, from the viewing location's side. */
    balance_after: string;
    created_at: string;
    performed_by: TransactionParty | null;
    performed_by_location: TransactionParty | null;
    transfer: { id: number } | null;
}

interface TrustRelationship {
    id: number;
    requester_location_id: number;
    requested_location_id: number;
    status: 'pending' | 'approved' | 'rejected' | 'revoked';
    requested_at: string;
    responded_at: string | null;
    revoked_at: string | null;
    balance: string;
    requester_charge_setting: 'always' | 'ask' | 'never';
    requested_charge_setting: 'always' | 'ask' | 'never';
    emergency_override?: boolean;
    notes?: string | null;
}

interface BalanceAdjustmentRequest {
    id: number;
    amount: string;
    type: 'credit' | 'debit';
    description: string;
    status: 'pending' | 'approved' | 'rejected';
    requested_by_user?: User;
    requested_by_location?: Location;
    responded_by_user?: User;
    created_at: string;
    responded_at?: string | null;
}

interface PaginatedTransactions {
    data: TrustRelationshipTransaction[];
    current_page: number;
    last_page: number;
    per_page: number;
    total: number;
}

const props = defineProps<{
    location: Location;
    trustRelationship: TrustRelationship;
    partnerLocation: PartnerLocation;
    partnerContacts: PartnerContact[];
    balance: number;
    chargeSetting: 'always' | 'ask' | 'never';
    allowInventoryBrowsing: boolean;
    pendingIncomingRequests: BalanceAdjustmentRequest[];
    pendingOutgoingRequests: BalanceAdjustmentRequest[];
    transactions: PaginatedTransactions;
    isRefineryRelationship: boolean;
    can: {
        manageTrustRelationshipLifecycle: boolean;
        revoke: boolean;
        viewTrustRelationshipSettings: boolean;
        manageTrustRelationshipSettings: boolean;
    };
}>();

// Computed property to determine if Partner Location Details section should be visible
const hasPartnerDetails = computed(() => {
    return !!(
        props.partnerLocation.description ||
        props.partnerLocation.contact_email ||
        props.partnerLocation.contact_phone ||
        (props.partnerContacts && props.partnerContacts.length > 0)
    );
});

const showCreditForm = ref(false);
const showDebitForm = ref(false);
const showSettingsForm = ref(false);

const creditForm = useForm({
    amount: '',
    description: '',
});

const debitForm = useForm({
    amount: '',
    description: '',
});

const settingsForm = useForm({
    charge_setting: props.chargeSetting,
    emergency_override: props.trustRelationship.emergency_override || false,
    notes: props.trustRelationship.notes || '',
    allow_inventory_browsing: props.allowInventoryBrowsing,
});

const submitCredit = () => {
    creditForm.post(route('locations.trust-balance-adjustment-requests.request-credit', {
        location: props.location.id,
        trustedLocation: props.partnerLocation.id
    }), {
        onSuccess: () => {
            creditForm.reset();
            showCreditForm.value = false;
        },
    });
};

const submitDebit = () => {
    debitForm.post(route('locations.trust-balance-adjustment-requests.request-debit', {
        location: props.location.id,
        trustedLocation: props.partnerLocation.id
    }), {
        onSuccess: () => {
            debitForm.reset();
            showDebitForm.value = false;
        },
    });
};

const submitSettings = () => {
    settingsForm.patch(route('locations.trust-accounts.update', {
        location: props.location.id,
        trustedLocation: props.partnerLocation.id
    }), {
        onSuccess: () => {
            showSettingsForm.value = false;
        },
    });
};

const approveRequest = (requestId: number) => {
    router.post(route('locations.trust-balance-adjustment-requests.approve', {
        location: props.location.id,
        adjustmentRequest: requestId
    }));
};

const rejectRequest = (requestId: number) => {
    if (confirm('Are you sure you want to reject this balance adjustment request?')) {
        router.post(route('locations.trust-balance-adjustment-requests.reject', {
            location: props.location.id,
            adjustmentRequest: requestId
        }));
    }
};

const revokeTrust = () => {
    if (confirm('Are you sure you want to revoke this trust relationship? This action cannot be undone.')) {
        router.delete(route('locations.trust-relationships.destroy', {
            location: props.location.id,
            trustRelationship: props.trustRelationship.id
        }));
    }
};

const formatBalance = (balance: number) => {
    if (balance > 0) {
        return {
            text: `They owe you ${formatCurrency(balance)}`,
            color: 'text-green-fg',
            icon: '↑'
        };
    } else if (balance < 0) {
        return {
            text: `You owe them ${formatCurrency(Math.abs(balance))}`,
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
        audit: 'Audit Log',
    };
    return types[type as keyof typeof types] || type;
};

const balanceInfo = computed(() => formatBalance(props.balance));
</script>

<template>
    <Head :title="`Trust Relationship - ${partnerLocation.name}`" />

    <AuthenticatedLayout>
        <template #header>
            <div class="flex items-center gap-4">
                <Link aria-label="Back to trust relationships" :href="route('locations.trust-relationships.index', location.id)" class="text-gray-500 hover:text-gray-700">
                    <svg class="h-5 w-5" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M15 19l-7-7 7-7" />
                    </svg>
                </Link>
                <h2 class="text-xl font-semibold leading-tight text-gray-800">
                    Trust Relationship: {{ location.name }} ↔ {{ partnerLocation.name }}
                </h2>
                <span
                    v-if="isRefineryRelationship"
                    class="inline-flex rounded-full bg-brand-100 px-3 py-1 text-xs font-semibold text-brand-800"
                    title="Every location keeps this relationship. Only a global admin can revoke it."
                >
                    Required REFINERY relationship
                </span>
            </div>
        </template>

        <div class="py-12">
            <div class="mx-auto max-w-7xl sm:px-6 lg:px-8">
                <div class="space-y-6">
                    <!-- Header Section with Balance -->
                    <div class="overflow-hidden bg-surface shadow-sm sm:rounded-lg">
                        <div class="p-6">
                            <div class="md:flex md:items-center md:justify-between">
                                <div>
                                    <h3 class="text-lg font-medium text-gray-900">Current Balance</h3>
                                    <p :class="['mt-2 text-2xl font-bold', balanceInfo.color]">
                                        {{ balanceInfo.icon }} {{ balanceInfo.text }}
                                    </p>
                                </div>
                                <!-- Desktop Revoke Button (hidden on mobile) -->
                                <div v-if="can.revoke" class="hidden md:flex gap-3">
                                    <button
                                        @click="revokeTrust"
                                        class="rounded-md bg-red-600 px-4 py-2 text-sm font-semibold text-white shadow-sm hover:bg-red-700"
                                    >
                                        Revoke Trust Relationship
                                    </button>
                                </div>
                            </div>
                            <!-- Mobile Revoke Button (visible only on mobile) -->
                            <div v-if="can.revoke" class="md:hidden mt-4">
                                <button
                                    @click="revokeTrust"
                                    class="w-full rounded-md bg-red-600 px-4 py-2 text-sm font-semibold text-white shadow-sm hover:bg-red-700 min-h-[44px]"
                                >
                                    Revoke Trust Relationship
                                </button>
                            </div>
                        </div>
                    </div>

                    <!-- Partner Location Details Section -->
                    <div v-if="hasPartnerDetails" class="overflow-hidden bg-surface shadow-sm sm:rounded-lg">
                        <div class="p-6">
                            <h3 class="text-lg font-medium text-gray-900 mb-4">Partner Location Details</h3>

                            <dl class="grid grid-cols-1 gap-4 sm:grid-cols-2">
                                <div v-if="partnerLocation.description">
                                    <dt class="text-sm font-medium text-gray-500">Description</dt>
                                    <dd class="mt-1 text-sm text-gray-900">{{ partnerLocation.description }}</dd>
                                </div>
                                <div v-if="partnerLocation.contact_email">
                                    <dt class="text-sm font-medium text-gray-500">Contact Email</dt>
                                    <dd class="mt-1 text-sm">
                                        <a :href="`mailto:${partnerLocation.contact_email}`" class="text-link hover:text-brand-900">{{ partnerLocation.contact_email }}</a>
                                    </dd>
                                </div>
                                <div v-if="partnerLocation.contact_phone">
                                    <dt class="text-sm font-medium text-gray-500">Contact Phone</dt>
                                    <dd class="mt-1 text-sm">
                                        <a :href="`tel:${formatPhoneForTel(partnerLocation.contact_phone)}`" class="text-link hover:text-brand-900">{{ formatPhoneForDisplay(partnerLocation.contact_phone) }}</a>
                                    </dd>
                                </div>
                            </dl>

                            <!-- Location Contacts subsection -->
                            <div v-if="partnerContacts && partnerContacts.length > 0" class="mt-6 pt-6 border-t border-gray-200">
                                <h4 class="text-md font-medium text-gray-900 mb-4">
                                    Location Contacts
                                    <span class="ml-2 text-sm font-normal text-gray-500">({{ partnerContacts.length }} {{ partnerContacts.length === 1 ? 'contact' : 'contacts' }})</span>
                                </h4>

                                <div class="space-y-4">
                                    <div v-for="contact in partnerContacts" :key="contact.id" class="border-l-4 border-brand-500 pl-4 py-2 bg-gray-50 rounded">
                                        <div class="flex items-start justify-between">
                                            <div class="flex-1">
                                                <div class="font-medium text-gray-900">
                                                    {{ contact.name }}
                                                    <span v-if="contact.role" class="ml-2 text-sm font-normal text-gray-500">({{ contact.role }})</span>
                                                </div>
                                                <div v-if="contact.email" class="text-sm text-gray-600 mt-1">
                                                    <a :href="`mailto:${contact.email}`" class="text-link hover:text-brand-900">{{ contact.email }}</a>
                                                </div>
                                                <div v-if="contact.phone" class="text-sm text-gray-600 mt-1">
                                                    <a :href="`tel:${formatPhoneForTel(contact.phone)}`" class="text-link hover:text-brand-900">{{ formatPhoneForDisplay(contact.phone) }}</a>
                                                </div>
                                                <div v-if="contact.notes" class="text-sm text-gray-500 mt-2 italic">
                                                    {{ contact.notes }}
                                                </div>
                                            </div>
                                        </div>
                                    </div>
                                </div>
                            </div>
                        </div>
                    </div>

                    <!-- Trust Relationship Settings Section -->
                    <div v-if="can.viewTrustRelationshipSettings" class="overflow-hidden bg-surface shadow-sm sm:rounded-lg">
                        <div class="border-b border-gray-200 bg-gray-50 px-6 py-4">
                            <h3 class="text-lg font-medium text-gray-900">Trust Relationship Settings</h3>
                        </div>
                        <div class="p-6">
                            <div v-if="!showSettingsForm" class="space-y-4">
                                <dl class="space-y-4">
                                <div>
                                    <dt class="text-sm font-medium text-gray-500">Charge Setting (when you send items)</dt>
                                    <dd class="mt-1 text-sm text-gray-900">{{ formatChargeSetting(chargeSetting) }}</dd>
                                </div>
                                <div v-if="trustRelationship.notes">
                                    <dt class="text-sm font-medium text-gray-500">Notes</dt>
                                    <dd class="mt-1 text-sm text-gray-900">{{ trustRelationship.notes }}</dd>
                                </div>
                                <div>
                                    <dt class="text-sm font-medium text-gray-500">Inventory Browsing</dt>
                                    <dd class="mt-1 text-sm text-gray-900">
                                        {{ allowInventoryBrowsing ? 'Partner can browse your inventory' : 'Partner cannot browse your inventory' }}
                                    </dd>
                                </div>
                                </dl>
                                <div v-if="can.manageTrustRelationshipSettings">
                                    <button
                                        @click="showSettingsForm = true"
                                        class="rounded-md bg-brand-600 px-3 py-2 text-sm font-semibold text-white shadow-sm hover:bg-brand-700 min-h-[44px]"
                                    >
                                        Edit Settings
                                    </button>
                                </div>
                            </div>

                            <!-- Settings Form (only for users with manage permission) -->
                            <form v-else-if="can.manageTrustRelationshipSettings" @submit.prevent="submitSettings" class="space-y-4">
                                <div>
                                    <InputLabel for="charge_setting" value="Charge Setting (when you send items)" />
                                    <select
                                        id="charge_setting"
                                        v-model="settingsForm.charge_setting"
                                        class="mt-1 block w-full rounded-md border-gray-500 shadow-sm focus:border-brand-500 focus:ring-brand-500"
                                    >
                                        <option value="always">Always charge</option>
                                        <option value="ask">Ask each time</option>
                                        <option value="never">Never charge</option>
                                    </select>
                                    <InputError :message="settingsForm.errors.charge_setting" class="mt-2" />
                                </div>

                                <div>
                                    <InputLabel for="notes" value="Notes" />
                                    <textarea
                                        id="notes"
                                        v-model="settingsForm.notes"
                                        rows="3"
                                        class="mt-1 block w-full rounded-md border-gray-500 shadow-sm focus:border-brand-500 focus:ring-brand-500"
                                        placeholder="Optional notes about this trust relationship"
                                    ></textarea>
                                    <InputError :message="settingsForm.errors.notes" class="mt-2" />
                                </div>

                                <div class="flex items-center gap-3">
                                    <input
                                        id="allow_inventory_browsing"
                                        v-model="settingsForm.allow_inventory_browsing"
                                        type="checkbox"
                                        class="h-4 w-4 rounded text-brand-600 focus:ring-brand-500"
                                    />
                                    <div>
                                        <InputLabel for="allow_inventory_browsing" value="Allow Inventory Browsing" />
                                        <p class="text-sm text-gray-500">
                                            Allow {{ partnerLocation.name }} to browse your inventory (read-only access)
                                        </p>
                                    </div>
                                </div>

                                <div class="flex flex-col sm:flex-row gap-3">
                                    <PrimaryButton :disabled="settingsForm.processing" class="min-h-[44px]">
                                        Save Settings
                                    </PrimaryButton>
                                    <button
                                        type="button"
                                        @click="showSettingsForm = false; settingsForm.reset()"
                                        class="rounded-md bg-gray-300 px-4 py-2 text-sm font-semibold text-gray-700 shadow-sm hover:bg-gray-400 min-h-[44px]"
                                    >
                                        Cancel
                                    </button>
                                </div>
                            </form>
                        </div>
                    </div>

                    <!-- Balance Adjustment Section -->
                    <div v-if="can.manageTrustRelationshipSettings" class="overflow-hidden bg-surface shadow-sm sm:rounded-lg">
                        <div class="border-b border-gray-200 bg-gray-50 px-6 py-4">
                            <h3 class="text-lg font-medium text-gray-900">Balance Adjustments</h3>
                            <p class="mt-1 text-sm text-gray-600">
                                Request balance adjustments that require approval from {{ partnerLocation.name }}
                            </p>
                        </div>
                        <div class="p-6 space-y-6">
                            <!-- Credit Form -->
                            <div class="border-b border-gray-200 pb-6">
                                <div class="md:flex md:items-center md:justify-between">
                                    <div>
                                        <h4 class="text-base font-medium text-gray-900">Request Credit Adjustment</h4>
                                        <p class="mt-1 text-sm text-gray-600">
                                            Increase your balance (they owe you more). Requires approval from {{ partnerLocation.name }}.
                                        </p>
                                    </div>
                                    <!-- Desktop Show Form Button (hidden on mobile) -->
                                    <button
                                        v-if="!showCreditForm"
                                        @click="showCreditForm = true"
                                        class="hidden md:inline-flex rounded-md bg-green-600 px-3 py-2 text-sm font-semibold text-white shadow-sm hover:bg-green-700"
                                    >
                                        Show Form
                                    </button>
                                </div>
                                <!-- Mobile Show Form Button (visible only on mobile) -->
                                <button
                                    v-if="!showCreditForm"
                                    @click="showCreditForm = true"
                                    class="md:hidden mt-3 w-full rounded-md bg-green-600 px-3 py-2 text-sm font-semibold text-white shadow-sm hover:bg-green-700 min-h-[44px]"
                                >
                                    Show Form
                                </button>

                                <form v-if="showCreditForm" @submit.prevent="submitCredit" class="mt-4 space-y-4">
                                    <div>
                                        <InputLabel for="credit_amount" value="Amount ($)" />
                                        <input
                                            id="credit_amount"
                                            v-model="creditForm.amount"
                                            type="number"
                                            step="0.01"
                                            min="0.01"
                                            class="mt-1 block w-full rounded-md border-gray-500 shadow-sm focus:border-brand-500 focus:ring-brand-500"
                                            required
                                        />
                                        <InputError :message="creditForm.errors.amount" class="mt-2" />
                                    </div>

                                    <div>
                                        <InputLabel for="credit_description" value="Description" />
                                        <textarea
                                            id="credit_description"
                                            v-model="creditForm.description"
                                            rows="3"
                                            class="mt-1 block w-full rounded-md border-gray-500 shadow-sm focus:border-brand-500 focus:ring-brand-500"
                                            placeholder="Explain why you're requesting this credit adjustment"
                                            required
                                        ></textarea>
                                        <InputError :message="creditForm.errors.description" class="mt-2" />
                                    </div>

                                    <div class="flex flex-col sm:flex-row gap-3">
                                        <PrimaryButton :disabled="creditForm.processing" class="min-h-[44px]">
                                            Request Credit
                                        </PrimaryButton>
                                        <button
                                            type="button"
                                            @click="showCreditForm = false; creditForm.reset()"
                                            class="rounded-md bg-gray-300 px-4 py-2 text-sm font-semibold text-gray-700 shadow-sm hover:bg-gray-400 min-h-[44px]"
                                        >
                                            Cancel
                                        </button>
                                    </div>
                                </form>
                            </div>

                            <!-- Debit Form -->
                            <div>
                                <div class="md:flex md:items-center md:justify-between">
                                    <div>
                                        <h4 class="text-base font-medium text-gray-900">Request Debit Adjustment</h4>
                                        <p class="mt-1 text-sm text-gray-600">
                                            Decrease your balance (reduce what they owe you). Requires approval from {{ partnerLocation.name }}.
                                        </p>
                                    </div>
                                    <!-- Desktop Show Form Button (hidden on mobile) -->
                                    <button
                                        v-if="!showDebitForm"
                                        @click="showDebitForm = true"
                                        class="hidden md:inline-flex rounded-md bg-red-600 px-3 py-2 text-sm font-semibold text-white shadow-sm hover:bg-red-700"
                                    >
                                        Show Form
                                    </button>
                                </div>
                                <!-- Mobile Show Form Button (visible only on mobile) -->
                                <button
                                    v-if="!showDebitForm"
                                    @click="showDebitForm = true"
                                    class="md:hidden mt-3 w-full rounded-md bg-red-600 px-3 py-2 text-sm font-semibold text-white shadow-sm hover:bg-red-700 min-h-[44px]"
                                >
                                    Show Form
                                </button>

                                <form v-if="showDebitForm" @submit.prevent="submitDebit" class="mt-4 space-y-4">
                                    <div>
                                        <InputLabel for="debit_amount" value="Amount ($)" />
                                        <input
                                            id="debit_amount"
                                            v-model="debitForm.amount"
                                            type="number"
                                            step="0.01"
                                            min="0.01"
                                            class="mt-1 block w-full rounded-md border-gray-500 shadow-sm focus:border-brand-500 focus:ring-brand-500"
                                            required
                                        />
                                        <InputError :message="debitForm.errors.amount" class="mt-2" />
                                    </div>

                                    <div>
                                        <InputLabel for="debit_description" value="Description" />
                                        <textarea
                                            id="debit_description"
                                            v-model="debitForm.description"
                                            rows="3"
                                            class="mt-1 block w-full rounded-md border-gray-500 shadow-sm focus:border-brand-500 focus:ring-brand-500"
                                            placeholder="Explain why you're requesting this debit adjustment"
                                            required
                                        ></textarea>
                                        <InputError :message="debitForm.errors.description" class="mt-2" />
                                    </div>

                                    <div class="flex flex-col sm:flex-row gap-3">
                                        <PrimaryButton :disabled="debitForm.processing" class="min-h-[44px]">
                                            Request Debit
                                        </PrimaryButton>
                                        <button
                                            type="button"
                                            @click="showDebitForm = false; debitForm.reset()"
                                            class="rounded-md bg-gray-300 px-4 py-2 text-sm font-semibold text-gray-700 shadow-sm hover:bg-gray-400 min-h-[44px]"
                                        >
                                            Cancel
                                        </button>
                                    </div>
                                </form>
                            </div>
                        </div>
                    </div>

                    <!-- Pending Requests Section -->
                    <div v-if="can.manageTrustRelationshipSettings && (pendingIncomingRequests.length > 0 || pendingOutgoingRequests.length > 0)" class="overflow-hidden bg-surface shadow-sm sm:rounded-lg">
                        <div class="border-b border-gray-200 bg-gray-50 px-6 py-4">
                            <h3 class="text-lg font-medium text-gray-900">Pending Balance Adjustment Requests</h3>
                        </div>
                        <div class="p-6 space-y-6">
                            <!-- Incoming Requests (Awaiting Your Approval) -->
                            <div v-if="pendingIncomingRequests.length > 0">
                                <h4 class="text-base font-medium text-gray-900 mb-4">Pending Incoming Requests</h4>
                                <div class="space-y-4">
                                    <div
                                        v-for="request in pendingIncomingRequests"
                                        :key="request.id"
                                        class="border border-gray-200 rounded-lg p-4"
                                    >
                                        <div class="md:flex md:items-start md:justify-between">
                                            <div class="flex-1">
                                                <div class="flex items-center gap-2">
                                                    <span :class="['px-2 py-1 text-xs font-semibold rounded-full', request.type === 'credit' ? 'bg-green-100 text-green-800' : 'bg-red-100 text-red-800']">
                                                        {{ request.type.toUpperCase() }}
                                                    </span>
                                                    <span class="text-lg font-semibold text-gray-900">{{ formatCurrency(Number(request.amount)) }}</span>
                                                </div>
                                                <p class="mt-2 text-sm text-gray-600">{{ request.description }}</p>
                                                <p class="mt-1 text-xs text-gray-500">
                                                    Requested by {{ request.requested_by_user?.name }} on {{ formatDate(request.created_at, 'short') }}
                                                </p>
                                            </div>
                                            <!-- Desktop buttons -->
                                            <div class="hidden md:flex gap-2 ml-4">
                                                <button
                                                    @click="approveRequest(request.id)"
                                                    class="rounded-md bg-green-600 px-3 py-2 text-sm font-semibold text-white shadow-sm hover:bg-green-700"
                                                >
                                                    Approve
                                                </button>
                                                <button
                                                    @click="rejectRequest(request.id)"
                                                    class="rounded-md bg-red-600 px-3 py-2 text-sm font-semibold text-white shadow-sm hover:bg-red-700"
                                                >
                                                    Reject
                                                </button>
                                            </div>
                                        </div>
                                        <!-- Mobile buttons -->
                                        <div class="md:hidden mt-4 flex flex-col gap-2">
                                            <button
                                                @click="approveRequest(request.id)"
                                                class="w-full rounded-md bg-green-600 px-3 py-2 text-sm font-semibold text-white shadow-sm hover:bg-green-700 min-h-[44px]"
                                            >
                                                Approve
                                            </button>
                                            <button
                                                @click="rejectRequest(request.id)"
                                                class="w-full rounded-md bg-red-600 px-3 py-2 text-sm font-semibold text-white shadow-sm hover:bg-red-700 min-h-[44px]"
                                            >
                                                Reject
                                            </button>
                                        </div>
                                    </div>
                                </div>
                            </div>

                            <!-- Outgoing Requests (Your Requests) -->
                            <div v-if="pendingOutgoingRequests.length > 0" :class="{ 'border-t border-gray-200 pt-6': pendingIncomingRequests.length > 0 }">
                                <h4 class="text-base font-medium text-gray-900 mb-4">Pending Outgoing Requests</h4>
                                <div class="space-y-4">
                                    <div
                                        v-for="request in pendingOutgoingRequests"
                                        :key="request.id"
                                        class="border border-gray-200 rounded-lg p-4 bg-gray-50"
                                    >
                                        <div class="flex items-start justify-between">
                                            <div class="flex-1">
                                                <div class="flex items-center gap-2">
                                                    <span :class="['px-2 py-1 text-xs font-semibold rounded-full', request.type === 'credit' ? 'bg-green-100 text-green-800' : 'bg-red-100 text-red-800']">
                                                        {{ request.type.toUpperCase() }}
                                                    </span>
                                                    <span class="text-lg font-semibold text-gray-900">{{ formatCurrency(Number(request.amount)) }}</span>
                                                    <span class="px-2 py-1 text-xs font-semibold rounded-full bg-yellow-100 text-yellow-800">
                                                        PENDING
                                                    </span>
                                                </div>
                                                <p class="mt-2 text-sm text-gray-600">{{ request.description }}</p>
                                                <p class="mt-1 text-xs text-gray-500">
                                                    Requested on {{ formatDate(request.created_at, 'short') }}
                                                </p>
                                            </div>
                                        </div>
                                    </div>
                                </div>
                            </div>
                        </div>
                    </div>

                    <!-- Transaction History Section -->
                    <div class="overflow-hidden bg-surface shadow-sm sm:rounded-lg">
                        <div class="border-b border-gray-200 bg-gray-50 px-6 py-4 flex items-center justify-between">
                            <h3 class="text-lg font-medium text-gray-900">Transaction History</h3>
                            <a
                                :href="route('locations.trust-relationships.export-csv', { location: props.location.id, trustRelationship: props.trustRelationship.id })"
                                class="inline-flex items-center gap-1.5 rounded-md bg-brand-600 px-3 py-2 text-sm font-semibold text-white shadow-sm hover:bg-brand-700"
                            >
                                <svg class="h-4 w-4" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M4 16v1a3 3 0 003 3h10a3 3 0 003-3v-1m-4-4l-4 4m0 0l-4-4m4 4V4" />
                                </svg>
                                Export CSV
                            </a>
                        </div>

                        <!-- Desktop Table View (hidden on mobile) -->
                        <div class="hidden md:block overflow-x-auto">
                            <table v-if="transactions.data.length > 0" class="min-w-full divide-y divide-gray-200">
                                <thead class="bg-gray-50">
                                    <tr>
                                        <th scope="col" class="px-6 py-3 text-left text-xs font-medium uppercase tracking-wider text-gray-500">
                                            Date
                                        </th>
                                        <th scope="col" class="px-6 py-3 text-left text-xs font-medium uppercase tracking-wider text-gray-500">
                                            Type
                                        </th>
                                        <th scope="col" class="px-6 py-3 text-left text-xs font-medium uppercase tracking-wider text-gray-500">
                                            Amount
                                        </th>
                                        <th scope="col" class="px-6 py-3 text-left text-xs font-medium uppercase tracking-wider text-gray-500">
                                            Description
                                        </th>
                                        <th scope="col" class="px-6 py-3 text-left text-xs font-medium uppercase tracking-wider text-gray-500">
                                            Balance After
                                        </th>
                                        <th scope="col" class="px-6 py-3 text-left text-xs font-medium uppercase tracking-wider text-gray-500">
                                            Performed By
                                        </th>
                                    </tr>
                                </thead>
                                <tbody class="divide-y divide-gray-200 bg-surface">
                                    <tr
                                        v-for="transaction in transactions.data"
                                        :key="transaction.id"
                                        :class="[
                                            transaction.type === 'transfer_charge' && transaction.transfer ? 'cursor-pointer hover:bg-gray-50 transition-colors' : ''
                                        ]"
                                        @click="transaction.type === 'transfer_charge' && transaction.transfer ? router.visit(route('locations.transfers.show', [location.id, transaction.transfer.id])) : null"
                                    >
                                        <td class="whitespace-nowrap px-6 py-4 text-sm text-gray-500">
                                            {{ formatDate(transaction.created_at, 'short') }}
                                        </td>
                                        <td class="whitespace-nowrap px-6 py-4 text-sm">
                                            <span :class="[
                                                'px-2 py-1 text-xs font-semibold rounded-full',
                                                transaction.type === 'credit' ? 'bg-green-100 text-green-800' :
                                                transaction.type === 'debit' ? 'bg-red-100 text-red-800' :
                                                transaction.type === 'audit' ? 'bg-gray-100 text-gray-800' :
                                                'bg-blue-100 text-blue-800'
                                            ]">
                                                {{ formatTransactionType(transaction.type) }}
                                            </span>
                                        </td>
                                        <td class="whitespace-nowrap px-6 py-4 text-sm font-medium text-gray-900">
                                            <span v-if="transaction.type !== 'audit'">{{ formatCurrency(Number(transaction.amount)) }}</span>
                                            <span v-else class="text-gray-500">—</span>
                                        </td>
                                        <td class="px-6 py-4 text-sm text-gray-500">
                                            <div class="flex items-center gap-2">
                                                <span>{{ transaction.description }}</span>
                                                <svg v-if="transaction.type === 'transfer_charge' && transaction.transfer" class="h-4 w-4 text-gray-500 flex-shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 5l7 7-7 7" />
                                                </svg>
                                            </div>
                                        </td>
                                        <td class="whitespace-nowrap px-6 py-4 text-sm text-gray-900">
                                            <span v-if="transaction.type !== 'audit'">{{ formatCurrency(Number(transaction.balance_after)) }}</span>
                                            <span v-else class="text-gray-500">—</span>
                                        </td>
                                        <td class="whitespace-nowrap px-6 py-4 text-sm text-gray-500">
                                            <div>{{ transaction.performed_by?.name || 'System' }}</div>
                                            <div v-if="transaction.performed_by_location" class="text-xs text-gray-500">
                                                {{ transaction.performed_by_location.name }}
                                            </div>
                                        </td>
                                    </tr>
                                </tbody>
                            </table>
                            <div v-else class="p-6 text-center text-gray-500">
                                No transactions yet
                            </div>
                        </div>

                        <!-- Mobile Card View (visible only on mobile) -->
                        <div class="md:hidden">
                            <div v-if="transactions.data.length === 0" class="p-6 text-center text-gray-500">
                                No transactions yet
                            </div>
                            <div v-else class="divide-y divide-gray-200">
                                <div
                                    v-for="transaction in transactions.data"
                                    :key="transaction.id"
                                    :class="[
                                        'p-4 min-h-[44px]',
                                        transaction.type === 'transfer_charge' && transaction.transfer ? 'cursor-pointer active:bg-gray-50 transition-colors' : ''
                                    ]"
                                    @click="transaction.type === 'transfer_charge' && transaction.transfer ? router.visit(route('locations.transfers.show', [location.id, transaction.transfer.id])) : null"
                                >
                                    <!-- Date and Type -->
                                    <div class="flex items-center justify-between mb-3">
                                        <span class="text-sm text-gray-500">
                                            {{ formatDate(transaction.created_at, 'short') }}
                                        </span>
                                        <span :class="[
                                            'px-2 py-1 text-xs font-semibold rounded-full',
                                            transaction.type === 'credit' ? 'bg-green-100 text-green-800' :
                                            transaction.type === 'debit' ? 'bg-red-100 text-red-800' :
                                            transaction.type === 'audit' ? 'bg-gray-100 text-gray-800' :
                                            'bg-blue-100 text-blue-800'
                                        ]">
                                            {{ formatTransactionType(transaction.type) }}
                                        </span>
                                    </div>

                                    <!-- Amount -->
                                    <div class="mb-3">
                                        <span class="text-gray-500 text-xs">Amount</span>
                                        <p v-if="transaction.type !== 'audit'" class="text-lg font-semibold text-gray-900">
                                            {{ formatCurrency(Number(transaction.amount)) }}
                                        </p>
                                        <p v-else class="text-lg font-semibold text-gray-500">—</p>
                                    </div>

                                    <!-- Description -->
                                    <div class="mb-3">
                                        <span class="text-gray-500 text-xs">Description</span>
                                        <div class="flex items-center gap-2">
                                            <p class="text-sm text-gray-900">{{ transaction.description }}</p>
                                            <svg v-if="transaction.type === 'transfer_charge' && transaction.transfer" class="h-4 w-4 text-gray-500 flex-shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 5l7 7-7 7" />
                                            </svg>
                                        </div>
                                    </div>

                                    <!-- Balance After -->
                                    <div class="mb-3">
                                        <span class="text-gray-500 text-xs">Balance After</span>
                                        <p v-if="transaction.type !== 'audit'" class="text-sm font-medium text-gray-900">
                                            {{ formatCurrency(Number(transaction.balance_after)) }}
                                        </p>
                                        <p v-else class="text-sm font-medium text-gray-500">—</p>
                                    </div>

                                    <!-- Performed By -->
                                    <div>
                                        <span class="text-gray-500 text-xs">Performed By</span>
                                        <p class="text-sm text-gray-900">{{ transaction.performed_by?.name || 'System' }}</p>
                                        <p v-if="transaction.performed_by_location" class="text-xs text-gray-500">
                                            {{ transaction.performed_by_location.name }}
                                        </p>
                                    </div>
                                </div>
                            </div>
                        </div>

                        <!-- Pagination -->
                        <div v-if="transactions.last_page > 1" class="border-t border-gray-200 bg-gray-50 px-6 py-4">
                            <div class="flex flex-col sm:flex-row items-center justify-between gap-3">
                                <div class="text-sm text-gray-700">
                                    Showing page {{ transactions.current_page }} of {{ transactions.last_page }}
                                </div>
                                <div class="flex gap-2 w-full sm:w-auto">
                                    <Link
                                        v-if="transactions.current_page > 1"
                                        :href="route('locations.trust-relationships.show', {
                                            location: location.id,
                                            trustRelationship: trustRelationship.id,
                                            page: transactions.current_page - 1
                                        })"
                                        class="flex-1 sm:flex-none rounded-md bg-surface px-3 py-2 text-sm font-semibold text-gray-900 shadow-sm ring-1 ring-inset ring-gray-300 hover:bg-gray-50 min-h-[44px] flex items-center justify-center"
                                    >
                                        Previous
                                    </Link>
                                    <Link
                                        v-if="transactions.current_page < transactions.last_page"
                                        :href="route('locations.trust-relationships.show', {
                                            location: location.id,
                                            trustRelationship: trustRelationship.id,
                                            page: transactions.current_page + 1
                                        })"
                                        class="flex-1 sm:flex-none rounded-md bg-surface px-3 py-2 text-sm font-semibold text-gray-900 shadow-sm ring-1 ring-inset ring-gray-300 hover:bg-gray-50 min-h-[44px] flex items-center justify-center"
                                    >
                                        Next
                                    </Link>
                                </div>
                            </div>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    </AuthenticatedLayout>
</template>




