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

const handleNotificationClick = (notification: any) => {
    // Mark as read if unread
    if (!notification.read_at) {
        router.patch(route('notifications.read', notification.id), {}, {
            preserveScroll: true,
            onSuccess: () => {
                // Navigate to the URL if it exists
                if (notification.data?.url) {
                    router.visit(notification.data.url);
                }
            }
        });
    } else {
        // Already read, just navigate
        if (notification.data?.url) {
            router.visit(notification.data.url);
        }
    }
};
</script>

<template>
    <Head title="Notifications" />
    <AuthenticatedLayout>
        <template #header>
            <div class="flex flex-col sm:flex-row sm:items-center sm:justify-between gap-3">
                <h2 class="text-xl font-semibold leading-tight text-gray-800">Notifications</h2>
                <!-- Desktop button -->
                <PrimaryButton @click="markAllAsRead" type="button" class="hidden sm:inline-flex min-h-[44px]">
                    Mark All as Read
                </PrimaryButton>
                <!-- Mobile button -->
                <PrimaryButton @click="markAllAsRead" type="button" class="sm:hidden w-full justify-center min-h-[44px]">
                    Mark All as Read
                </PrimaryButton>
            </div>
        </template>
        <div class="py-12">
            <div class="mx-auto max-w-7xl sm:px-6 lg:px-8">
                <div class="overflow-hidden bg-surface shadow-sm sm:rounded-lg">
                    <div class="p-6">
                        <div v-if="notifications.data.length === 0" class="text-center py-12">
                            <p class="text-gray-500">No notifications</p>
                        </div>
                        <div v-else class="space-y-4">
                            <div
                                v-for="notification in notifications.data"
                                :key="notification.id"
                                class="border rounded-lg overflow-hidden"
                                :class="notification.read_at ? 'bg-surface' : 'bg-blue-50 border-blue-200'"
                            >
                                <!-- Desktop Layout -->
                                <div class="hidden sm:flex items-start justify-between">
                                    <button
                                        v-if="notification.data.url"
                                        @click="handleNotificationClick(notification)"
                                        class="flex-1 text-left p-4 hover:bg-gray-50 active:bg-gray-100 transition-colors cursor-pointer"
                                    >
                                        <p class="font-medium text-gray-900">{{ notification.data.title || 'Notification' }}</p>
                                        <p class="text-sm text-gray-600 mt-1">{{ notification.data.message || JSON.stringify(notification.data) }}</p>
                                        <p class="text-xs text-gray-400 mt-2">{{ new Date(notification.created_at).toLocaleString() }}</p>
                                    </button>
                                    <div v-else class="flex-1 p-4">
                                        <p class="font-medium text-gray-900">{{ notification.data.title || 'Notification' }}</p>
                                        <p class="text-sm text-gray-600 mt-1">{{ notification.data.message || JSON.stringify(notification.data) }}</p>
                                        <p class="text-xs text-gray-400 mt-2">{{ new Date(notification.created_at).toLocaleString() }}</p>
                                    </div>
                                    <button
                                        v-if="!notification.read_at"
                                        @click="markAsRead(notification.id)"
                                        class="text-sm text-link hover:text-brand-900 ml-4 min-h-[44px] px-3"
                                    >
                                        Mark as Read
                                    </button>
                                </div>

                                <!-- Mobile Layout -->
                                <div class="sm:hidden">
                                    <button
                                        v-if="notification.data.url"
                                        @click="handleNotificationClick(notification)"
                                        class="w-full text-left p-4 hover:bg-gray-50 active:bg-gray-100 transition-colors cursor-pointer"
                                    >
                                        <p class="font-medium text-gray-900">{{ notification.data.title || 'Notification' }}</p>
                                        <p class="text-sm text-gray-600 mt-1">{{ notification.data.message || JSON.stringify(notification.data) }}</p>
                                        <p class="text-xs text-gray-400 mt-2">{{ new Date(notification.created_at).toLocaleString() }}</p>
                                    </button>
                                    <div v-else class="p-4">
                                        <p class="font-medium text-gray-900">{{ notification.data.title || 'Notification' }}</p>
                                        <p class="text-sm text-gray-600 mt-1">{{ notification.data.message || JSON.stringify(notification.data) }}</p>
                                        <p class="text-xs text-gray-400 mt-2">{{ new Date(notification.created_at).toLocaleString() }}</p>
                                    </div>
                                    <div class="px-4 pb-4">
                                        <button
                                            v-if="!notification.read_at"
                                            @click="markAsRead(notification.id)"
                                            class="w-full min-h-[44px] px-4 py-2 bg-brand-600 text-white rounded-md hover:bg-brand-700 active:bg-brand-700 dark:hover:bg-brand-600 dark:active:bg-brand-600 font-medium"
                                        >
                                            Mark as Read
                                        </button>
                                        <div v-else class="text-center text-sm text-gray-500 py-2">
                                            Read
                                        </div>
                                    </div>
                                </div>
                            </div>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    </AuthenticatedLayout>
</template>

