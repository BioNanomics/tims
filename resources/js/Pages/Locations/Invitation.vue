<script setup lang="ts">
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import { Head, router } from '@inertiajs/vue3';
import PrimaryButton from '@/Components/PrimaryButton.vue';
import SecondaryButton from '@/Components/SecondaryButton.vue';

interface Invitation {
    id: number;
    token: string;
    role: string;
    custom_message: string | null;
    invited_by: string;
    expires_at: string;
}

interface Location {
    id: number;
    name: string;
    description: string | null;
}

const props = defineProps<{
    invitation: Invitation;
    location: Location;
}>();

const roleLabels: Record<string, string> = {
    owner: 'Owner',
    co_owner: 'Co-Owner',
    admin: 'Admin',
    inventory_manager: 'Inventory Manager',
    member: 'Member',
};

const acceptInvitation = () => {
    router.post(route('locations.invitations.accept', props.invitation.token));
};

const decline = () => {
    router.visit(route('dashboard'));
};

const formatDate = (dateString: string) => {
    return new Date(dateString).toLocaleDateString('en-US', {
        month: 'long',
        day: 'numeric',
        year: 'numeric',
    });
};
</script>

<template>
    <Head :title="`Invitation to ${location.name}`" />

    <AuthenticatedLayout>
        <div class="py-12">
            <div class="mx-auto max-w-lg sm:px-6 lg:px-8">
                <div class="overflow-hidden bg-white shadow-sm sm:rounded-lg">
                    <div class="p-6">
                        <div class="text-center">
                            <div class="mx-auto flex h-12 w-12 items-center justify-center rounded-full bg-indigo-100">
                                <svg class="h-6 w-6 text-indigo-600" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M3 8l7.89 5.26a2 2 0 002.22 0L21 8M5 19h14a2 2 0 002-2V7a2 2 0 00-2-2H5a2 2 0 00-2 2v10a2 2 0 002 2z" />
                                </svg>
                            </div>
                            <h2 class="mt-4 text-xl font-semibold text-gray-900">
                                You're Invited!
                            </h2>
                            <p class="mt-2 text-sm text-gray-600">
                                <span class="font-medium">{{ invitation.invited_by }}</span> has invited you to join
                            </p>
                            <p class="text-lg font-semibold text-indigo-600">
                                {{ location.name }}
                            </p>
                            <p v-if="location.description" class="mt-2 text-sm text-gray-500">
                                {{ location.description }}
                            </p>
                        </div>

                        <div v-if="invitation.custom_message" class="mt-6 bg-gray-50 rounded-lg p-4">
                            <p class="text-sm text-gray-500 italic">
                                "{{ invitation.custom_message }}"
                            </p>
                            <p class="mt-2 text-xs text-gray-400">
                                — {{ invitation.invited_by }}
                            </p>
                        </div>

                        <div class="mt-6 text-center">
                            <p class="text-sm text-gray-600">
                                You'll join as a
                                <span class="font-medium text-indigo-600">{{ roleLabels[invitation.role] }}</span>
                            </p>
                            <p class="mt-1 text-xs text-gray-400">
                                This invitation expires on {{ formatDate(invitation.expires_at) }}
                            </p>
                        </div>

                        <div class="mt-8 flex justify-center gap-4">
                            <SecondaryButton @click="decline">
                                Decline
                            </SecondaryButton>
                            <PrimaryButton @click="acceptInvitation">
                                Accept Invitation
                            </PrimaryButton>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    </AuthenticatedLayout>
</template>

