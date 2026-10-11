<script setup lang="ts">
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import { Head, Link, router } from '@inertiajs/vue3';
import { formatDate } from '@/Utils/dateUtils';

interface Location {
    id: number;
    name: string;
    description: string | null;
}

interface TrustRelationship {
    id: number;
    requester_location_id: number;
    requested_location_id: number;
    status: 'pending' | 'approved' | 'rejected' | 'revoked';
    requested_at: string;
    requester_location?: Location;
}

const props = defineProps<{
    location: Location;
    pendingRequests: TrustRelationship[];
    can: {
        manageTrustRelationshipLifecycle: boolean;
    };
}>();

const approve = (trustRelationshipId: number) => {
    router.patch(route('trust-relationships.approve', trustRelationshipId));
};

const reject = (trustRelationshipId: number) => {
    if (confirm('Are you sure you want to reject this trust request?')) {
        router.patch(route('trust-relationships.reject', trustRelationshipId));
    }
};
</script>

<template>
    <Head :title="`Pending Trust Requests - ${location.name}`" />

    <AuthenticatedLayout>
        <template #header>
            <div class="flex items-center justify-between">
                <h2 class="text-xl font-semibold leading-tight text-gray-800">
                    Pending Trust Requests - {{ location.name }}
                </h2>
                <Link
                    :href="route('locations.trust-relationships.index', location.id)"
                    class="rounded-md border border-gray-300 bg-surface px-4 py-2 text-sm font-semibold text-gray-700 shadow-sm hover:bg-gray-50"
                >
                    Back to Trust Relationships
                </Link>
            </div>
        </template>

        <div class="py-12">
            <div class="mx-auto max-w-7xl sm:px-6 lg:px-8">
                <div class="overflow-hidden bg-surface shadow-sm sm:rounded-lg">
                    <div class="p-6">
                        <div v-if="pendingRequests.length === 0" class="text-center text-gray-500">
                            No pending trust requests.
                        </div>
                        <div v-else class="space-y-4">
                            <div
                                v-for="request in pendingRequests"
                                :key="request.id"
                                class="rounded-lg border border-gray-200 p-4"
                            >
                                <div class="mb-4">
                                    <h4 class="font-semibold text-gray-900">
                                        {{ request.requester_location?.name }}
                                    </h4>
                                    <p class="text-sm text-gray-500">
                                        {{ request.requester_location?.description }}
                                    </p>
                                    <p class="mt-1 text-xs text-gray-500">
                                        Requested: {{ formatDate(request.requested_at, 'short') }}
                                    </p>
                                </div>

                                <!-- Desktop Action Buttons (hidden on mobile) -->
                                <div v-if="can.manageTrustRelationshipLifecycle" class="hidden md:flex gap-2">
                                    <button
                                        @click="approve(request.id)"
                                        class="rounded-md bg-green-600 px-4 py-2 min-h-[44px] text-sm font-semibold text-white shadow-sm hover:bg-green-700 dark:hover:bg-green-600 active:bg-green-600"
                                    >
                                        Approve
                                    </button>
                                    <button
                                        @click="reject(request.id)"
                                        class="rounded-md bg-red-600 px-4 py-2 min-h-[44px] text-sm font-semibold text-white shadow-sm hover:bg-red-700 dark:hover:bg-red-600 active:bg-red-600"
                                    >
                                        Reject
                                    </button>
                                </div>

                                <!-- Mobile Action Buttons (visible only on mobile) -->
                                <div v-if="can.manageTrustRelationshipLifecycle" class="md:hidden flex flex-col gap-2">
                                    <button
                                        @click="approve(request.id)"
                                        class="w-full rounded-md bg-green-600 px-4 py-2 min-h-[44px] text-sm font-semibold text-white shadow-sm hover:bg-green-700 dark:hover:bg-green-600 active:bg-green-600"
                                    >
                                        Approve
                                    </button>
                                    <button
                                        @click="reject(request.id)"
                                        class="w-full rounded-md bg-red-600 px-4 py-2 min-h-[44px] text-sm font-semibold text-white shadow-sm hover:bg-red-700 dark:hover:bg-red-600 active:bg-red-600"
                                    >
                                        Reject
                                    </button>
                                </div>
                            </div>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    </AuthenticatedLayout>
</template>

