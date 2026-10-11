<script setup lang="ts">
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import { Head, Link, router } from '@inertiajs/vue3';
import BackButton from '@/Components/BackButton.vue';
import PrimaryButton from '@/Components/PrimaryButton.vue';

interface Location {
    id: number;
    name: string;
}

interface Vendor {
    id: number;
    name: string;
    website: string | null;
    is_global: boolean;
    items_count: number;
}

defineProps<{
    location: Location;
    vendors: Vendor[];
    canCreateVendor: boolean;
}>();

const navigateToVendor = (vendorId: number, locationId: number) => {
    router.visit(`/vendors/${vendorId}?location_id=${locationId}`);
};
</script>

<template>
    <Head :title="`Vendors - ${location.name}`" />
    <AuthenticatedLayout>
        <template #header>
            <div class="flex items-center justify-between">
                <div class="flex items-center gap-4">
                    <BackButton :href="route('locations.show', location.id)" aria-label="Back to location details" />
                    <h2 class="text-xl font-semibold leading-tight text-gray-800">
                        Vendors - {{ location.name }}
                    </h2>
                </div>
                <!-- Desktop button (hidden on mobile) -->
                <Link v-if="canCreateVendor" :href="route('vendors.create', { location_id: location.id })" class="hidden md:block">
                    <PrimaryButton>Create Vendor</PrimaryButton>
                </Link>
            </div>
        </template>
        <div class="py-12">
            <div class="mx-auto max-w-7xl sm:px-6 lg:px-8">
                <!-- Mobile Action Button (visible only on mobile) -->
                <div v-if="canCreateVendor" class="md:hidden mb-4 px-4">
                    <Link :href="route('vendors.create', { location_id: location.id })" class="block">
                        <PrimaryButton class="w-full justify-center">Create Vendor</PrimaryButton>
                    </Link>
                </div>

                <div class="overflow-hidden bg-surface shadow-sm sm:rounded-lg">
                    <div class="p-6">
                        <!-- Empty State -->
                        <div v-if="vendors.length === 0" class="text-center py-12">
                            <svg class="mx-auto h-12 w-12 text-gray-500" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M19 21V5a2 2 0 00-2-2H7a2 2 0 00-2 2v16m14 0h2m-2 0h-5m-9 0H3m2 0h5M9 7h1m-1 4h1m4-4h1m-1 4h1m-5 10v-5a1 1 0 011-1h2a1 1 0 011 1v5m-4 0h4" />
                            </svg>
                            <h3 class="mt-2 text-sm font-medium text-gray-900">No vendors</h3>
                            <p v-if="canCreateVendor" class="mt-1 text-sm text-gray-500">Get started by creating a new vendor.</p>
                            <p v-else class="mt-1 text-sm text-gray-500">No vendors have been created yet.</p>
                            <div v-if="canCreateVendor" class="mt-6">
                                <Link :href="route('vendors.create', { location_id: location.id })">
                                    <PrimaryButton>Create Vendor</PrimaryButton>
                                </Link>
                            </div>
                        </div>

                        <!-- Desktop Table View (hidden on mobile) -->
                        <div v-else class="hidden md:block overflow-x-auto">
                            <table class="min-w-full divide-y divide-gray-200">
                                <thead class="bg-gray-50">
                                    <tr>
                                        <th class="px-6 py-3 text-left text-xs font-medium uppercase tracking-wider text-gray-500">Name</th>
                                        <th class="px-6 py-3 text-left text-xs font-medium uppercase tracking-wider text-gray-500">Type</th>
                                        <th class="px-6 py-3 text-left text-xs font-medium uppercase tracking-wider text-gray-500">Items</th>
                                    </tr>
                                </thead>
                                <tbody class="divide-y divide-gray-200 bg-surface">
                                    <tr
                                        v-for="vendor in vendors"
                                        :key="vendor.id"
                                        @click="navigateToVendor(vendor.id, location.id)"
                                        class="cursor-pointer transition-colors hover:bg-gray-50"
                                    >
                                        <td class="whitespace-nowrap px-6 py-4">
                                            <div class="font-medium text-gray-900">{{ vendor.name }}</div>
                                            <a
                                                v-if="vendor.website"
                                                :href="vendor.website"
                                                target="_blank"
                                                class="text-sm text-blue-700 hover:underline"
                                                @click.stop
                                            >
                                                {{ vendor.website }}
                                            </a>
                                        </td>
                                        <td class="whitespace-nowrap px-6 py-4">
                                            <span v-if="vendor.is_global" class="inline-flex rounded-full bg-green-100 px-2 text-xs font-semibold leading-5 text-green-800">
                                                Global
                                            </span>
                                            <span v-else class="inline-flex rounded-full bg-blue-100 px-2 text-xs font-semibold leading-5 text-blue-800">
                                                Local
                                            </span>
                                        </td>
                                        <td class="whitespace-nowrap px-6 py-4 text-sm text-gray-500">
                                            {{ vendor.items_count }} {{ vendor.items_count === 1 ? 'item' : 'items' }}
                                        </td>
                                    </tr>
                                </tbody>
                            </table>
                        </div>

                        <!-- Mobile Card View (visible only on mobile) -->
                        <div v-if="vendors.length > 0" class="md:hidden space-y-4">
                            <div
                                v-for="vendor in vendors"
                                :key="vendor.id"
                                @click="navigateToVendor(vendor.id, location.id)"
                                class="bg-surface border border-gray-200 rounded-lg p-4 cursor-pointer hover:shadow-md transition-shadow active:bg-gray-50 relative"
                            >
                                <!-- Header with Vendor Name and Navigation Arrow -->
                                <div class="flex items-start justify-between mb-3">
                                    <div class="flex-1 min-w-0 pr-8">
                                        <h3 class="text-sm font-semibold text-gray-900 truncate">
                                            {{ vendor.name }}
                                        </h3>
                                        <a
                                            v-if="vendor.website"
                                            :href="vendor.website"
                                            target="_blank"
                                            class="text-xs text-blue-700 hover:underline mt-1 inline-block"
                                            @click.stop
                                        >
                                            {{ vendor.website }}
                                        </a>
                                    </div>
                                    <!-- Navigation Arrow (top-right) -->
                                    <div class="absolute top-4 right-4 flex-shrink-0">
                                        <svg class="h-6 w-6 text-gray-500" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 5l7 7-7 7" />
                                        </svg>
                                    </div>
                                </div>

                                <!-- Details Grid -->
                                <div class="grid grid-cols-2 gap-3 text-sm">
                                    <div>
                                        <span class="text-gray-500 text-xs">Type</span>
                                        <p class="font-medium">
                                            <span v-if="vendor.is_global" class="inline-flex rounded-full bg-green-100 px-2 py-0.5 text-xs font-semibold text-green-800">
                                                Global
                                            </span>
                                            <span v-else class="inline-flex rounded-full bg-blue-100 px-2 py-0.5 text-xs font-semibold text-blue-800">
                                                Local
                                            </span>
                                        </p>
                                    </div>
                                    <div>
                                        <span class="text-gray-500 text-xs">Items</span>
                                        <p class="font-medium text-gray-900">
                                            {{ vendor.items_count }} {{ vendor.items_count === 1 ? 'item' : 'items' }}
                                        </p>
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

