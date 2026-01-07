<script setup lang="ts">
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import { Head, useForm } from '@inertiajs/vue3';
import PrimaryButton from '@/Components/PrimaryButton.vue';
import InputLabel from '@/Components/InputLabel.vue';

interface Location {
    id: number;
    name: string;
    description: string | null;
    has_pending_request: boolean;
}

defineProps<{
    browseableLocations: Location[];
}>();

const requestAccess = (locationId: number) => {
    const form = useForm({
        message: '',
    });

    const message = prompt('Optional: Add a message to your access request');
    if (message !== null) {
        form.message = message;
        form.post(route('locations.access-requests.store', locationId));
    }
};
</script>

<template>
    <Head title="Browse Locations" />

    <AuthenticatedLayout>
        <template #header>
            <h2 class="text-xl font-semibold leading-tight text-gray-800">
                Browse Locations
            </h2>
        </template>

        <div class="py-12">
            <div class="mx-auto max-w-7xl sm:px-6 lg:px-8">
                <div v-if="browseableLocations.length === 0" class="overflow-hidden bg-white shadow-sm sm:rounded-lg">
                    <div class="p-6 text-center text-gray-500">
                        No locations available to join.
                    </div>
                </div>

                <div v-else class="grid gap-6 md:grid-cols-2 lg:grid-cols-3">
                    <div
                        v-for="location in browseableLocations"
                        :key="location.id"
                        class="overflow-hidden bg-white shadow-sm sm:rounded-lg"
                    >
                        <div class="p-6">
                            <h3 class="text-lg font-semibold text-gray-900">
                                {{ location.name }}
                            </h3>
                            <p v-if="location.description" class="mt-2 text-sm text-gray-600 line-clamp-3">
                                {{ location.description }}
                            </p>
                            <div class="mt-4">
                                <PrimaryButton
                                    v-if="!location.has_pending_request"
                                    @click="requestAccess(location.id)"
                                    class="w-full"
                                >
                                    Request Access
                                </PrimaryButton>
                                <div v-else class="text-center text-sm text-gray-500">
                                    Request Pending
                                </div>
                            </div>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    </AuthenticatedLayout>
</template>

