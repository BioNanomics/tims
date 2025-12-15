<script setup lang="ts">
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import { Head, router } from '@inertiajs/vue3';
import PrimaryButton from '@/Components/PrimaryButton.vue';

defineProps<{
    notifications: any;
}>();

const markAsRead = (id: string) => {
    router.patch(route('notifications.read', id));
};

const markAllAsRead = () => {
    router.post(route('notifications.read-all'));
};
</script>

<template>
    <Head title="Notifications" />
    <AuthenticatedLayout>
        <template #header>
            <div class="flex items-center justify-between">
                <h2 class="text-xl font-semibold leading-tight text-gray-800">Notifications</h2>
                <PrimaryButton @click="markAllAsRead" type="button">Mark All as Read</PrimaryButton>
            </div>
        </template>
        <div class="py-12">
            <div class="mx-auto max-w-7xl sm:px-6 lg:px-8">
                <div class="overflow-hidden bg-white shadow-sm sm:rounded-lg">
                    <div class="p-6">
                        <div v-if="notifications.data.length === 0" class="text-center py-12">
                            <p class="text-gray-500">No notifications</p>
                        </div>
                        <div v-else class="space-y-4">
                            <div v-for="notification in notifications.data" :key="notification.id" class="border rounded-lg p-4">
                                <div class="flex items-start justify-between">
                                    <div>
                                        <p class="font-medium">{{ notification.data.title || 'Notification' }}</p>
                                        <p class="text-sm text-gray-600 mt-1">{{ notification.data.message || JSON.stringify(notification.data) }}</p>
                                        <p class="text-xs text-gray-400 mt-2">{{ new Date(notification.created_at).toLocaleString() }}</p>
                                    </div>
                                    <button v-if="!notification.read_at" @click="markAsRead(notification.id)" class="text-sm text-indigo-600 hover:text-indigo-900">
                                        Mark as Read
                                    </button>
                                </div>
                            </div>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    </AuthenticatedLayout>
</template>

