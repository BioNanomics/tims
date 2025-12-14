<script setup lang="ts">
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import { Head, Link, router, useForm } from '@inertiajs/vue3';
import PrimaryButton from '@/Components/PrimaryButton.vue';
import DangerButton from '@/Components/DangerButton.vue';
import InputLabel from '@/Components/InputLabel.vue';
import TextInput from '@/Components/TextInput.vue';
import InputError from '@/Components/InputError.vue';
import { ref } from 'vue';

interface User {
    id: number;
    name: string;
    email: string;
    avatar_url: string;
    role: string;
}

interface Location {
    id: number;
    name: string;
    description: string | null;
    contact_email: string | null;
    contact_phone: string | null;
    balance: number;
    charge_for_transfers: boolean;
    is_supplier: boolean;
    created_at: string;
    users: User[];
}

interface Can {
    update: boolean;
    delete: boolean;
    manageUsers: boolean;
    manageAccessRequests: boolean;
    transferOwnership: boolean;
    manageInventory: boolean;
    adjustStock: boolean;
}

const props = defineProps<{
    location: Location;
    userRole: string;
    isGlobalAdmin: boolean;
    can: Can;
}>();

const roleLabels: Record<string, string> = {
    owner: 'Owner',
    co_owner: 'Co-Owner',
    admin: 'Admin',
    inventory_manager: 'Inventory Manager',
    member: 'Member',
    system_admin: 'System Admin',
};

const roleColors: Record<string, string> = {
    owner: 'bg-purple-100 text-purple-800',
    co_owner: 'bg-blue-100 text-blue-800',
    admin: 'bg-green-100 text-green-800',
    inventory_manager: 'bg-yellow-100 text-yellow-800',
    member: 'bg-gray-100 text-gray-800',
    system_admin: 'bg-indigo-100 text-indigo-800',
};

const deleteLocation = (locationId: number) => {
    if (confirm('Are you sure you want to delete this location? This action cannot be undone.')) {
        router.delete(route('locations.destroy', locationId));
    }
};

// Balance adjustment form (global admin only)
const showBalanceForm = ref(false);
const balanceForm = useForm({
    amount: 0,
    reason: '',
});

const adjustBalance = () => {
    balanceForm.post(route('locations.adjust-balance', props.location.id), {
        onSuccess: () => {
            balanceForm.reset();
            showBalanceForm.value = false;
        },
    });
};
</script>

<template>
    <Head :title="location.name" />

    <AuthenticatedLayout>
        <template #header>
            <div class="flex items-center justify-between">
                <div class="flex items-center gap-4">
                    <Link :href="route('locations.index')" class="text-gray-500 hover:text-gray-700">
                        <svg class="h-5 w-5" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M15 19l-7-7 7-7" />
                        </svg>
                    </Link>
                    <h2 class="text-xl font-semibold leading-tight text-gray-800">
                        {{ location.name }}
                    </h2>
                    <span :class="['inline-flex items-center rounded-full px-2.5 py-0.5 text-xs font-medium', roleColors[userRole]]">
                        {{ roleLabels[userRole] }}
                    </span>
                </div>
                <div class="flex items-center gap-2">
                    <Link v-if="can.update" :href="route('locations.edit', location.id)">
                        <PrimaryButton>Edit</PrimaryButton>
                    </Link>
                    <DangerButton v-if="can.delete" @click="deleteLocation(location.id)">
                        Delete
                    </DangerButton>
                </div>
            </div>
        </template>

        <div class="py-12">
            <div class="mx-auto max-w-7xl sm:px-6 lg:px-8 space-y-6">
                <!-- Location Details -->
                <div class="overflow-hidden bg-white shadow-sm sm:rounded-lg">
                    <div class="p-6">
                        <h3 class="text-lg font-medium text-gray-900 mb-4">Location Details</h3>
                        <dl class="grid grid-cols-1 gap-4 sm:grid-cols-2">
                            <div v-if="location.description">
                                <dt class="text-sm font-medium text-gray-500">Description</dt>
                                <dd class="mt-1 text-sm text-gray-900">{{ location.description }}</dd>
                            </div>
                            <div v-if="location.contact_email">
                                <dt class="text-sm font-medium text-gray-500">Contact Email</dt>
                                <dd class="mt-1 text-sm text-gray-900">{{ location.contact_email }}</dd>
                            </div>
                            <div v-if="location.contact_phone">
                                <dt class="text-sm font-medium text-gray-500">Contact Phone</dt>
                                <dd class="mt-1 text-sm text-gray-900">{{ location.contact_phone }}</dd>
                            </div>
                            <div>
                                <dt class="text-sm font-medium text-gray-500">Balance</dt>
                                <dd v-if="location.is_supplier" class="mt-1 text-sm text-gray-500 italic">
                                    N/A (Supplier)
                                </dd>
                                <dd v-else class="mt-1 text-sm font-semibold" :class="location.balance >= 0 ? 'text-green-600' : 'text-red-600'">
                                    ${{ Number(location.balance).toFixed(2) }}
                                </dd>
                            </div>
                            <div>
                                <dt class="text-sm font-medium text-gray-500">Location Type</dt>
                                <dd class="mt-1 text-sm">
                                    <span v-if="location.is_supplier" class="inline-flex items-center px-2.5 py-0.5 rounded-full text-xs font-medium bg-purple-100 text-purple-800">
                                        Supplier
                                    </span>
                                    <span v-else class="text-gray-900">Team</span>
                                </dd>
                            </div>
                            <div>
                                <dt class="text-sm font-medium text-gray-500">Charge for Transfers</dt>
                                <dd class="mt-1 text-sm text-gray-900">{{ location.charge_for_transfers ? 'Yes' : 'No' }}</dd>
                            </div>
                        </dl>
                    </div>
                </div>

                <!-- Balance Adjustment (Global Admin Only, not for suppliers) -->
                <div v-if="isGlobalAdmin && !location.is_supplier" class="overflow-hidden bg-white shadow-sm sm:rounded-lg border-l-4 border-indigo-500">
                    <div class="p-6">
                        <div class="flex items-center justify-between mb-4">
                            <div>
                                <h3 class="text-lg font-medium text-gray-900">Adjust Balance</h3>
                                <p class="text-sm text-gray-500">System Admin: Credit or debit this location's balance</p>
                            </div>
                            <button
                                v-if="!showBalanceForm"
                                @click="showBalanceForm = true"
                                class="inline-flex items-center px-4 py-2 bg-indigo-600 border border-transparent rounded-md font-semibold text-xs text-white uppercase tracking-widest hover:bg-indigo-700 focus:bg-indigo-700 active:bg-indigo-900 focus:outline-none focus:ring-2 focus:ring-indigo-500 focus:ring-offset-2 transition ease-in-out duration-150"
                            >
                                Adjust Balance
                            </button>
                        </div>

                        <form v-if="showBalanceForm" @submit.prevent="adjustBalance" class="space-y-4">
                            <div class="grid grid-cols-1 gap-4 sm:grid-cols-2">
                                <div>
                                    <InputLabel for="amount" value="Amount (use negative to debit)" />
                                    <TextInput
                                        id="amount"
                                        v-model.number="balanceForm.amount"
                                        type="number"
                                        step="0.01"
                                        class="mt-1 block w-full"
                                        required
                                    />
                                    <InputError :message="balanceForm.errors.amount" class="mt-2" />
                                </div>
                                <div>
                                    <InputLabel for="reason" value="Reason (optional)" />
                                    <TextInput
                                        id="reason"
                                        v-model="balanceForm.reason"
                                        type="text"
                                        class="mt-1 block w-full"
                                        placeholder="e.g., Initial funding, correction, etc."
                                    />
                                    <InputError :message="balanceForm.errors.reason" class="mt-2" />
                                </div>
                            </div>
                            <div class="flex items-center gap-4">
                                <PrimaryButton :disabled="balanceForm.processing">
                                    {{ balanceForm.amount >= 0 ? 'Credit' : 'Debit' }} ${{ Math.abs(balanceForm.amount).toFixed(2) }}
                                </PrimaryButton>
                                <button
                                    type="button"
                                    @click="showBalanceForm = false; balanceForm.reset()"
                                    class="text-sm text-gray-600 hover:text-gray-900"
                                >
                                    Cancel
                                </button>
                            </div>
                        </form>
                    </div>
                </div>

                <!-- Quick Actions -->
                <div class="overflow-hidden bg-white shadow-sm sm:rounded-lg">
                    <div class="p-6">
                        <h3 class="text-lg font-medium text-gray-900 mb-4">Quick Actions</h3>
                        <div class="grid grid-cols-2 gap-4 sm:grid-cols-4">
                            <Link :href="route('locations.items.index', location.id)" class="flex flex-col items-center p-4 rounded-lg border border-gray-200 hover:border-indigo-500 hover:bg-indigo-50 transition-colors">
                                <svg class="h-8 w-8 text-indigo-600 mb-2" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M20 7l-8-4-8 4m16 0l-8 4m8-4v10l-8 4m0-10L4 7m8 4v10M4 7v10l8 4" />
                                </svg>
                                <span class="text-sm font-medium text-gray-900">Items</span>
                            </Link>
                            <Link :href="route('locations.transfers.index', location.id)" class="flex flex-col items-center p-4 rounded-lg border border-gray-200 hover:border-indigo-500 hover:bg-indigo-50 transition-colors">
                                <svg class="h-8 w-8 text-indigo-600 mb-2" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M8 7h12m0 0l-4-4m4 4l-4 4m0 6H4m0 0l4 4m-4-4l4-4" />
                                </svg>
                                <span class="text-sm font-medium text-gray-900">Transfers</span>
                            </Link>
                            <Link :href="route('locations.checkouts.index', location.id)" class="flex flex-col items-center p-4 rounded-lg border border-gray-200 hover:border-indigo-500 hover:bg-indigo-50 transition-colors">
                                <svg class="h-8 w-8 text-indigo-600 mb-2" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 5H7a2 2 0 00-2 2v12a2 2 0 002 2h10a2 2 0 002-2V7a2 2 0 00-2-2h-2M9 5a2 2 0 002 2h2a2 2 0 002-2M9 5a2 2 0 012-2h2a2 2 0 012 2m-6 9l2 2 4-4" />
                                </svg>
                                <span class="text-sm font-medium text-gray-900">Checkouts</span>
                            </Link>
                            <Link :href="route('locations.vendors.index', location.id)" class="flex flex-col items-center p-4 rounded-lg border border-gray-200 hover:border-indigo-500 hover:bg-indigo-50 transition-colors">
                                <svg class="h-8 w-8 text-indigo-600 mb-2" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M19 21V5a2 2 0 00-2-2H7a2 2 0 00-2 2v16m14 0h2m-2 0h-5m-9 0H3m2 0h5M9 7h1m-1 4h1m4-4h1m-1 4h1m-5 10v-5a1 1 0 011-1h2a1 1 0 011 1v5m-4 0h4" />
                                </svg>
                                <span class="text-sm font-medium text-gray-900">Vendors</span>
                            </Link>
                        </div>
                    </div>
                </div>

                <!-- Location Settings -->
                <div class="overflow-hidden bg-white shadow-sm sm:rounded-lg">
                    <div class="p-6">
                        <h3 class="text-lg font-medium text-gray-900 mb-4">
                            <span class="flex items-center">
                                <svg class="h-5 w-5 mr-2 text-gray-500" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M10.325 4.317c.426-1.756 2.924-1.756 3.35 0a1.724 1.724 0 002.573 1.066c1.543-.94 3.31.826 2.37 2.37a1.724 1.724 0 001.065 2.572c1.756.426 1.756 2.924 0 3.35a1.724 1.724 0 00-1.066 2.573c.94 1.543-.826 3.31-2.37 2.37a1.724 1.724 0 00-2.572 1.065c-.426 1.756-2.924 1.756-3.35 0a1.724 1.724 0 00-2.573-1.066c-1.543.94-3.31-.826-2.37-2.37a1.724 1.724 0 00-1.065-2.572c-1.756-.426-1.756-2.924 0-3.35a1.724 1.724 0 001.066-2.573c-.94-1.543.826-3.31 2.37-2.37.996.608 2.296.07 2.572-1.065z" />
                                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M15 12a3 3 0 11-6 0 3 3 0 016 0z" />
                                </svg>
                                Location Settings
                            </span>
                        </h3>
                        <div class="grid grid-cols-2 gap-4 sm:grid-cols-3">
                            <Link :href="route('locations.categories.index', location.id)" class="flex flex-col items-center p-4 rounded-lg border border-gray-200 hover:border-indigo-500 hover:bg-indigo-50 transition-colors">
                                <svg class="h-8 w-8 text-indigo-600 mb-2" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M7 7h.01M7 3h5c.512 0 1.024.195 1.414.586l7 7a2 2 0 010 2.828l-7 7a2 2 0 01-2.828 0l-7-7A1.994 1.994 0 013 12V7a4 4 0 014-4z" />
                                </svg>
                                <span class="text-sm font-medium text-gray-900">Categories</span>
                            </Link>
                            <Link :href="route('locations.trust-relationships.index', location.id)" class="flex flex-col items-center p-4 rounded-lg border border-gray-200 hover:border-indigo-500 hover:bg-indigo-50 transition-colors">
                                <svg class="h-8 w-8 text-indigo-600 mb-2" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 12l2 2 4-4m5.618-4.016A11.955 11.955 0 0112 2.944a11.955 11.955 0 01-8.618 3.04A12.02 12.02 0 003 9c0 5.591 3.824 10.29 9 11.622 5.176-1.332 9-6.03 9-11.622 0-1.042-.133-2.052-.382-3.016z" />
                                </svg>
                                <span class="text-sm font-medium text-gray-900">Trust Relationships</span>
                            </Link>
                            <Link v-if="can.update" :href="route('locations.storage-locations.index', location.id)" class="flex flex-col items-center p-4 rounded-lg border border-gray-200 hover:border-indigo-500 hover:bg-indigo-50 transition-colors">
                                <svg class="h-8 w-8 text-indigo-600 mb-2" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M19 11H5m14 0a2 2 0 012 2v6a2 2 0 01-2 2H5a2 2 0 01-2-2v-6a2 2 0 012-2m14 0V9a2 2 0 00-2-2M5 11V9a2 2 0 012-2m0 0V5a2 2 0 012-2h6a2 2 0 012 2v2M7 7h10" />
                                </svg>
                                <span class="text-sm font-medium text-gray-900">Storage Locations</span>
                            </Link>
                        </div>
                    </div>
                </div>

                <!-- Members Section -->
                <div class="overflow-hidden bg-white shadow-sm sm:rounded-lg">
                    <div class="p-6">
                        <div class="flex items-center justify-between mb-4">
                            <h3 class="text-lg font-medium text-gray-900">Members ({{ location.users.length }})</h3>
                            <div class="flex gap-2">
                                <Link v-if="can.manageAccessRequests" :href="route('locations.access-requests.index', location.id)">
                                    <PrimaryButton type="button">Access Requests</PrimaryButton>
                                </Link>
                                <Link v-if="can.manageUsers" :href="route('locations.users.create', location.id)">
                                    <PrimaryButton type="button">Add Member</PrimaryButton>
                                </Link>
                            </div>
                        </div>
                        <ul class="divide-y divide-gray-200">
                            <li v-for="user in location.users" :key="user.id" class="py-4 flex items-center justify-between">
                                <div class="flex items-center">
                                    <img :src="user.avatar_url" :alt="user.name" class="h-10 w-10 rounded-full" />
                                    <div class="ml-3">
                                        <p class="text-sm font-medium text-gray-900">{{ user.name }}</p>
                                        <p class="text-sm text-gray-500">{{ user.email }}</p>
                                    </div>
                                </div>
                                <span :class="['inline-flex items-center rounded-full px-2.5 py-0.5 text-xs font-medium', roleColors[user.role]]">
                                    {{ roleLabels[user.role] }}
                                </span>
                            </li>
                        </ul>
                    </div>
                </div>
            </div>
        </div>
    </AuthenticatedLayout>
</template>

