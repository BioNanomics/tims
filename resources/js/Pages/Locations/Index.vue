<script setup lang="ts">
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import { Head, Link } from '@inertiajs/vue3';
import { computed } from 'vue';
import PrimaryButton from '@/Components/PrimaryButton.vue';

interface Location {
    id: number;
    name: string;
    description: string | null;
    role: string | null;
    users_count: number | null;
    created_at: string | null;
    /** The user is suspended here: shown locked, without team data. */
    suspended?: boolean;
}

const props = defineProps<{
    userLocations: Location[];
    isGlobalAdmin?: boolean;
}>();

const activeLocations = computed(() => props.userLocations.filter((location) => !location.suspended));
const suspendedLocations = computed(() => props.userLocations.filter((location) => location.suspended));

const roleLabels: Record<string, string> = {
    admin: 'Admin',
    inventory_manager: 'Inventory Manager',
    member: 'Member',
    system_admin: 'System Admin',
};

const roleColors: Record<string, string> = {
    admin: 'bg-green-100 text-green-800',
    inventory_manager: 'bg-yellow-100 text-yellow-800',
    member: 'bg-gray-100 text-gray-800',
    system_admin: 'bg-brand-100 text-brand-800',
};
</script>

<template>
    <Head title="Locations" />

    <AuthenticatedLayout>
        <template #header>
            <div class="flex items-center justify-between">
                <h2 class="text-xl font-semibold leading-tight text-gray-800">
                    Locations
                </h2>
                <Link :href="route('locations.create')">
                    <PrimaryButton>Create Location</PrimaryButton>
                </Link>
            </div>
        </template>

        <div class="py-12">
            <div class="mx-auto max-w-7xl sm:px-6 lg:px-8">
                <div v-if="userLocations.length === 0" class="overflow-hidden bg-surface shadow-sm sm:rounded-lg">
                    <div class="p-6 text-center text-gray-500">
                        <p class="mb-4">You don't have any locations yet.</p>
                        <Link :href="route('locations.create')">
                            <PrimaryButton>Create Your First Location</PrimaryButton>
                        </Link>
                    </div>
                </div>

                <div v-else-if="activeLocations.length > 0" class="grid gap-6 md:grid-cols-2 lg:grid-cols-3">
                    <Link
                        v-for="location in activeLocations"
                        :key="location.id"
                        :href="route('locations.show', location.id)"
                        class="block overflow-hidden bg-surface shadow-sm sm:rounded-lg hover:shadow-md transition-shadow"
                    >
                        <div class="p-6">
                            <div class="flex items-start justify-between">
                                <h3 class="text-lg font-semibold text-gray-900">
                                    {{ location.name }}
                                </h3>
                                <span
                                    v-if="location.role"
                                    :class="[
                                        'inline-flex items-center rounded-full px-2.5 py-0.5 text-xs font-medium',
                                        roleColors[location.role]
                                    ]"
                                >
                                    {{ roleLabels[location.role] }}
                                </span>
                            </div>
                            <p v-if="location.description" class="mt-2 text-sm text-gray-600 line-clamp-2">
                                {{ location.description }}
                            </p>
                            <div class="mt-4 flex items-center text-sm text-gray-500">
                                <svg class="mr-1.5 h-4 w-4" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M17 20h5v-2a3 3 0 00-5.356-1.857M17 20H7m10 0v-2c0-.656-.126-1.283-.356-1.857M7 20H2v-2a3 3 0 015.356-1.857M7 20v-2c0-.656.126-1.283.356-1.857m0 0a5.002 5.002 0 019.288 0M15 7a3 3 0 11-6 0 3 3 0 016 0zm6 3a2 2 0 11-4 0 2 2 0 014 0zM7 10a2 2 0 11-4 0 2 2 0 014 0z" />
                                </svg>
                                {{ location.users_count }} {{ location.users_count === 1 ? 'member' : 'members' }}
                            </div>
                        </div>
                    </Link>
                </div>

                <div v-if="suspendedLocations.length > 0" :class="{ 'mt-10': activeLocations.length > 0 }">
                    <h3 class="mb-3 text-sm font-medium text-gray-500">Suspended</h3>
                    <div class="grid gap-6 md:grid-cols-2 lg:grid-cols-3">
                        <div
                            v-for="location in suspendedLocations"
                            :key="location.id"
                            class="overflow-hidden bg-surface opacity-75 shadow-sm sm:rounded-lg"
                            data-testid="suspended-location"
                        >
                            <div class="p-6">
                                <div class="flex items-start justify-between">
                                    <h3 class="text-lg font-semibold text-gray-900">
                                        {{ location.name }}
                                    </h3>
                                    <span class="inline-flex items-center rounded-full bg-red-100 px-2.5 py-0.5 text-xs font-medium text-red-800">
                                        Suspended
                                    </span>
                                </div>
                                <p class="mt-2 text-sm text-gray-600">
                                    Your access has been suspended. Contact a location admin to restore it.
                                </p>
                            </div>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    </AuthenticatedLayout>
</template>

