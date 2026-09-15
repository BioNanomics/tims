<script setup lang="ts">
import { Head, Link } from '@inertiajs/vue3';
import GuestLayout from '@/Layouts/GuestLayout.vue';
import { formatDateTime } from '@/Utils/dateUtils';

interface Location {
    id: number;
    name: string;
    can_join?: boolean;
    role?: 'existing_source' | 'existing_destination' | 'new_source' | 'new_destination' | null;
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

const formatDate = (dateString: string) => formatDateTime(dateString);

const getRoleLabel = (role: string | null | undefined): string => {
    switch (role) {
        case 'existing_source':
            return 'Sender (already joined)';
        case 'existing_destination':
            return 'Receiver (already joined)';
        case 'new_source':
            return 'Join as Sender';
        case 'new_destination':
            return 'Join as Receiver';
        default:
            return '';
    }
};

const getRoleDescription = (role: string | null | undefined): string => {
    switch (role) {
        case 'existing_source':
            return 'Your location is already the sender. Click to approve.';
        case 'existing_destination':
            return 'Your location is already the receiver. Click to approve.';
        case 'new_source':
            return 'Your location will send the items.';
        case 'new_destination':
            return 'Your location will receive the items.';
        default:
            return '';
    }
};
</script>

<template>
    <GuestLayout>
        <Head title="Join Transfer" />

        <div class="min-h-screen bg-gray-100 py-12 px-4 sm:px-6 lg:px-8">
            <div class="max-w-3xl mx-auto">
                <!-- Error State -->
                <div v-if="error" class="bg-surface shadow-sm sm:rounded-lg p-6">
                    <div class="text-center">
                        <svg class="mx-auto h-12 w-12 text-red-400" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 9v2m0 4h.01m-6.938 4h13.856c1.54 0 2.502-1.667 1.732-3L13.732 4c-.77-1.333-2.694-1.333-3.464 0L3.34 16c-.77 1.333.192 3 1.732 3z" />
                        </svg>
                        <h2 class="mt-4 text-2xl font-bold text-gray-900">{{ error }}</h2>
                        <p class="mt-2 text-sm text-gray-600">
                            The transfer link may have expired or is invalid.
                        </p>
                        <div class="mt-6">
                            <Link :href="route('dashboard')" class="text-link hover:text-brand-800">
                                Go to Dashboard
                            </Link>
                        </div>
                    </div>
                </div>

                <!-- Transfer Details -->
                <div v-else-if="transfer" class="space-y-6">
                    <div class="bg-surface shadow-sm sm:rounded-lg p-6">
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
                    <div class="bg-surface shadow-sm sm:rounded-lg p-6">
                        <h3 class="text-lg font-medium text-gray-900 mb-4">Join This Transfer</h3>
                        
                        <div v-if="!isAuthenticated" class="text-center">
                            <p class="text-sm text-gray-600 mb-4">
                                You need to be logged in to join this transfer.
                            </p>
                            <Link :href="route('login')" class="inline-flex items-center px-4 py-2 bg-brand-600 border border-transparent rounded-md font-semibold text-xs text-white uppercase tracking-widest hover:bg-brand-700 dark:hover:bg-brand-600">
                                Log In
                            </Link>
                        </div>

                        <div v-else-if="userLocations.length === 0" class="text-center">
                            <div class="mx-auto mb-4 flex h-16 w-16 items-center justify-center rounded-full bg-amber-100">
                                <svg class="h-8 w-8 text-amber-600" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 9v2m0 4h.01m-6.938 4h13.856c1.54 0 2.502-1.667 1.732-3L13.732 4c-.77-1.333-2.694-1.333-3.464 0L3.34 16c-.77 1.333.192 3 1.732 3z" />
                                </svg>
                            </div>
                            <h4 class="text-base font-medium text-gray-900 mb-2">Cannot Join This Transfer</h4>
                            <p class="text-sm text-gray-600">
                                This transfer is already fully assigned to other locations, or none of your locations are eligible to join.
                            </p>
                        </div>

                        <div v-else>
                            <div class="mb-4 rounded-md bg-blue-50 border border-blue-200 p-4">
                                <div class="flex items-start gap-3">
                                    <svg class="h-5 w-5 text-blue-600 mt-0.5 flex-shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M17.657 16.657L13.414 20.9a1.998 1.998 0 01-2.827 0l-4.244-4.243a8 8 0 1111.314 0z" />
                                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M15 11a3 3 0 11-6 0 3 3 0 016 0z" />
                                    </svg>
                                    <div>
                                        <h4 class="text-sm font-medium text-blue-900 mb-1">
                                            Which location do you want to join this transfer with?
                                        </h4>
                                        <p class="text-xs text-blue-700">
                                            Select the location you want to use for this transfer.
                                        </p>
                                    </div>
                                </div>
                            </div>

                            <div class="space-y-3">
                                <Link
                                    v-for="location in userLocations"
                                    :key="location.id"
                                    :href="route('locations.transfers.join', location.id) + '?token=' + transfer.join_token"
                                    class="block px-4 py-4 border-2 border-gray-300 rounded-lg hover:border-brand-500 hover:bg-brand-50 transition-all group"
                                >
                                    <div class="flex items-start justify-between">
                                        <div class="flex-1">
                                            <div class="flex items-center gap-2">
                                                <span class="text-base font-semibold text-gray-900 group-hover:text-brand-700">
                                                    {{ location.name }}
                                                </span>
                                                <span
                                                    v-if="location.role === 'new_source'"
                                                    class="inline-flex items-center px-2 py-0.5 rounded text-xs font-medium bg-amber-100 text-amber-800"
                                                >
                                                    Sender
                                                </span>
                                                <span
                                                    v-else-if="location.role === 'new_destination'"
                                                    class="inline-flex items-center px-2 py-0.5 rounded text-xs font-medium bg-green-100 text-green-800"
                                                >
                                                    Receiver
                                                </span>
                                                <span
                                                    v-else-if="location.role === 'existing_source'"
                                                    class="inline-flex items-center px-2 py-0.5 rounded text-xs font-medium bg-blue-100 text-blue-800"
                                                >
                                                    Already Sender
                                                </span>
                                                <span
                                                    v-else-if="location.role === 'existing_destination'"
                                                    class="inline-flex items-center px-2 py-0.5 rounded text-xs font-medium bg-purple-100 text-purple-800"
                                                >
                                                    Already Receiver
                                                </span>
                                            </div>
                                            <p class="mt-1 text-sm text-gray-600">
                                                {{ getRoleDescription(location.role) }}
                                            </p>
                                        </div>
                                        <svg class="h-5 w-5 text-gray-400 group-hover:text-link flex-shrink-0 ml-3" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 5l7 7-7 7" />
                                        </svg>
                                    </div>
                                </Link>
                            </div>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    </GuestLayout>
</template>

