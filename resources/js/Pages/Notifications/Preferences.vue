<script setup lang="ts">
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import { Head, useForm } from '@inertiajs/vue3';
import PrimaryButton from '@/Components/PrimaryButton.vue';
import Checkbox from '@/Components/Checkbox.vue';

interface Preferences {
    low_stock_email: boolean;
    low_stock_app: boolean;
    transfer_request_email: boolean;
    transfer_request_app: boolean;
    checkout_overdue_email: boolean;
    checkout_overdue_app: boolean;
}

const props = defineProps<{
    preferences: Preferences;
}>();

const form = useForm({
    preferences: props.preferences,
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
                    <form @submit.prevent="submit" class="p-6">
                        <div class="space-y-6">
                            <div>
                                <h3 class="text-lg font-medium text-gray-900 mb-4">Email Notifications</h3>
                                <div class="space-y-3">
                                    <label class="flex items-center">
                                        <Checkbox v-model:checked="form.preferences.low_stock_email" />
                                        <span class="ml-2 text-sm text-gray-700">Low Stock Alerts</span>
                                    </label>
                                    <label class="flex items-center">
                                        <Checkbox v-model:checked="form.preferences.transfer_request_email" />
                                        <span class="ml-2 text-sm text-gray-700">Transfer Requests</span>
                                    </label>
                                    <label class="flex items-center">
                                        <Checkbox v-model:checked="form.preferences.checkout_overdue_email" />
                                        <span class="ml-2 text-sm text-gray-700">Overdue Checkouts</span>
                                    </label>
                                </div>
                            </div>

                            <div>
                                <h3 class="text-lg font-medium text-gray-900 mb-4">In-App Notifications</h3>
                                <div class="space-y-3">
                                    <label class="flex items-center">
                                        <Checkbox v-model:checked="form.preferences.low_stock_app" />
                                        <span class="ml-2 text-sm text-gray-700">Low Stock Alerts</span>
                                    </label>
                                    <label class="flex items-center">
                                        <Checkbox v-model:checked="form.preferences.transfer_request_app" />
                                        <span class="ml-2 text-sm text-gray-700">Transfer Requests</span>
                                    </label>
                                    <label class="flex items-center">
                                        <Checkbox v-model:checked="form.preferences.checkout_overdue_app" />
                                        <span class="ml-2 text-sm text-gray-700">Overdue Checkouts</span>
                                    </label>
                                </div>
                            </div>

                            <div class="pt-4">
                                <PrimaryButton :disabled="form.processing">Save Preferences</PrimaryButton>
                            </div>
                        </div>
                    </form>
                </div>
            </div>
        </div>
    </AuthenticatedLayout>
</template>

