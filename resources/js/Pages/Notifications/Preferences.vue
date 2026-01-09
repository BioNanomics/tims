<script setup lang="ts">
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import { Head, useForm } from '@inertiajs/vue3';
import PrimaryButton from '@/Components/PrimaryButton.vue';
import Checkbox from '@/Components/Checkbox.vue';

interface NotificationType {
    type: string;
    label: string;
    description: string;
    email_enabled: boolean;
    in_app_enabled: boolean;
}

const props = defineProps<{
    availableNotifications: NotificationType[];
    hasEligibleNotifications: boolean;
}>();

// Build initial preferences object from available notifications
const initialPreferences: Record<string, boolean> = {};
props.availableNotifications.forEach(notification => {
    initialPreferences[`${notification.type}_email`] = notification.email_enabled;
    initialPreferences[`${notification.type}_app`] = notification.in_app_enabled;
});

const form = useForm({
    preferences: initialPreferences,
});

const submit = () => {
    form.patch(route('notification-preferences.update'));
};
</script>

<template>
    <Head title="Notification Preferences" />
    <AuthenticatedLayout>
        <template #header>
            <h2 class="text-xl font-semibold leading-tight text-gray-800">Notification Preferences</h2>
        </template>
        <div class="py-12">
            <div class="mx-auto max-w-7xl sm:px-6 lg:px-8">
                <div class="overflow-hidden bg-white shadow-sm sm:rounded-lg">
                    <!-- No eligible notifications message -->
                    <div v-if="!hasEligibleNotifications" class="p-6">
                        <div class="rounded-md bg-blue-50 p-4">
                            <div class="flex">
                                <div class="flex-shrink-0">
                                    <svg class="h-5 w-5 text-blue-400" viewBox="0 0 20 20" fill="currentColor">
                                        <path fill-rule="evenodd" d="M18 10a8 8 0 11-16 0 8 8 0 0116 0zm-7-4a1 1 0 11-2 0 1 1 0 012 0zM9 9a1 1 0 000 2v3a1 1 0 001 1h1a1 1 0 100-2v-3a1 1 0 00-1-1H9z" clip-rule="evenodd" />
                                    </svg>
                                </div>
                                <div class="ml-3 flex-1">
                                    <h3 class="text-sm font-medium text-blue-800">No Notification Preferences Available</h3>
                                    <div class="mt-2 text-sm text-blue-700">
                                        <p>Notification preferences are based on your current roles and permissions across your locations.</p>
                                        <p class="mt-2">You currently don't have any roles that receive configurable notifications. If you believe this is incorrect, please contact a location administrator.</p>
                                    </div>
                                </div>
                            </div>
                        </div>
                    </div>

                    <!-- Notification preferences form -->
                    <form v-else @submit.prevent="submit" class="p-6">
                        <div class="mb-6">
                            <p class="text-sm text-gray-600">
                                Configure which notifications you'd like to receive based on your current roles and permissions.
                                These preferences apply globally across all your locations.
                            </p>
                        </div>

                        <div class="space-y-8">
                            <!-- Email Notifications Section -->
                            <div>
                                <h3 class="text-lg font-medium text-gray-900 mb-4">Email Notifications</h3>
                                <div class="space-y-4">
                                    <div
                                        v-for="notification in availableNotifications"
                                        :key="`${notification.type}_email`"
                                        class="flex items-start"
                                    >
                                        <div class="flex items-center h-5">
                                            <Checkbox
                                                :id="`${notification.type}_email`"
                                                v-model:checked="form.preferences[`${notification.type}_email`]"
                                            />
                                        </div>
                                        <div class="ml-3">
                                            <label
                                                :for="`${notification.type}_email`"
                                                class="font-medium text-sm text-gray-700 cursor-pointer"
                                            >
                                                {{ notification.label }}
                                            </label>
                                            <p class="text-xs text-gray-500 mt-1">
                                                {{ notification.description }}
                                            </p>
                                        </div>
                                    </div>
                                </div>
                            </div>

                            <!-- In-App Notifications Section -->
                            <div>
                                <h3 class="text-lg font-medium text-gray-900 mb-4">In-App Notifications</h3>
                                <div class="space-y-4">
                                    <div
                                        v-for="notification in availableNotifications"
                                        :key="`${notification.type}_app`"
                                        class="flex items-start"
                                    >
                                        <div class="flex items-center h-5">
                                            <Checkbox
                                                :id="`${notification.type}_app`"
                                                v-model:checked="form.preferences[`${notification.type}_app`]"
                                            />
                                        </div>
                                        <div class="ml-3">
                                            <label
                                                :for="`${notification.type}_app`"
                                                class="font-medium text-sm text-gray-700 cursor-pointer"
                                            >
                                                {{ notification.label }}
                                            </label>
                                            <p class="text-xs text-gray-500 mt-1">
                                                {{ notification.description }}
                                            </p>
                                        </div>
                                    </div>
                                </div>
                            </div>

                            <!-- Save Button -->
                            <div class="pt-4 border-t border-gray-200">
                                <PrimaryButton :disabled="form.processing">
                                    Save Preferences
                                </PrimaryButton>
                            </div>
                        </div>
                    </form>
                </div>
            </div>
        </div>
    </AuthenticatedLayout>
</template>

