<script setup lang="ts">
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import { Head, useForm } from '@inertiajs/vue3';
import { ref } from 'vue';
import PrimaryButton from '@/Components/PrimaryButton.vue';
import SecondaryButton from '@/Components/SecondaryButton.vue';
import InputLabel from '@/Components/InputLabel.vue';
import InputError from '@/Components/InputError.vue';

interface InvitingLocation {
    id: number;
    name: string;
    description: string | null;
    contact_email: string | null;
    contact_phone: string | null;
}

interface EligibleLocation {
    id: number;
    name: string;
}

const props = defineProps<{
    token: string;
    invitingLocation: InvitingLocation;
    expiresAt: string;
    isValid: boolean;
    error: string | null;
    eligibleLocations: EligibleLocation[];
}>();

const showSettingsModal = ref(false);

const form = useForm({
    requesting_location_id: props.eligibleLocations.length === 1 ? props.eligibleLocations[0].id : '',
    charge_setting: 'ask' as 'always' | 'ask' | 'never',
    allow_inventory_browsing: false,
});

const openSettingsModal = () => {
    if (!form.requesting_location_id) {
        // If no location selected yet, show validation error
        form.setError('requesting_location_id', 'Please select a location first.');
        return;
    }
    showSettingsModal.value = true;
};

const submitRequest = () => {
    form.post(route('trust-invitations.request', props.token), {
        onSuccess: () => {
            showSettingsModal.value = false;
        },
    });
};

const formatDate = (dateString: string) => {
    const date = new Date(dateString);
    return new Intl.DateTimeFormat('en-US', {
        year: 'numeric',
        month: 'long',
        day: 'numeric',
        hour: 'numeric',
        minute: '2-digit',
        hour12: true
    }).format(date);
};
</script>

<template>
    <Head :title="`Trust Invitation from ${invitingLocation.name}`" />

    <AuthenticatedLayout>
        <template #header>
            <h2 class="text-xl font-semibold leading-tight text-gray-800">
                Trust Relationship Invitation
            </h2>
        </template>

        <div class="py-12">
            <div class="mx-auto max-w-2xl sm:px-6 lg:px-8">
                <div class="overflow-hidden bg-white shadow-sm sm:rounded-lg">
                    <div class="p-6">
                        <!-- Error State -->
                        <div v-if="error" class="text-center py-8">
                            <div class="mx-auto flex h-12 w-12 items-center justify-center rounded-full bg-red-100">
                                <svg class="h-6 w-6 text-red-600" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M6 18L18 6M6 6l12 12" />
                                </svg>
                            </div>
                            <h3 class="mt-4 text-lg font-medium text-gray-900">Invitation Not Available</h3>
                            <p class="mt-2 text-sm text-gray-500">{{ error }}</p>
                        </div>

                        <!-- Valid Invitation -->
                        <div v-else>
                            <div class="text-center mb-6">
                                <div class="mx-auto flex h-12 w-12 items-center justify-center rounded-full bg-indigo-100">
                                    <svg class="h-6 w-6 text-indigo-600" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M17 20h5v-2a3 3 0 00-5.356-1.857M17 20H7m10 0v-2c0-.656-.126-1.283-.356-1.857M7 20H2v-2a3 3 0 015.356-1.857M7 20v-2c0-.656.126-1.283.356-1.857m0 0a5.002 5.002 0 019.288 0M15 7a3 3 0 11-6 0 3 3 0 016 0zm6 3a2 2 0 11-4 0 2 2 0 014 0zM7 10a2 2 0 11-4 0 2 2 0 014 0z" />
                                    </svg>
                                </div>
                                <h3 class="mt-4 text-lg font-medium text-gray-900">
                                    {{ invitingLocation.name }} invites you to establish a trust relationship
                                </h3>
                            </div>

                            <!-- Location Details -->
                            <div class="bg-gray-50 rounded-lg p-4 mb-6">
                                <h4 class="text-sm font-medium text-gray-700 mb-3">About {{ invitingLocation.name }}</h4>
                                <dl class="space-y-2 text-sm">
                                    <div v-if="invitingLocation.description">
                                        <dt class="text-gray-500">Description</dt>
                                        <dd class="text-gray-900">{{ invitingLocation.description }}</dd>
                                    </div>
                                    <div v-if="invitingLocation.contact_email">
                                        <dt class="text-gray-500">Contact Email</dt>
                                        <dd class="text-gray-900">{{ invitingLocation.contact_email }}</dd>
                                    </div>
                                    <div v-if="invitingLocation.contact_phone">
                                        <dt class="text-gray-500">Contact Phone</dt>
                                        <dd class="text-gray-900">{{ invitingLocation.contact_phone }}</dd>
                                    </div>
                                </dl>
                            </div>

                            <p class="text-xs text-gray-500 mb-6 text-center">
                                This invitation expires on {{ formatDate(expiresAt) }}
                            </p>

                            <!-- No Eligible Locations -->
                            <div v-if="eligibleLocations.length === 0" class="text-center py-4">
                                <p class="text-sm text-gray-500">
                                    You don't have any locations that can establish a trust relationship with {{ invitingLocation.name }}.
                                    You may need owner or co-owner permissions on a location.
                                </p>
                            </div>

                            <!-- Request Form -->
                            <div v-else class="space-y-4">
                                <div v-if="eligibleLocations.length > 1">
                                    <InputLabel for="requesting_location_id" value="Select your location" />
                                    <select
                                        id="requesting_location_id"
                                        v-model="form.requesting_location_id"
                                        class="mt-1 block w-full rounded-md border-gray-300 shadow-sm focus:border-indigo-500 focus:ring-indigo-500"
                                    >
                                        <option value="">Choose a location...</option>
                                        <option v-for="loc in eligibleLocations" :key="loc.id" :value="loc.id">
                                            {{ loc.name }}
                                        </option>
                                    </select>
                                    <InputError :message="form.errors.requesting_location_id" class="mt-2" />
                                </div>
                                <div v-else class="text-center text-sm text-gray-600 mb-4">
                                    Requesting as: <strong>{{ eligibleLocations[0].name }}</strong>
                                </div>

                                <div class="flex justify-center gap-3">
                                    <PrimaryButton @click="openSettingsModal" :disabled="!form.requesting_location_id">
                                        Request Trust Relationship
                                    </PrimaryButton>
                                </div>
                            </div>
                        </div>
                    </div>
                </div>
            </div>
        </div>

        <!-- Trust Settings Modal -->
        <div v-if="showSettingsModal" class="fixed inset-0 z-50 overflow-y-auto">
            <div class="flex min-h-screen items-center justify-center p-4">
                <div class="fixed inset-0 bg-gray-500 bg-opacity-75" @click="showSettingsModal = false"></div>
                <div class="relative bg-white rounded-lg shadow-xl max-w-md w-full p-6">
                    <h3 class="text-lg font-medium text-gray-900 mb-4">Configure Trust Relationship Settings</h3>
                    <p class="text-sm text-gray-500 mb-6">
                        Configure how your location will handle transfers with {{ invitingLocation.name }}.
                    </p>

                    <form @submit.prevent="submitRequest" class="space-y-6">
                        <!-- Charge Setting -->
                        <div>
                            <InputLabel value="Charge Setting" class="text-sm font-medium text-gray-700" />
                            <p class="text-xs text-gray-500 mb-2">
                                When you send items to {{ invitingLocation.name }}, how should charges be handled?
                            </p>
                            <div class="space-y-2">
                                <label class="flex items-center">
                                    <input
                                        type="radio"
                                        v-model="form.charge_setting"
                                        value="always"
                                        class="mr-2 text-indigo-600 focus:ring-indigo-500"
                                    />
                                    <span class="text-sm text-gray-700">Always charge</span>
                                </label>
                                <label class="flex items-center">
                                    <input
                                        type="radio"
                                        v-model="form.charge_setting"
                                        value="ask"
                                        class="mr-2 text-indigo-600 focus:ring-indigo-500"
                                    />
                                    <span class="text-sm text-gray-700">Ask each time</span>
                                </label>
                                <label class="flex items-center">
                                    <input
                                        type="radio"
                                        v-model="form.charge_setting"
                                        value="never"
                                        class="mr-2 text-indigo-600 focus:ring-indigo-500"
                                    />
                                    <span class="text-sm text-gray-700">Never charge</span>
                                </label>
                            </div>
                            <InputError :message="form.errors.charge_setting" class="mt-2" />
                        </div>

                        <!-- Allow Inventory Browsing Setting -->
                        <div>
                            <label class="flex items-start">
                                <input
                                    type="checkbox"
                                    v-model="form.allow_inventory_browsing"
                                    class="mt-1 mr-3 rounded text-indigo-600 focus:ring-indigo-500"
                                />
                                <div>
                                    <span class="text-sm font-medium text-gray-700">Allow Inventory Browsing</span>
                                    <p class="text-xs text-gray-500">
                                        Allow {{ invitingLocation.name }} to browse your inventory in read-only mode. They will be able to view your items but cannot modify them.
                                    </p>
                                </div>
                            </label>
                            <InputError :message="form.errors.allow_inventory_browsing" class="mt-2" />
                        </div>

                        <div class="flex justify-end gap-3 pt-4 border-t">
                            <SecondaryButton @click="showSettingsModal = false">Cancel</SecondaryButton>
                            <PrimaryButton :disabled="form.processing">
                                Submit Request
                            </PrimaryButton>
                        </div>
                    </form>
                </div>
            </div>
        </div>
    </AuthenticatedLayout>
</template>

