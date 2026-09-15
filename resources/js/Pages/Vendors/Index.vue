<script setup lang="ts">
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import { Head, Link } from '@inertiajs/vue3';
import PrimaryButton from '@/Components/PrimaryButton.vue';
import { formatPhoneForDisplay } from '@/Utils/phoneUtils';

interface Vendor {
    id: number;
    name: string;
    contact_name: string | null;
    email: string | null;
    phone: string | null;
    website: string | null;
}

defineProps<{
    vendors: Vendor[];
}>();
</script>

<template>
    <Head title="Global Vendors" />
    <AuthenticatedLayout>
        <template #header>
            <div class="flex flex-col sm:flex-row sm:items-center sm:justify-between gap-3">
                <h2 class="text-xl font-semibold leading-tight text-gray-800">Global Vendors</h2>
                <!-- Desktop button -->
                <Link :href="route('vendors.create')" class="hidden sm:block">
                    <PrimaryButton class="min-h-[44px]">Create Vendor</PrimaryButton>
                </Link>
                <!-- Mobile button -->
                <Link :href="route('vendors.create')" class="sm:hidden w-full">
                    <PrimaryButton class="w-full justify-center min-h-[44px]">Create Vendor</PrimaryButton>
                </Link>
            </div>
        </template>
        <div class="py-12">
            <div class="mx-auto max-w-7xl sm:px-6 lg:px-8">
                <div class="overflow-hidden bg-surface shadow-sm sm:rounded-lg">
                    <div class="p-6">
                        <div v-if="vendors.length === 0" class="text-center text-gray-500">
                            No vendors yet. Create your first vendor!
                        </div>

                        <div v-else>
                            <!-- Desktop Table View (hidden on mobile) -->
                            <div class="hidden md:block overflow-x-auto">
                                <table class="min-w-full divide-y divide-gray-200">
                                    <thead class="bg-gray-50">
                                        <tr>
                                            <th class="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">Name</th>
                                            <th class="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">Contact</th>
                                            <th class="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">Email</th>
                                            <th class="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">Phone</th>
                                            <th class="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">Actions</th>
                                        </tr>
                                    </thead>
                                    <tbody class="bg-surface divide-y divide-gray-200">
                                        <tr v-for="vendor in vendors" :key="vendor.id">
                                            <td class="px-6 py-4 whitespace-nowrap">
                                                <Link :href="route('vendors.show', vendor.id)" class="text-sm font-medium text-indigo-600 hover:text-indigo-900">{{ vendor.name }}</Link>
                                                <div v-if="vendor.website" class="text-sm text-gray-500">
                                                    <a :href="vendor.website" target="_blank" class="text-indigo-600 hover:text-indigo-900">{{ vendor.website }}</a>
                                                </div>
                                            </td>
                                            <td class="px-6 py-4 whitespace-nowrap text-sm text-gray-500">{{ vendor.contact_name || '-' }}</td>
                                            <td class="px-6 py-4 whitespace-nowrap text-sm text-gray-500">{{ vendor.email || '-' }}</td>
                                            <td class="px-6 py-4 whitespace-nowrap text-sm text-gray-500">{{ vendor.phone ? formatPhoneForDisplay(vendor.phone) : '-' }}</td>
                                            <td class="px-6 py-4 whitespace-nowrap text-sm font-medium">
                                                <Link :href="route('vendors.show', vendor.id)" class="text-indigo-600 hover:text-indigo-900 mr-3">View</Link>
                                                <Link :href="route('vendors.edit', vendor.id)" class="text-indigo-600 hover:text-indigo-900 mr-3">Edit</Link>
                                            </td>
                                        </tr>
                                    </tbody>
                                </table>
                            </div>

                            <!-- Mobile Card View (visible only on mobile) -->
                            <div class="md:hidden space-y-4">
                                <div
                                    v-for="vendor in vendors"
                                    :key="vendor.id"
                                    class="bg-surface border border-gray-200 rounded-lg p-4"
                                >
                                    <!-- Header with Vendor Name -->
                                    <div class="mb-3">
                                        <Link :href="route('vendors.show', vendor.id)" class="text-sm font-semibold text-indigo-600 hover:text-indigo-900">
                                            {{ vendor.name }}
                                        </Link>
                                        <p v-if="vendor.website" class="mt-1">
                                            <a :href="vendor.website" target="_blank" class="text-xs text-indigo-600 hover:text-indigo-900">
                                                {{ vendor.website }} →
                                            </a>
                                        </p>
                                    </div>

                                    <!-- Details Grid -->
                                    <div class="space-y-2 text-sm mb-4">
                                        <div v-if="vendor.contact_name">
                                            <span class="text-gray-500 text-xs">Contact</span>
                                            <p class="font-medium text-gray-900">{{ vendor.contact_name }}</p>
                                        </div>
                                        <div v-if="vendor.email">
                                            <span class="text-gray-500 text-xs">Email</span>
                                            <p class="font-medium text-gray-900">
                                                <a :href="`mailto:${vendor.email}`" class="text-indigo-600 hover:text-indigo-900">
                                                    {{ vendor.email }}
                                                </a>
                                            </p>
                                        </div>
                                        <div v-if="vendor.phone">
                                            <span class="text-gray-500 text-xs">Phone</span>
                                            <p class="font-medium text-gray-900">
                                                <a :href="`tel:${vendor.phone}`" class="text-indigo-600 hover:text-indigo-900">
                                                    {{ formatPhoneForDisplay(vendor.phone) }}
                                                </a>
                                            </p>
                                        </div>
                                    </div>

                                    <!-- Action Buttons -->
                                    <div class="flex gap-2">
                                        <Link :href="route('vendors.show', vendor.id)" class="flex-1">
                                            <button class="w-full min-h-[44px] px-4 py-2 bg-indigo-600 text-white rounded-md hover:bg-indigo-700 active:bg-indigo-700 font-medium">
                                                View
                                            </button>
                                        </Link>
                                        <Link :href="route('vendors.edit', vendor.id)" class="flex-1">
                                            <button class="w-full min-h-[44px] px-4 py-2 bg-surface border border-gray-300 text-gray-700 rounded-md hover:bg-gray-50 active:bg-gray-100 font-medium">
                                                Edit
                                            </button>
                                        </Link>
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
