<script setup lang="ts">
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import { Head, Link, router } from '@inertiajs/vue3';
import PrimaryButton from '@/Components/PrimaryButton.vue';
import DangerButton from '@/Components/DangerButton.vue';

interface User {
    id: number;
    name: string;
    email: string;
    avatar_url: string;
}

interface AccessRequest {
    id: number;
    user: User;
    message: string | null;
    created_at: string;
}

interface Location {
    id: number;
    name: string;
}

defineProps<{
    location: Location;
    requests: AccessRequest[];
}>();

const approve = (requestId: number) => {
    router.patch(route('access-requests.approve', requestId));
};

const reject = (requestId: number) => {
    if (confirm('Are you sure you want to reject this access request?')) {
        router.patch(route('access-requests.reject', requestId));
    }
};
</script>

<template>
    <Head :title="`${location.name} - Access Requests`" />

    <AuthenticatedLayout>
        <template #header>
            <div class="flex items-center gap-4">
                <Link aria-label="Back to location" :href="route('locations.show', location.id)" class="text-gray-500 hover:text-gray-700">
                    <svg class="h-5 w-5" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M15 19l-7-7 7-7" />
                    </svg>
                </Link>
                <h2 class="text-xl font-semibold leading-tight text-gray-800">
                    {{ location.name }} - Access Requests
                </h2>
            </div>
        </template>

        <div class="py-12">
            <div class="mx-auto max-w-4xl sm:px-6 lg:px-8">
                <div v-if="requests.length === 0" class="overflow-hidden bg-surface shadow-sm sm:rounded-lg">
                    <div class="p-6 text-center text-gray-500">
                        No pending access requests.
                    </div>
                </div>

                <div v-else class="space-y-4">
                    <div
                        v-for="request in requests"
                        :key="request.id"
                        class="overflow-hidden bg-surface shadow-sm sm:rounded-lg"
                    >
                        <div class="p-4 sm:p-6">
                            <!-- Desktop Layout (hidden on mobile) -->
                            <div class="hidden md:block">
                                <div class="flex items-start justify-between">
                                    <div class="flex items-center">
                                        <img :src="request.user.avatar_url" :alt="request.user.name" class="h-12 w-12 rounded-full" />
                                        <div class="ml-4">
                                            <h3 class="text-lg font-medium text-gray-900">{{ request.user.name }}</h3>
                                            <p class="text-sm text-gray-500">{{ request.user.email }}</p>
                                            <p class="mt-1 text-xs text-gray-500">
                                                Requested {{ new Date(request.created_at).toLocaleDateString() }}
                                            </p>
                                        </div>
                                    </div>
                                    <div class="flex gap-2">
                                        <PrimaryButton @click="approve(request.id)" type="button" class="min-h-[44px]">
                                            Approve
                                        </PrimaryButton>
                                        <DangerButton @click="reject(request.id)" type="button" class="min-h-[44px]">
                                            Reject
                                        </DangerButton>
                                    </div>
                                </div>
                                <div v-if="request.message" class="mt-4 rounded-md bg-gray-50 p-4">
                                    <p class="text-sm text-gray-700">{{ request.message }}</p>
                                </div>
                            </div>

                            <!-- Mobile Layout (visible only on mobile) -->
                            <div class="md:hidden">
                                <!-- User Info -->
                                <div class="flex items-center mb-4">
                                    <img :src="request.user.avatar_url" :alt="request.user.name" class="h-12 w-12 rounded-full" />
                                    <div class="ml-3 flex-1">
                                        <h3 class="text-base font-semibold text-gray-900">{{ request.user.name }}</h3>
                                        <p class="text-sm text-gray-500">{{ request.user.email }}</p>
                                        <p class="mt-1 text-xs text-gray-500">
                                            Requested {{ new Date(request.created_at).toLocaleDateString() }}
                                        </p>
                                    </div>
                                </div>

                                <!-- Message (if present) -->
                                <div v-if="request.message" class="mb-4 rounded-md bg-gray-50 p-3">
                                    <p class="text-sm text-gray-700">{{ request.message }}</p>
                                </div>

                                <!-- Action Buttons -->
                                <div class="flex flex-col gap-2">
                                    <PrimaryButton @click="approve(request.id)" type="button" class="w-full justify-center min-h-[44px]">
                                        Approve
                                    </PrimaryButton>
                                    <DangerButton @click="reject(request.id)" type="button" class="w-full justify-center min-h-[44px]">
                                        Reject
                                    </DangerButton>
                                </div>
                            </div>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    </AuthenticatedLayout>
</template>

