<script setup lang="ts">
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import { Head, Link, useForm } from '@inertiajs/vue3';
import PrimaryButton from '@/Components/PrimaryButton.vue';
import DangerButton from '@/Components/DangerButton.vue';
import SecondaryButton from '@/Components/SecondaryButton.vue';
import UrlPatternBuilder from '@/Components/UrlPatternBuilder.vue';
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
    customer_service_email: string | null;
    customer_service_phone: string | null;
    sales_email: string | null;
    sales_phone: string | null;
    url_product_pattern: string | null;
    location: Location | null;
    created_by: User | null;
    global_approval_requested_at: string;
}

const props = defineProps<{
    pendingRequests: Vendor[];
    globalVendors: Vendor[];
}>();

const selectedVendor = ref<Vendor | null>(null);
const showApproveModal = ref(false);
const showRejectModal = ref(false);
const showEditModal = ref(false);
const showRevokeModal = ref(false);

const approveForm = useForm({
    notes: '',
});

const rejectForm = useForm({
    notes: '',
});

const editForm = useForm({
    name: '',
    website: '',
    customer_service_email: '',
    customer_service_phone: '',
    sales_email: '',
    sales_phone: '',
    url_product_pattern: '',
});

const revokeForm = useForm({});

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

const openEditModal = (vendor: Vendor) => {
    selectedVendor.value = vendor;
    editForm.name = vendor.name;
    editForm.website = vendor.website || '';
    editForm.customer_service_email = vendor.customer_service_email || '';
    editForm.customer_service_phone = vendor.customer_service_phone || '';
    editForm.sales_email = vendor.sales_email || '';
    editForm.sales_phone = vendor.sales_phone || '';
    editForm.url_product_pattern = vendor.url_product_pattern || '';
    showEditModal.value = true;
};

const openRevokeModal = (vendor: Vendor) => {
    selectedVendor.value = vendor;
    showRevokeModal.value = true;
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

const submitEdit = () => {
    if (!selectedVendor.value) return;
    editForm.patch(route('admin.global-vendors.update', selectedVendor.value.id), {
        onSuccess: () => {
            showEditModal.value = false;
            selectedVendor.value = null;
        },
    });
};

const submitRevoke = () => {
    if (!selectedVendor.value) return;
    revokeForm.post(route('admin.global-vendors.revoke', selectedVendor.value.id), {
        onSuccess: () => {
            showRevokeModal.value = false;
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
                Global Vendor Management
            </h2>
        </template>

        <div class="py-12">
            <div class="mx-auto max-w-7xl sm:px-6 lg:px-8 space-y-6">
                <!-- Pending Approval Requests Section -->
                <div class="overflow-hidden bg-white shadow-sm sm:rounded-lg">
                    <div class="p-6">
                        <h3 class="text-lg font-semibold text-gray-900 mb-4">
                            Pending Approval Requests
                            <span class="ml-2 text-sm font-normal text-gray-500">({{ pendingRequests.length }})</span>
                        </h3>
                        <div v-if="pendingRequests.length === 0" class="text-center py-8 text-gray-500">
                            No pending global vendor requests.
                        </div>

                        <!-- Desktop Table View (hidden on mobile) -->
                        <div v-else class="hidden md:block overflow-x-auto">
                            <table class="min-w-full divide-y divide-gray-200">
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

                        <!-- Mobile Card View (visible only on mobile) -->
                        <div v-if="pendingRequests.length > 0" class="md:hidden space-y-4">
                            <div
                                v-for="vendor in pendingRequests"
                                :key="vendor.id"
                                class="border border-gray-200 rounded-lg p-4 bg-white"
                            >
                                <!-- Vendor Name -->
                                <div class="mb-3">
                                    <Link :href="route('vendors.show', vendor.id)" class="text-lg font-semibold text-indigo-600 hover:text-indigo-900">
                                        {{ vendor.name }}
                                    </Link>
                                    <div v-if="vendor.website" class="text-sm text-gray-500 mt-1">{{ vendor.website }}</div>
                                </div>

                                <!-- Details Grid -->
                                <div class="grid grid-cols-2 gap-3 text-sm mb-4">
                                    <div>
                                        <span class="text-gray-500 text-xs">Location</span>
                                        <p class="text-gray-900 font-medium">{{ vendor.location?.name || '—' }}</p>
                                    </div>
                                    <div>
                                        <span class="text-gray-500 text-xs">Requested At</span>
                                        <p class="text-gray-900 font-medium">{{ formatDate(vendor.global_approval_requested_at) }}</p>
                                    </div>
                                </div>

                                <!-- Requested By -->
                                <div class="mb-4 text-sm">
                                    <span class="text-gray-500 text-xs">Requested By</span>
                                    <p class="text-gray-900 font-medium">{{ vendor.created_by?.name || 'Unknown' }}</p>
                                    <p class="text-gray-500 text-xs">{{ vendor.created_by?.email }}</p>
                                </div>

                                <!-- Action Buttons -->
                                <div class="grid grid-cols-2 gap-2">
                                    <PrimaryButton @click="openApproveModal(vendor)" class="w-full justify-center min-h-[44px]">
                                        Approve
                                    </PrimaryButton>
                                    <DangerButton @click="openRejectModal(vendor)" class="w-full justify-center min-h-[44px]">
                                        Reject
                                    </DangerButton>
                                </div>
                            </div>
                        </div>
                    </div>
                </div>

                <!-- Global Vendors Section -->
                <div class="overflow-hidden bg-white shadow-sm sm:rounded-lg">
                    <div class="p-6">
                        <h3 class="text-lg font-semibold text-gray-900 mb-4">
                            Global Vendors
                            <span class="ml-2 text-sm font-normal text-gray-500">({{ globalVendors.length }})</span>
                        </h3>
                        <div v-if="globalVendors.length === 0" class="text-center py-8 text-gray-500">
                            No global vendors yet.
                        </div>

                        <!-- Desktop Table View (hidden on mobile) -->
                        <div v-else class="hidden md:block overflow-x-auto">
                            <table class="min-w-full divide-y divide-gray-200">
                                <thead class="bg-gray-50">
                                    <tr>
                                        <th class="px-6 py-3 text-left text-xs font-medium uppercase tracking-wider text-gray-500">Vendor Name</th>
                                        <th class="px-6 py-3 text-left text-xs font-medium uppercase tracking-wider text-gray-500">Website</th>
                                        <th class="px-6 py-3 text-right text-xs font-medium uppercase tracking-wider text-gray-500">Actions</th>
                                    </tr>
                                </thead>
                                <tbody class="bg-white divide-y divide-gray-200">
                                    <tr v-for="vendor in globalVendors" :key="vendor.id">
                                        <td class="px-6 py-4 whitespace-nowrap">
                                            <Link :href="route('vendors.show', vendor.id)" class="text-indigo-600 hover:text-indigo-900 font-medium">
                                                {{ vendor.name }}
                                            </Link>
                                        </td>
                                        <td class="px-6 py-4 whitespace-nowrap text-sm text-gray-500">
                                            <a v-if="vendor.website" :href="vendor.website" target="_blank" class="text-indigo-600 hover:text-indigo-900">
                                                {{ vendor.website }}
                                            </a>
                                            <span v-else class="text-gray-400">—</span>
                                        </td>
                                        <td class="px-6 py-4 whitespace-nowrap text-right text-sm font-medium space-x-2">
                                            <SecondaryButton @click="openEditModal(vendor)">Edit</SecondaryButton>
                                            <DangerButton @click="openRevokeModal(vendor)">Revoke Global Status</DangerButton>
                                        </td>
                                    </tr>
                                </tbody>
                            </table>
                        </div>

                        <!-- Mobile Card View (visible only on mobile) -->
                        <div v-if="globalVendors.length > 0" class="md:hidden space-y-4">
                            <div
                                v-for="vendor in globalVendors"
                                :key="vendor.id"
                                class="border border-gray-200 rounded-lg p-4 bg-white"
                            >
                                <!-- Vendor Name -->
                                <div class="mb-3">
                                    <Link :href="route('vendors.show', vendor.id)" class="text-lg font-semibold text-indigo-600 hover:text-indigo-900">
                                        {{ vendor.name }}
                                    </Link>
                                </div>

                                <!-- Website -->
                                <div class="mb-4 text-sm">
                                    <span class="text-gray-500 text-xs">Website</span>
                                    <p v-if="vendor.website" class="text-gray-900">
                                        <a :href="vendor.website" target="_blank" class="text-indigo-600 hover:text-indigo-900">
                                            {{ vendor.website }}
                                        </a>
                                    </p>
                                    <p v-else class="text-gray-400">—</p>
                                </div>

                                <!-- Action Buttons -->
                                <div class="grid grid-cols-2 gap-2">
                                    <SecondaryButton @click="openEditModal(vendor)" class="w-full justify-center min-h-[44px]">
                                        Edit
                                    </SecondaryButton>
                                    <DangerButton @click="openRevokeModal(vendor)" class="w-full justify-center min-h-[44px] text-xs sm:text-sm">
                                        Revoke Status
                                    </DangerButton>
                                </div>
                            </div>
                        </div>
                    </div>
                </div>
            </div>
        </div>

        <!-- Approve Modal -->
        <div v-if="showApproveModal" class="fixed inset-0 z-50 overflow-y-auto">
            <div class="flex min-h-screen items-end sm:items-center justify-center p-0 sm:p-4">
                <div class="fixed inset-0 bg-gray-500 bg-opacity-75" @click="showApproveModal = false"></div>
                <div class="relative bg-white rounded-t-lg sm:rounded-lg shadow-xl max-w-md w-full p-6">
                    <h3 class="text-lg font-medium text-gray-900 mb-4">Approve Global Vendor Request</h3>
                    <p class="text-sm text-gray-600 mb-4">
                        Approve <strong>{{ selectedVendor?.name }}</strong> as a global vendor? This will make it available to all locations.
                    </p>
                    <div class="mb-4">
                        <label class="block text-sm font-medium text-gray-700 mb-1">Notes (optional)</label>
                        <textarea
                            v-model="approveForm.notes"
                            rows="3"
                            class="w-full rounded-md border-gray-300 shadow-sm focus:border-indigo-500 focus:ring-indigo-500 min-h-[44px]"
                            placeholder="Add any notes for the requester..."
                        ></textarea>
                    </div>
                    <div class="flex flex-col sm:flex-row justify-end gap-3">
                        <SecondaryButton @click="showApproveModal = false" class="min-h-[44px] justify-center">Cancel</SecondaryButton>
                        <PrimaryButton @click="submitApprove" :disabled="approveForm.processing" class="min-h-[44px] justify-center">Approve</PrimaryButton>
                    </div>
                </div>
            </div>
        </div>

        <!-- Reject Modal -->
        <div v-if="showRejectModal" class="fixed inset-0 z-50 overflow-y-auto">
            <div class="flex min-h-screen items-end sm:items-center justify-center p-0 sm:p-4">
                <div class="fixed inset-0 bg-gray-500 bg-opacity-75" @click="showRejectModal = false"></div>
                <div class="relative bg-white rounded-t-lg sm:rounded-lg shadow-xl max-w-md w-full p-6">
                    <h3 class="text-lg font-medium text-gray-900 mb-4">Reject Global Vendor Request</h3>
                    <p class="text-sm text-gray-600 mb-4">
                        Reject the global vendor request for <strong>{{ selectedVendor?.name }}</strong>? The vendor will remain as a local vendor.
                    </p>
                    <div class="mb-4">
                        <label class="block text-sm font-medium text-gray-700 mb-1">Reason (recommended)</label>
                        <textarea
                            v-model="rejectForm.notes"
                            rows="3"
                            class="w-full rounded-md border-gray-300 shadow-sm focus:border-indigo-500 focus:ring-indigo-500 min-h-[44px]"
                            placeholder="Explain why this request is being rejected..."
                        ></textarea>
                    </div>
                    <div class="flex flex-col sm:flex-row justify-end gap-3">
                        <SecondaryButton @click="showRejectModal = false" class="min-h-[44px] justify-center">Cancel</SecondaryButton>
                        <DangerButton @click="submitReject" :disabled="rejectForm.processing" class="min-h-[44px] justify-center">Reject</DangerButton>
                    </div>
                </div>
            </div>
        </div>

        <!-- Edit Global Vendor Modal -->
        <div v-if="showEditModal" class="fixed inset-0 z-50 overflow-y-auto">
            <div class="flex min-h-screen items-end sm:items-center justify-center p-0 sm:p-4">
                <div class="fixed inset-0 bg-gray-500 bg-opacity-75" @click="showEditModal = false"></div>
                <div class="relative bg-white rounded-t-lg sm:rounded-lg shadow-xl max-w-2xl w-full p-6 max-h-screen overflow-y-auto">
                    <h3 class="text-lg font-medium text-gray-900 mb-4">Edit Global Vendor</h3>
                    <div class="space-y-4">
                        <div>
                            <label class="block text-sm font-medium text-gray-700 mb-1">Vendor Name *</label>
                            <input
                                v-model="editForm.name"
                                type="text"
                                class="w-full rounded-md border-gray-300 shadow-sm focus:border-indigo-500 focus:ring-indigo-500 min-h-[44px]"
                                required
                            />
                            <div v-if="editForm.errors.name" class="text-sm text-red-600 mt-1">{{ editForm.errors.name }}</div>
                        </div>
                        <div>
                            <label class="block text-sm font-medium text-gray-700 mb-1">Website</label>
                            <input
                                v-model="editForm.website"
                                type="url"
                                class="w-full rounded-md border-gray-300 shadow-sm focus:border-indigo-500 focus:ring-indigo-500 min-h-[44px]"
                                placeholder="https://example.com"
                            />
                            <div v-if="editForm.errors.website" class="text-sm text-red-600 mt-1">{{ editForm.errors.website }}</div>
                        </div>
                        <div class="grid grid-cols-1 sm:grid-cols-2 gap-4">
                            <div>
                                <label class="block text-sm font-medium text-gray-700 mb-1">Customer Service Email</label>
                                <input
                                    v-model="editForm.customer_service_email"
                                    type="email"
                                    class="w-full rounded-md border-gray-300 shadow-sm focus:border-indigo-500 focus:ring-indigo-500 min-h-[44px]"
                                />
                                <div v-if="editForm.errors.customer_service_email" class="text-sm text-red-600 mt-1">{{ editForm.errors.customer_service_email }}</div>
                            </div>
                            <div>
                                <label class="block text-sm font-medium text-gray-700 mb-1">Customer Service Phone</label>
                                <input
                                    v-model="editForm.customer_service_phone"
                                    type="tel"
                                    class="w-full rounded-md border-gray-300 shadow-sm focus:border-indigo-500 focus:ring-indigo-500 min-h-[44px]"
                                />
                                <div v-if="editForm.errors.customer_service_phone" class="text-sm text-red-600 mt-1">{{ editForm.errors.customer_service_phone }}</div>
                            </div>
                        </div>
                        <div class="grid grid-cols-1 sm:grid-cols-2 gap-4">
                            <div>
                                <label class="block text-sm font-medium text-gray-700 mb-1">Sales Email</label>
                                <input
                                    v-model="editForm.sales_email"
                                    type="email"
                                    class="w-full rounded-md border-gray-300 shadow-sm focus:border-indigo-500 focus:ring-indigo-500 min-h-[44px]"
                                />
                                <div v-if="editForm.errors.sales_email" class="text-sm text-red-600 mt-1">{{ editForm.errors.sales_email }}</div>
                            </div>
                            <div>
                                <label class="block text-sm font-medium text-gray-700 mb-1">Sales Phone</label>
                                <input
                                    v-model="editForm.sales_phone"
                                    type="tel"
                                    class="w-full rounded-md border-gray-300 shadow-sm focus:border-indigo-500 focus:ring-indigo-500 min-h-[44px]"
                                />
                                <div v-if="editForm.errors.sales_phone" class="text-sm text-red-600 mt-1">{{ editForm.errors.sales_phone }}</div>
                            </div>
                        </div>

                        <!-- URL Product Pattern -->
                        <div class="border-t pt-4 mt-4">
                            <h4 class="text-sm font-medium text-gray-700 mb-3">URL Product Pattern</h4>
                            <p class="text-xs text-gray-500 mb-3">
                                Configure a regex pattern to automatically extract product numbers when users paste URLs from this vendor.
                            </p>
                            <UrlPatternBuilder
                                v-model="editForm.url_product_pattern"
                                :vendor-website="editForm.website"
                                :error="editForm.errors.url_product_pattern"
                            />
                        </div>
                    </div>
                    <div class="flex flex-col sm:flex-row justify-end gap-3 mt-6">
                        <SecondaryButton @click="showEditModal = false" class="min-h-[44px] justify-center">Cancel</SecondaryButton>
                        <PrimaryButton @click="submitEdit" :disabled="editForm.processing" class="min-h-[44px] justify-center">Save Changes</PrimaryButton>
                    </div>
                </div>
            </div>
        </div>

        <!-- Revoke Global Status Modal -->
        <div v-if="showRevokeModal" class="fixed inset-0 z-50 overflow-y-auto">
            <div class="flex min-h-screen items-end sm:items-center justify-center p-0 sm:p-4">
                <div class="fixed inset-0 bg-gray-500 bg-opacity-75" @click="showRevokeModal = false"></div>
                <div class="relative bg-white rounded-t-lg sm:rounded-lg shadow-xl max-w-md w-full p-6">
                    <h3 class="text-lg font-medium text-gray-900 mb-4">Revoke Global Status</h3>
                    <p class="text-sm text-gray-600 mb-4">
                        Are you sure you want to revoke global status for <strong>{{ selectedVendor?.name }}</strong>?
                    </p>
                    <p class="text-sm text-gray-600 mb-4">
                        This vendor will be converted to a local vendor for the location that has items tied to it.
                        Other locations will no longer have access to this vendor.
                    </p>
                    <div class="flex flex-col sm:flex-row justify-end gap-3">
                        <SecondaryButton @click="showRevokeModal = false" class="min-h-[44px] justify-center">Cancel</SecondaryButton>
                        <DangerButton @click="submitRevoke" :disabled="revokeForm.processing" class="min-h-[44px] justify-center">Revoke Global Status</DangerButton>
                    </div>
                </div>
            </div>
        </div>
    </AuthenticatedLayout>
</template>

