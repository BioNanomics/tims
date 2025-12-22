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
            <div class="flex items-center justify-between">
                <h2 class="text-xl font-semibold leading-tight text-gray-800">Global Vendors</h2>
                <Link :href="route('vendors.create')">
                    <PrimaryButton>Create Vendor</PrimaryButton>
                </Link>
            </div>
        </template>
        <div class="py-12">
            <div class="mx-auto max-w-7xl sm:px-6 lg:px-8">
                <div class="overflow-hidden bg-white shadow-sm sm:rounded-lg">
                    <div class="p-6">
                        <div v-if="vendors.length === 0" class="text-center text-gray-500">
                            No vendors yet. Create your first vendor!
                        </div>
                        <table v-else class="min-w-full divide-y divide-gray-200">
                            <thead class="bg-gray-50">
                                <tr>
                                    <th class="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">Name</th>
                                    <th class="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">Contact</th>
                                    <th class="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">Email</th>
                                    <th class="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">Phone</th>
                                    <th class="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">Actions</th>
                                </tr>
                            </thead>
                            <tbody class="bg-white divide-y divide-gray-200">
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
                </div>
            </div>
        </div>
    </AuthenticatedLayout>
</template>
