<script setup lang="ts">
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import { Head, Link } from '@inertiajs/vue3';

interface Location {
    id: number;
    name: string;
    description: string | null;
}

interface TrustAccountTransaction {
    id: number;
    amount: string;
    type: 'credit' | 'debit';
    description: string | null;
    created_at: string;
}

interface TrustAccount {
    id: number;
    location_id: number;
    trusted_location_id: number;
    balance: string;
    emergency_override: boolean;
    notes: string | null;
    trusted_location: Location;
    transactions: TrustAccountTransaction[];
}

const props = defineProps<{
    location: Location;
    trustAccounts: TrustAccount[];
}>();
</script>

<template>
    <Head :title="`Trust Accounts - ${location.name}`" />

    <AuthenticatedLayout>
        <template #header>
            <div class="flex items-center justify-between">
                <h2 class="text-xl font-semibold leading-tight text-gray-800">
                    Trust Accounts - {{ location.name }}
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
                <div class="overflow-hidden bg-white shadow-sm sm:rounded-lg">
                    <div class="p-6">
                        <div v-if="trustAccounts.length === 0" class="text-center text-gray-500">
                            No trust accounts found. Establish trust relationships first.
                        </div>
                        <div v-else class="grid gap-6 md:grid-cols-2 lg:grid-cols-3">
                            <Link
                                v-for="account in trustAccounts"
                                :key="account.id"
                                :href="route('locations.trust-accounts.show', {
                                    location: location.id,
                                    trustedLocation: account.trusted_location_id
                                })"
                                class="block rounded-lg border border-gray-200 p-6 transition hover:border-indigo-500 hover:shadow-md"
                            >
                                <div class="mb-4">
                                    <h3 class="text-lg font-semibold text-gray-900">
                                        {{ account.trusted_location.name }}
                                    </h3>
                                    <p v-if="account.trusted_location.description" class="text-sm text-gray-500">
                                        {{ account.trusted_location.description }}
                                    </p>
                                </div>

                                <div class="mb-4">
                                    <div class="text-sm text-gray-500">Balance</div>
                                    <div class="text-2xl font-bold text-gray-900">
                                        ${{ Number(account.balance).toFixed(2) }}
                                    </div>
                                </div>

                                <div v-if="account.emergency_override" class="mb-4">
                                    <span class="rounded-full bg-yellow-100 px-3 py-1 text-xs font-semibold text-yellow-800">
                                        Emergency Override Enabled
                                    </span>
                                </div>

                                <div v-if="account.transactions.length > 0" class="border-t border-gray-200 pt-4">
                                    <div class="text-xs font-semibold text-gray-500 uppercase">Recent Transactions</div>
                                    <div class="mt-2 space-y-2">
                                        <div
                                            v-for="transaction in account.transactions.slice(0, 3)"
                                            :key="transaction.id"
                                            class="flex items-center justify-between text-sm"
                                        >
                                            <span :class="transaction.type === 'credit' ? 'text-green-600' : 'text-red-600'">
                                                {{ transaction.type === 'credit' ? '+' : '-' }}${{ Number(transaction.amount).toFixed(2) }}
                                            </span>
                                            <span class="text-gray-500">
                                                {{ new Date(transaction.created_at).toLocaleDateString() }}
                                            </span>
                                        </div>
                                    </div>
                                </div>

                                <div class="mt-4 text-sm text-indigo-600 hover:text-indigo-500">
                                    View Details →
                                </div>
                            </Link>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    </AuthenticatedLayout>
</template>

