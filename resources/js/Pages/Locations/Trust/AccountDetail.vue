<script setup lang="ts">
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import { Head, Link, router, useForm } from '@inertiajs/vue3';
import { ref } from 'vue';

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

interface TrustAccountTransaction {
    id: number;
    amount: string;
    type: 'credit' | 'debit';
    description: string | null;
    created_at: string;
    performed_by: User;
}

interface TrustAccount {
    id: number;
    location_id: number;
    trusted_location_id: number;
    balance: string;
    emergency_override: boolean;
    notes: string | null;
    trusted_location: Location;
}

interface PaginatedTransactions {
    data: TrustAccountTransaction[];
    current_page: number;
    last_page: number;
    per_page: number;
    total: number;
}

const props = defineProps<{
    location: Location;
    trustAccount: TrustAccount;
    transactions: PaginatedTransactions;
}>();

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
    emergency_override: props.trustAccount.emergency_override,
    notes: props.trustAccount.notes || '',
});

const submitCredit = () => {
    creditForm.post(route('locations.trust-accounts.credit', {
        location: props.location.id,
        trustedLocation: props.trustAccount.trusted_location_id
    }), {
        onSuccess: () => {
            creditForm.reset();
            showCreditForm.value = false;
        }
    });
};

const submitDebit = () => {
    debitForm.post(route('locations.trust-accounts.debit', {
        location: props.location.id,
        trustedLocation: props.trustAccount.trusted_location_id
    }), {
        onSuccess: () => {
            debitForm.reset();
            showDebitForm.value = false;
        }
    });
};

const submitSettings = () => {
    settingsForm.patch(route('locations.trust-accounts.update', {
        location: props.location.id,
        trustedLocation: props.trustAccount.trusted_location_id
    }), {
        onSuccess: () => {
            showSettingsForm.value = false;
        }
    });
};
</script>

<template>
    <Head :title="`Trust Account - ${trustAccount.trusted_location.name}`" />

    <AuthenticatedLayout>
        <template #header>
            <div class="flex items-center justify-between">
                <h2 class="text-xl font-semibold leading-tight text-gray-800">
                    Trust Account - {{ trustAccount.trusted_location.name }}
                </h2>
                <Link
                    :href="route('locations.trust-accounts.index', location.id)"
                    class="rounded-md bg-gray-600 px-4 py-2 text-sm font-semibold text-white shadow-sm hover:bg-gray-500"
                >
                    Back to Trust Accounts
                </Link>
            </div>
        </template>

        <div class="py-12">
            <div class="mx-auto max-w-7xl sm:px-6 lg:px-8 space-y-6">
                <!-- Account Summary -->
                <div class="overflow-hidden bg-white shadow-sm sm:rounded-lg">
                    <div class="p-6">
                        <div class="flex items-center justify-between mb-6">
                            <div>
                                <h3 class="text-lg font-semibold text-gray-900">Account Balance</h3>
                                <div class="text-3xl font-bold text-gray-900 mt-2">
                                    ${{ Number(trustAccount.balance).toFixed(2) }}
                                </div>
                            </div>
                            <div class="flex gap-2">
                                <button
                                    @click="showCreditForm = !showCreditForm"
                                    class="rounded-md bg-green-600 px-4 py-2 text-sm font-semibold text-white shadow-sm hover:bg-green-500"
                                >
                                    Credit
                                </button>
                                <button
                                    @click="showDebitForm = !showDebitForm"
                                    class="rounded-md bg-red-600 px-4 py-2 text-sm font-semibold text-white shadow-sm hover:bg-red-500"
                                >
                                    Debit
                                </button>
                                <button
                                    @click="showSettingsForm = !showSettingsForm"
                                    class="rounded-md bg-gray-600 px-4 py-2 text-sm font-semibold text-white shadow-sm hover:bg-gray-500"
                                >
                                    Settings
                                </button>
                            </div>
                        </div>

                        <div v-if="trustAccount.emergency_override" class="mb-4">
                            <span class="rounded-full bg-yellow-100 px-3 py-1 text-xs font-semibold text-yellow-800">
                                Emergency Override Enabled
                            </span>
                        </div>

                        <div v-if="trustAccount.notes" class="text-sm text-gray-600">
                            <strong>Notes:</strong> {{ trustAccount.notes }}
                        </div>
                    </div>
                </div>

                <!-- Credit Form -->
                <div v-if="showCreditForm" class="overflow-hidden bg-white shadow-sm sm:rounded-lg">
                    <div class="p-6">
                        <h3 class="mb-4 text-lg font-semibold text-gray-900">Credit Account</h3>
                        <form @submit.prevent="submitCredit" class="space-y-4">
                            <div>
                                <label class="block text-sm font-medium text-gray-700">Amount</label>
                                <input
                                    v-model="creditForm.amount"
                                    type="number"
                                    step="0.01"
                                    min="0.01"
                                    required
                                    class="mt-1 block w-full rounded-md border-gray-300 shadow-sm focus:border-indigo-500 focus:ring-indigo-500"
                                />
                            </div>
                            <div>
                                <label class="block text-sm font-medium text-gray-700">Description (Optional)</label>
                                <textarea
                                    v-model="creditForm.description"
                                    rows="3"
                                    class="mt-1 block w-full rounded-md border-gray-300 shadow-sm focus:border-indigo-500 focus:ring-indigo-500"
                                ></textarea>
                            </div>
                            <div class="flex gap-2">
                                <button
                                    type="submit"
                                    :disabled="creditForm.processing"
                                    class="rounded-md bg-green-600 px-4 py-2 text-sm font-semibold text-white shadow-sm hover:bg-green-500 disabled:opacity-50"
                                >
                                    Submit Credit
                                </button>
                                <button
                                    type="button"
                                    @click="showCreditForm = false"
                                    class="rounded-md bg-gray-300 px-4 py-2 text-sm font-semibold text-gray-700 shadow-sm hover:bg-gray-200"
                                >
                                    Cancel
                                </button>
                            </div>
                        </form>
                    </div>
                </div>

                <!-- Debit Form -->
                <div v-if="showDebitForm" class="overflow-hidden bg-white shadow-sm sm:rounded-lg">
                    <div class="p-6">
                        <h3 class="mb-4 text-lg font-semibold text-gray-900">Debit Account</h3>
                        <form @submit.prevent="submitDebit" class="space-y-4">
                            <div>
                                <label class="block text-sm font-medium text-gray-700">Amount</label>
                                <input
                                    v-model="debitForm.amount"
                                    type="number"
                                    step="0.01"
                                    min="0.01"
                                    required
                                    class="mt-1 block w-full rounded-md border-gray-300 shadow-sm focus:border-indigo-500 focus:ring-indigo-500"
                                />
                            </div>
                            <div>
                                <label class="block text-sm font-medium text-gray-700">Description (Optional)</label>
                                <textarea
                                    v-model="debitForm.description"
                                    rows="3"
                                    class="mt-1 block w-full rounded-md border-gray-300 shadow-sm focus:border-indigo-500 focus:ring-indigo-500"
                                ></textarea>
                            </div>
                            <div class="flex gap-2">
                                <button
                                    type="submit"
                                    :disabled="debitForm.processing"
                                    class="rounded-md bg-red-600 px-4 py-2 text-sm font-semibold text-white shadow-sm hover:bg-red-500 disabled:opacity-50"
                                >
                                    Submit Debit
                                </button>
                                <button
                                    type="button"
                                    @click="showDebitForm = false"
                                    class="rounded-md bg-gray-300 px-4 py-2 text-sm font-semibold text-gray-700 shadow-sm hover:bg-gray-200"
                                >
                                    Cancel
                                </button>
                            </div>
                        </form>
                    </div>
                </div>

                <!-- Settings Form -->
                <div v-if="showSettingsForm" class="overflow-hidden bg-white shadow-sm sm:rounded-lg">
                    <div class="p-6">
                        <h3 class="mb-4 text-lg font-semibold text-gray-900">Account Settings</h3>
                        <form @submit.prevent="submitSettings" class="space-y-4">
                            <div>
                                <label class="flex items-center">
                                    <input
                                        v-model="settingsForm.emergency_override"
                                        type="checkbox"
                                        class="rounded border-gray-300 text-indigo-600 shadow-sm focus:ring-indigo-500"
                                    />
                                    <span class="ml-2 text-sm text-gray-700">Enable Emergency Override</span>
                                </label>
                                <p class="mt-1 text-xs text-gray-500">
                                    When enabled, transfers can proceed even with insufficient balance.
                                </p>
                            </div>
                            <div>
                                <label class="block text-sm font-medium text-gray-700">Notes</label>
                                <textarea
                                    v-model="settingsForm.notes"
                                    rows="3"
                                    class="mt-1 block w-full rounded-md border-gray-300 shadow-sm focus:border-indigo-500 focus:ring-indigo-500"
                                ></textarea>
                            </div>
                            <div class="flex gap-2">
                                <button
                                    type="submit"
                                    :disabled="settingsForm.processing"
                                    class="rounded-md bg-indigo-600 px-4 py-2 text-sm font-semibold text-white shadow-sm hover:bg-indigo-500 disabled:opacity-50"
                                >
                                    Save Settings
                                </button>
                                <button
                                    type="button"
                                    @click="showSettingsForm = false"
                                    class="rounded-md bg-gray-300 px-4 py-2 text-sm font-semibold text-gray-700 shadow-sm hover:bg-gray-200"
                                >
                                    Cancel
                                </button>
                            </div>
                        </form>
                    </div>
                </div>

                <!-- Transaction History -->
                <div class="overflow-hidden bg-white shadow-sm sm:rounded-lg">
                    <div class="p-6">
                        <h3 class="mb-4 text-lg font-semibold text-gray-900">Transaction History</h3>
                        <div v-if="transactions.data.length === 0" class="text-center text-gray-500">
                            No transactions yet.
                        </div>
                        <div v-else class="space-y-3">
                            <div
                                v-for="transaction in transactions.data"
                                :key="transaction.id"
                                class="flex items-center justify-between border-b border-gray-200 pb-3"
                            >
                                <div>
                                    <div class="flex items-center gap-2">
                                        <span
                                            :class="transaction.type === 'credit' ? 'text-green-600' : 'text-red-600'"
                                            class="text-lg font-semibold"
                                        >
                                            {{ transaction.type === 'credit' ? '+' : '-' }}${{ Number(transaction.amount).toFixed(2) }}
                                        </span>
                                        <span class="text-xs uppercase text-gray-500">{{ transaction.type }}</span>
                                    </div>
                                    <p v-if="transaction.description" class="text-sm text-gray-600">
                                        {{ transaction.description }}
                                    </p>
                                    <p class="text-xs text-gray-400">
                                        By {{ transaction.performed_by.name }} on {{ new Date(transaction.created_at).toLocaleString() }}
                                    </p>
                                </div>
                            </div>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    </AuthenticatedLayout>
</template>

