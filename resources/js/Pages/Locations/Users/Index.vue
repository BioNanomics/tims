<script setup lang="ts">
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import { Head, Link, router, useForm } from '@inertiajs/vue3';
import PrimaryButton from '@/Components/PrimaryButton.vue';
import DangerButton from '@/Components/DangerButton.vue';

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
}

interface Can {
    manageUsers: boolean;
    transferOwnership: boolean;
}

defineProps<{
    location: Location;
    users: User[];
    can: Can;
}>();

const roleLabels: Record<string, string> = {
    owner: 'Owner',
    co_owner: 'Co-Owner',
    admin: 'Admin',
    inventory_manager: 'Inventory Manager',
    member: 'Member',
};

const roleColors: Record<string, string> = {
    owner: 'bg-purple-100 text-purple-800',
    co_owner: 'bg-blue-100 text-blue-800',
    admin: 'bg-green-100 text-green-800',
    inventory_manager: 'bg-yellow-100 text-yellow-800',
    member: 'bg-gray-100 text-gray-800',
};

const removeUser = (locationId: number, userId: number) => {
    if (confirm('Are you sure you want to remove this user from the location?')) {
        router.delete(route('locations.users.destroy', { location: locationId, user: userId }));
    }
};
</script>

<template>
    <Head :title="`${location.name} - Members`" />

    <AuthenticatedLayout>
        <template #header>
            <div class="flex items-center justify-between">
                <div class="flex items-center gap-4">
                    <Link :href="route('locations.show', location.id)" class="text-gray-500 hover:text-gray-700">
                        <svg class="h-5 w-5" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M15 19l-7-7 7-7" />
                        </svg>
                    </Link>
                    <h2 class="text-xl font-semibold leading-tight text-gray-800">
                        {{ location.name }} - Members
                    </h2>
                </div>
                <Link v-if="can.manageUsers" :href="route('locations.users.create', location.id)">
                    <PrimaryButton>Add Member</PrimaryButton>
                </Link>
            </div>
        </template>

        <div class="py-12">
            <div class="mx-auto max-w-4xl sm:px-6 lg:px-8">
                <div class="overflow-hidden bg-white shadow-sm sm:rounded-lg">
                    <ul class="divide-y divide-gray-200">
                        <li v-for="user in users" :key="user.id" class="p-4 flex items-center justify-between">
                            <div class="flex items-center">
                                <img :src="user.avatar_url" :alt="user.name" class="h-10 w-10 rounded-full" />
                                <div class="ml-3">
                                    <p class="text-sm font-medium text-gray-900">{{ user.name }}</p>
                                    <p class="text-sm text-gray-500">{{ user.email }}</p>
                                </div>
                            </div>
                            <div class="flex items-center gap-3">
                                <span :class="['inline-flex items-center rounded-full px-2.5 py-0.5 text-xs font-medium', roleColors[user.role]]">
                                    {{ roleLabels[user.role] }}
                                </span>
                                <DangerButton
                                    v-if="can.manageUsers && user.role !== 'owner'"
                                    @click="removeUser(location.id, user.id)"
                                    class="text-xs"
                                >
                                    Remove
                                </DangerButton>
                            </div>
                        </li>
                    </ul>
                </div>
            </div>
        </div>
    </AuthenticatedLayout>
</template>

