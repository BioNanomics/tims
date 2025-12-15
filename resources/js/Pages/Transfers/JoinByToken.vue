<script setup lang="ts">
import { Head, Link } from '@inertiajs/vue3';
import GuestLayout from '@/Layouts/GuestLayout.vue';

interface Location {
    id: number;
    name: string;
}

interface Item {
    name: string;
    quantity: number;
}

interface Transfer {
    id: number;
    transfer_type: string;
    notes: string | null;
    source_location: Location | null;
    destination_location: Location | null;
    needs_source: boolean;
    needs_destination: boolean;
    items: Item[];
    quantity_requested: number;
    requested_by: string;
    created_at: string;
    join_token: string;
    expires_at: string;
}

const props = defineProps<{
    error: string | null;
    transfer: Transfer | null;
    userLocations: Location[];
    isAuthenticated: boolean;
}>();

const formatDate = (dateString: string) => {
    return new Date(dateString).toLocaleString();
};
</script>

<template>
    <GuestLayout>
        <Head title="Join Transfer" />

        <div class="min-h-screen bg-gray-100 py-12 px-4 sm:px-6 lg:px-8">
            <div class="max-w-3xl mx-auto">
                <!-- Error State -->
                <div v-if="error" class="bg-white shadow-sm sm:rounded-lg p-6">
                    <div class="text-center">
                        <svg class="mx-auto h-12 w-12 text-red-400" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 9v2m0 4h.01m-6.938 4h13.856c1.54 0 2.502-1.667 1.732-3L13.732 4c-.77-1.333-2.694-1.333-3.464 0L3.34 16c-.77 1.333.192 3 1.732 3z" />
                        </svg>
                        <h2 class="mt-4 text-2xl font-bold text-gray-900">{{ error }}</h2>
                        <p class="mt-2 text-sm text-gray-600">
                            The transfer link may have expired or is invalid.
                        </p>
                        <div class="mt-6">
                            <Link :href="route('dashboard')" class="text-indigo-600 hover:text-indigo-500">
                                Go to Dashboard
                            </Link>
                        </div>
                    </div>
                </div>

                <!-- Transfer Details -->
                <div v-else-if="transfer" class="space-y-6">
                    <div class="bg-white shadow-sm sm:rounded-lg p-6">
                        <h2 class="text-2xl font-bold text-gray-900 mb-4">Transfer Request</h2>
                        
                        <dl class="grid grid-cols-1 gap-4 sm:grid-cols-2">
                            <div>
                                <dt class="text-sm font-medium text-gray-500">From</dt>
                                <dd class="mt-1 text-sm text-gray-900">{{ transfer.source_location?.name || 'Awaiting sender' }}</dd>
                            </div>
                            <div>
                                <dt class="text-sm font-medium text-gray-500">To</dt>
                                <dd class="mt-1 text-sm text-gray-900">{{ transfer.destination_location?.name || 'Awaiting receiver' }}</dd>
                            </div>
                            <div>
                                <dt class="text-sm font-medium text-gray-500">Type</dt>
                                <dd class="mt-1 text-sm text-gray-900 capitalize">{{ transfer.transfer_type }}</dd>
                            </div>
                            <div>
                                <dt class="text-sm font-medium text-gray-500">Requested By</dt>
                                <dd class="mt-1 text-sm text-gray-900">{{ transfer.requested_by }}</dd>
                            </div>
                            <div>
                                <dt class="text-sm font-medium text-gray-500">Created</dt>
                                <dd class="mt-1 text-sm text-gray-900">{{ formatDate(transfer.created_at) }}</dd>
                            </div>
                            <div>
                                <dt class="text-sm font-medium text-gray-500">Link Expires</dt>
                                <dd class="mt-1 text-sm text-gray-900">{{ formatDate(transfer.expires_at) }}</dd>
                            </div>
                        </dl>

                        <div v-if="transfer.notes" class="mt-4">
                            <dt class="text-sm font-medium text-gray-500">Notes</dt>
                            <dd class="mt-1 text-sm text-gray-900">{{ transfer.notes }}</dd>
                        </div>

                        <div v-if="transfer.items.length > 0" class="mt-6">
                            <h3 class="text-sm font-medium text-gray-500 mb-2">Items</h3>
                            <ul class="divide-y divide-gray-200 border border-gray-200 rounded-md">
                                <li v-for="(item, index) in transfer.items" :key="index" class="px-4 py-3 flex justify-between">
                                    <span class="text-sm text-gray-900">{{ item.name }}</span>
                                    <span class="text-sm text-gray-500">Qty: {{ item.quantity }}</span>
                                </li>
                            </ul>
                        </div>
                    </div>

                    <!-- Action Section -->
                    <div class="bg-white shadow-sm sm:rounded-lg p-6">
                        <h3 class="text-lg font-medium text-gray-900 mb-4">Join This Transfer</h3>
                        
                        <div v-if="!isAuthenticated" class="text-center">
                            <p class="text-sm text-gray-600 mb-4">
                                You need to be logged in to join this transfer.
                            </p>
                            <Link :href="route('login')" class="inline-flex items-center px-4 py-2 bg-indigo-600 border border-transparent rounded-md font-semibold text-xs text-white uppercase tracking-widest hover:bg-indigo-700">
                                Log In
                            </Link>
                        </div>

                        <div v-else-if="userLocations.length === 0" class="text-center">
                            <p class="text-sm text-gray-600">
                                You don't have access to any locations yet. Please request access to a location first.
                            </p>
                        </div>

                        <div v-else>
                            <p class="text-sm text-gray-600 mb-4">
                                Select a location to join this transfer:
                            </p>
                            <div class="space-y-2">
                                <Link 
                                    v-for="location in userLocations" 
                                    :key="location.id"
                                    :href="route('locations.transfers.join', location.id) + '?token=' + transfer.join_token"
                                    class="block px-4 py-3 border border-gray-300 rounded-md hover:bg-gray-50 text-sm font-medium text-gray-900"
                                >
                                    {{ location.name }}
                                </Link>
                            </div>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    </GuestLayout>
</template>

