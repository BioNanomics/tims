<script setup lang="ts">
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import { Head, useForm, router } from '@inertiajs/vue3';
import PrimaryButton from '@/Components/PrimaryButton.vue';
import SecondaryButton from '@/Components/SecondaryButton.vue';
import Checkbox from '@/Components/Checkbox.vue';
import { ref, computed } from 'vue';

interface NotificationType {
    type: string;
    label: string;
    description: string;
    email_enabled: boolean;
    in_app_enabled: boolean;
    has_email_override?: boolean;
    has_in_app_override?: boolean;
    global_email_enabled?: boolean;
    global_in_app_enabled?: boolean;
}

interface UserLocation {
    id: number;
    name: string;
}

const props = defineProps<{
    availableNotifications: NotificationType[];
    hasEligibleNotifications: boolean;
    userLocations: UserLocation[];
    selectedLocationId: number | null;
}>();

// Build initial preferences object from available notifications
const initialPreferences: Record<string, boolean> = {};
props.availableNotifications.forEach(notification => {
    initialPreferences[`${notification.type}_email`] = notification.email_enabled;
    initialPreferences[`${notification.type}_app`] = notification.in_app_enabled;
});

const form = useForm({
    preferences: initialPreferences,
    location_id: props.selectedLocationId,
});

const isGlobalView = computed(() => props.selectedLocationId === null);
const hasMultipleLocations = computed(() => props.userLocations.length > 1);

const switchToLocation = (locationId: number | null) => {
    const url = locationId
        ? route('notification-preferences.index', { location_id: locationId })
        : route('notification-preferences.index');
    router.get(url);
};

const submit = () => {
    form.patch(route('notification-preferences.update'));
};

const resetToGlobalDefaults = () => {
    if (confirm('Are you sure you want to reset all location-specific preferences to global defaults?')) {
        router.delete(route('notification-preferences.destroy'), {
            data: { location_id: props.selectedLocationId },
            preserveScroll: true,
            onSuccess: () => {
                // Update form state to match global defaults
                props.availableNotifications.forEach(notification => {
                    form.preferences[`${notification.type}_email`] = notification.email_enabled;
                    form.preferences[`${notification.type}_app`] = notification.in_app_enabled;
                });
            },
        });
    }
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
                <div class="overflow-hidden bg-surface shadow-sm sm:rounded-lg">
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
                    <div v-else>
                        <!-- Location Tabs (only show if user has multiple locations) -->
                        <div v-if="hasMultipleLocations">
                            <!-- Mobile Dropdown -->
                            <div class="md:hidden px-4 pt-4">
                                <label for="location-select" class="sr-only">Select location</label>
                                <select
                                    id="location-select"
                                    :value="selectedLocationId ?? 'global'"
                                    @change="(e) => switchToLocation((e.target as HTMLSelectElement).value === 'global' ? null : parseInt((e.target as HTMLSelectElement).value))"
                                    class="block w-full rounded-md border-gray-300 py-3 pl-3 pr-10 text-base focus:border-indigo-500 focus:outline-none focus:ring-indigo-500 min-h-[44px]"
                                >
                                    <option value="global">Global Defaults</option>
                                    <option v-for="location in userLocations" :key="location.id" :value="location.id">
                                        {{ location.name }}
                                    </option>
                                </select>
                            </div>

                            <!-- Desktop Tabs -->
                            <div class="hidden md:block border-b border-gray-200">
                                <nav class="-mb-px flex space-x-8 px-6">
                                    <button
                                        type="button"
                                        @click="switchToLocation(null)"
                                        :class="[
                                            isGlobalView
                                                ? 'border-indigo-500 text-indigo-600'
                                                : 'border-transparent text-gray-500 hover:border-gray-300 hover:text-gray-700',
                                            'whitespace-nowrap border-b-2 py-4 px-1 text-sm font-medium'
                                        ]"
                                    >
                                        Global Defaults
                                    </button>
                                    <button
                                        v-for="location in userLocations"
                                        :key="location.id"
                                        type="button"
                                        @click="switchToLocation(location.id)"
                                        :class="[
                                            selectedLocationId === location.id
                                                ? 'border-indigo-500 text-indigo-600'
                                                : 'border-transparent text-gray-500 hover:border-gray-300 hover:text-gray-700',
                                            'whitespace-nowrap border-b-2 py-4 px-1 text-sm font-medium'
                                        ]"
                                    >
                                        {{ location.name }}
                                    </button>
                                </nav>
                            </div>
                        </div>

                        <form @submit.prevent="submit" class="p-6">
                        <div class="mb-6">
                            <p v-if="isGlobalView" class="text-sm text-gray-600">
                                Configure your default notification preferences. These apply to all locations unless you set location-specific overrides.
                            </p>
                            <p v-else class="text-sm text-gray-600">
                                Configure notification preferences for this specific location. These will override your global defaults.
                            </p>

                            <!-- Info banner for location-specific view -->
                            <div v-if="!isGlobalView" class="mt-4 rounded-md bg-blue-50 p-4">
                                <div class="flex">
                                    <div class="flex-shrink-0">
                                        <svg class="h-5 w-5 text-blue-400" viewBox="0 0 20 20" fill="currentColor">
                                            <path fill-rule="evenodd" d="M18 10a8 8 0 11-16 0 8 8 0 0116 0zm-7-4a1 1 0 11-2 0 1 1 0 012 0zM9 9a1 1 0 000 2v3a1 1 0 001 1h1a1 1 0 100-2v-3a1 1 0 00-1-1H9z" clip-rule="evenodd" />
                                        </svg>
                                    </div>
                                    <div class="ml-3 flex-1">
                                        <p class="text-sm text-blue-700">
                                            Preferences marked with a badge are using location-specific settings. Others inherit from your global defaults.
                                        </p>
                                    </div>
                                </div>
                            </div>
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
                                        <div class="ml-3 flex-1">
                                            <div class="flex items-center gap-2">
                                                <label
                                                    :for="`${notification.type}_email`"
                                                    class="font-medium text-sm text-gray-700 cursor-pointer"
                                                >
                                                    {{ notification.label }}
                                                </label>
                                                <!-- Location override badge -->
                                                <span
                                                    v-if="!isGlobalView && notification.has_email_override"
                                                    class="inline-flex items-center px-2 py-0.5 rounded text-xs font-medium bg-indigo-100 text-indigo-800"
                                                >
                                                    Location-specific
                                                </span>
                                                <!-- Using global default indicator -->
                                                <span
                                                    v-else-if="!isGlobalView && !notification.has_email_override"
                                                    class="inline-flex items-center px-2 py-0.5 rounded text-xs font-medium bg-gray-100 text-gray-600"
                                                    :title="`Using global default: ${notification.global_email_enabled ? 'Enabled' : 'Disabled'}`"
                                                >
                                                    Using global
                                                </span>
                                            </div>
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
                                        <div class="ml-3 flex-1">
                                            <div class="flex items-center gap-2">
                                                <label
                                                    :for="`${notification.type}_app`"
                                                    class="font-medium text-sm text-gray-700 cursor-pointer"
                                                >
                                                    {{ notification.label }}
                                                </label>
                                                <!-- Location override badge -->
                                                <span
                                                    v-if="!isGlobalView && notification.has_in_app_override"
                                                    class="inline-flex items-center px-2 py-0.5 rounded text-xs font-medium bg-indigo-100 text-indigo-800"
                                                >
                                                    Location-specific
                                                </span>
                                                <!-- Using global default indicator -->
                                                <span
                                                    v-else-if="!isGlobalView && !notification.has_in_app_override"
                                                    class="inline-flex items-center px-2 py-0.5 rounded text-xs font-medium bg-gray-100 text-gray-600"
                                                    :title="`Using global default: ${notification.global_in_app_enabled ? 'Enabled' : 'Disabled'}`"
                                                >
                                                    Using global
                                                </span>
                                            </div>
                                            <p class="text-xs text-gray-500 mt-1">
                                                {{ notification.description }}
                                            </p>
                                        </div>
                                    </div>
                                </div>
                            </div>

                            <!-- Save Button -->
                            <div class="pt-4 border-t border-gray-200">
                                <div class="flex items-center justify-between">
                                    <div class="flex gap-3">
                                        <PrimaryButton :disabled="form.processing">
                                            Save Preferences
                                        </PrimaryButton>

                                        <!-- Reset to Global Defaults button (only for location-specific views) -->
                                        <SecondaryButton
                                            v-if="!isGlobalView"
                                            type="button"
                                            @click="resetToGlobalDefaults"
                                        >
                                            Reset to Global Defaults
                                        </SecondaryButton>
                                    </div>

                                    <p v-if="form.recentlySuccessful" class="text-sm text-gray-600">
                                        Saved.
                                    </p>
                                </div>
                            </div>
                        </div>
                    </form>
                    </div>
                </div>
            </div>
        </div>
    </AuthenticatedLayout>
</template>

