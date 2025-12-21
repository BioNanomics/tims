<script setup lang="ts">
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import { Head, Link, useForm } from '@inertiajs/vue3';
import PrimaryButton from '@/Components/PrimaryButton.vue';
import DangerButton from '@/Components/DangerButton.vue';
import SecondaryButton from '@/Components/SecondaryButton.vue';
import { ref } from 'vue';

interface Location {
    id: number;
    name: string;
}

interface User {
    id: number;
    name: string;
    email: string;
}

interface Vendor {
    id: number;
    name: string;
    website: string | null;
    location: Location | null;
    created_by: User | null;
    global_approval_requested_at: string;
}

const props = defineProps<{
    pendingRequests: Vendor[];
}>();

const selectedVendor = ref<Vendor | null>(null);
const showApproveModal = ref(false);
const showRejectModal = ref(false);

const approveForm = useForm({
    notes: '',
});

const rejectForm = useForm({
    notes: '',
});

const openApproveModal = (vendor: Vendor) => {
    selectedVendor.value = vendor;
    approveForm.reset();
    showApproveModal.value = true;
};

const openRejectModal = (vendor: Vendor) => {
    selectedVendor.value = vendor;
    rejectForm.reset();
    showRejectModal.value = true;
};

const submitApprove = () => {
    if (!selectedVendor.value) return;
    approveForm.post(route('admin.global-vendor-requests.approve', selectedVendor.value.id), {
        onSuccess: () => {
            showApproveModal.value = false;
            selectedVendor.value = null;
        },
    });
};

const submitReject = () => {
    if (!selectedVendor.value) return;
    rejectForm.post(route('admin.global-vendor-requests.reject', selectedVendor.value.id), {
        onSuccess: () => {
            showRejectModal.value = false;
            selectedVendor.value = null;
        },
    });
};

const formatDate = (dateString: string) => {
    return new Date(dateString).toLocaleDateString('en-US', {
        year: 'numeric',
        month: 'short',
        day: 'numeric',
        hour: '2-digit',
        minute: '2-digit',
    });
};
</script>

<template>
    <Head title="Global Vendor Requests" />
    <AuthenticatedLayout>
        <template #header>
            <h2 class="text-xl font-semibold leading-tight text-gray-800">
                Global Vendor Requests
                <span class="ml-2 text-sm font-normal text-gray-500">({{ pendingRequests.length }} pending)</span>
            </h2>
        </template>

        <div class="py-12">
            <div class="mx-auto max-w-7xl sm:px-6 lg:px-8">
                <div class="overflow-hidden bg-white shadow-sm sm:rounded-lg">
                    <div class="p-6">
                        <div v-if="pendingRequests.length === 0" class="text-center py-8 text-gray-500">
                            No pending global vendor requests.
                        </div>

                        <table v-else class="min-w-full divide-y divide-gray-200">
                            <thead class="bg-gray-50">
                                <tr>
                                    <th class="px-6 py-3 text-left text-xs font-medium uppercase tracking-wider text-gray-500">Vendor</th>
                                    <th class="px-6 py-3 text-left text-xs font-medium uppercase tracking-wider text-gray-500">Location</th>
                                    <th class="px-6 py-3 text-left text-xs font-medium uppercase tracking-wider text-gray-500">Requested By</th>
                                    <th class="px-6 py-3 text-left text-xs font-medium uppercase tracking-wider text-gray-500">Requested At</th>
                                    <th class="px-6 py-3 text-right text-xs font-medium uppercase tracking-wider text-gray-500">Actions</th>
                                </tr>
                            </thead>
                            <tbody class="bg-white divide-y divide-gray-200">
                                <tr v-for="vendor in pendingRequests" :key="vendor.id">
                                    <td class="px-6 py-4 whitespace-nowrap">
                                        <Link :href="route('vendors.show', vendor.id)" class="text-indigo-600 hover:text-indigo-900 font-medium">
                                            {{ vendor.name }}
                                        </Link>
                                        <div v-if="vendor.website" class="text-sm text-gray-500">{{ vendor.website }}</div>
                                    </td>
                                    <td class="px-6 py-4 whitespace-nowrap text-sm text-gray-500">
                                        {{ vendor.location?.name || '—' }}
                                    </td>
                                    <td class="px-6 py-4 whitespace-nowrap text-sm text-gray-500">
                                        {{ vendor.created_by?.name || 'Unknown' }}
                                        <div class="text-xs text-gray-400">{{ vendor.created_by?.email }}</div>
                                    </td>
                                    <td class="px-6 py-4 whitespace-nowrap text-sm text-gray-500">
                                        {{ formatDate(vendor.global_approval_requested_at) }}
                                    </td>
                                    <td class="px-6 py-4 whitespace-nowrap text-right text-sm font-medium space-x-2">
                                        <PrimaryButton @click="openApproveModal(vendor)">Approve</PrimaryButton>
                                        <DangerButton @click="openRejectModal(vendor)">Reject</DangerButton>
                                    </td>
                                </tr>
                            </tbody>
                        </table>
                    </div>
                </div>
            </div>
        </div>

        <!-- Approve Modal -->
        <div v-if="showApproveModal" class="fixed inset-0 z-50 overflow-y-auto">
            <div class="flex min-h-screen items-center justify-center p-4">
                <div class="fixed inset-0 bg-gray-500 bg-opacity-75" @click="showApproveModal = false"></div>
                <div class="relative bg-white rounded-lg shadow-xl max-w-md w-full p-6">
                    <h3 class="text-lg font-medium text-gray-900 mb-4">Approve Global Vendor Request</h3>
                    <p class="text-sm text-gray-600 mb-4">
                        Approve <strong>{{ selectedVendor?.name }}</strong> as a global vendor? This will make it available to all locations.
                    </p>
                    <div class="mb-4">
                        <label class="block text-sm font-medium text-gray-700 mb-1">Notes (optional)</label>
                        <textarea
                            v-model="approveForm.notes"
                            rows="3"
                            class="w-full rounded-md border-gray-300 shadow-sm focus:border-indigo-500 focus:ring-indigo-500"
                            placeholder="Add any notes for the requester..."
                        ></textarea>
                    </div>
                    <div class="flex justify-end gap-3">
                        <SecondaryButton @click="showApproveModal = false">Cancel</SecondaryButton>
                        <PrimaryButton @click="submitApprove" :disabled="approveForm.processing">Approve</PrimaryButton>
                    </div>
                </div>
            </div>
        </div>

        <!-- Reject Modal -->
        <div v-if="showRejectModal" class="fixed inset-0 z-50 overflow-y-auto">
            <div class="flex min-h-screen items-center justify-center p-4">
                <div class="fixed inset-0 bg-gray-500 bg-opacity-75" @click="showRejectModal = false"></div>
                <div class="relative bg-white rounded-lg shadow-xl max-w-md w-full p-6">
                    <h3 class="text-lg font-medium text-gray-900 mb-4">Reject Global Vendor Request</h3>
                    <p class="text-sm text-gray-600 mb-4">
                        Reject the global vendor request for <strong>{{ selectedVendor?.name }}</strong>? The vendor will remain as a local vendor.
                    </p>
                    <div class="mb-4">
                        <label class="block text-sm font-medium text-gray-700 mb-1">Reason (recommended)</label>
                        <textarea
                            v-model="rejectForm.notes"
                            rows="3"
                            class="w-full rounded-md border-gray-300 shadow-sm focus:border-indigo-500 focus:ring-indigo-500"
                            placeholder="Explain why this request is being rejected..."
                        ></textarea>
                    </div>
                    <div class="flex justify-end gap-3">
                        <SecondaryButton @click="showRejectModal = false">Cancel</SecondaryButton>
                        <DangerButton @click="submitReject" :disabled="rejectForm.processing">Reject</DangerButton>
                    </div>
                </div>
            </div>
        </div>
    </AuthenticatedLayout>
</template>

