<script setup lang="ts">
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import { Head, router } from '@inertiajs/vue3';
import PrimaryButton from '@/Components/PrimaryButton.vue';
import SecondaryButton from '@/Components/SecondaryButton.vue';

interface Location {
    id: number;
    name: string;
    description: string | null;
}

const props = defineProps<{
    location: Location;
    token: string;
    role: string;
}>();

const roleLabels: Record<string, string> = {
    owner: 'Owner',
    co_owner: 'Co-Owner',
    admin: 'Admin',
    inventory_manager: 'Inventory Manager',
    member: 'Member',
};

const joinLocation = () => {
    router.post(route('locations.join', props.token));
};

const cancel = () => {
    router.visit(route('dashboard'));
};
</script>

<template>
    <Head :title="`Join ${location.name}`" />

    <AuthenticatedLayout>
        <div class="py-12">
            <div class="mx-auto max-w-lg sm:px-6 lg:px-8">
                <div class="overflow-hidden bg-surface shadow-sm sm:rounded-lg">
                    <div class="p-6">
                        <div class="text-center">
                            <div class="mx-auto flex h-12 w-12 items-center justify-center rounded-full bg-indigo-100">
                                <svg class="h-6 w-6 text-indigo-600" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M17.657 16.657L13.414 20.9a1.998 1.998 0 01-2.827 0l-4.244-4.243a8 8 0 1111.314 0z" />
                                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M15 11a3 3 0 11-6 0 3 3 0 016 0z" />
                                </svg>
                            </div>
                            <h2 class="mt-4 text-xl font-semibold text-gray-900">
                                Join {{ location.name }}
                            </h2>
                            <p v-if="location.description" class="mt-2 text-sm text-gray-500">
                                {{ location.description }}
                            </p>
                            <p class="mt-4 text-sm text-gray-600">
                                You've been invited to join this location as a
                                <span class="font-medium text-indigo-600">{{ roleLabels[role] }}</span>.
                            </p>
                        </div>

                        <div class="mt-8 flex justify-center gap-4">
                            <SecondaryButton @click="cancel">
                                Cancel
                            </SecondaryButton>
                            <PrimaryButton @click="joinLocation">
                                Join Location
                            </PrimaryButton>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    </AuthenticatedLayout>
</template>

