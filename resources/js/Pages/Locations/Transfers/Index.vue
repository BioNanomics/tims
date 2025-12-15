<script setup lang="ts">
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import { Head, Link } from '@inertiajs/vue3';
import PrimaryButton from '@/Components/PrimaryButton.vue';

interface TransferItem {
    id: number;
    quantity: number;
    source_item: { name: string; price: number | null } | null;
}

interface Transfer {
    id: number;
    transfer_items: TransferItem[];
    source_location: { id: number; name: string } | null;
    destination_location: { id: number; name: string } | null;
    status: string;
    transfer_type: string;
    requested_by: { name: string };
    created_at: string;
    quantity_requested: number;
    quantity_approved: number | null;
}

function getItemName(transfer: Transfer): string {
    const firstItem = transfer.transfer_items?.[0];
    const itemName = firstItem?.source_item?.name ?? 'Unknown Item';
    const itemCount = transfer.transfer_items?.length ?? 0;
    if (itemCount > 1) {
        return `${itemName} (+${itemCount - 1} more)`;
    }
    return itemName;
}

function getTotalQuantity(transfer: Transfer): number {
    return transfer.transfer_items?.reduce((sum, item) => sum + (item.quantity || 0), 0) ?? 0;
}

function getTransferValue(transfer: Transfer): number {
    let total = 0;
    const quantity = transfer.quantity_approved ?? transfer.quantity_requested;
    for (const item of transfer.transfer_items ?? []) {
        const price = item.source_item?.price ?? 0;
        total += price * quantity;
    }
    return total;
}

function formatCurrency(amount: number): string {
    return new Intl.NumberFormat('en-US', { style: 'currency', currency: 'USD' }).format(amount);
}

interface Location {
    id: number;
    name: string;
}

const props = defineProps<{
    location: Location;
    transfers: { data: Transfer[] };
    filters: any;
}>();

const statusColors: Record<string, string> = {
    pending: 'bg-amber-100 text-amber-800',
    approved: 'bg-blue-100 text-blue-800',
    completed: 'bg-green-100 text-green-800',
    rejected: 'bg-red-100 text-red-800',
    cancelled: 'bg-gray-100 text-gray-800',
};

function formatDate(dateString: string): string {
    return new Date(dateString).toLocaleDateString('en-US', {
        month: 'short',
        day: 'numeric',
        year: 'numeric',
    });
}
</script>

<template>
    <Head :title="`Transfers - ${location.name}`" />
    <AuthenticatedLayout>
        <template #header>
            <div class="flex items-center justify-between">
                <div class="flex items-center gap-4">
                    <Link :href="route('locations.show', location.id)" class="text-gray-500 hover:text-gray-700">
                        <svg class="h-5 w-5" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M15 19l-7-7 7-7" />
                        </svg>
                    </Link>
                    <h2 class="text-xl font-semibold leading-tight text-gray-800">Transfers - {{ location.name }}</h2>
                </div>
                <Link :href="route('locations.transfers.create', location.id)">
                    <PrimaryButton>Create Transfer</PrimaryButton>
                </Link>
            </div>
        </template>
        <div class="py-12">
            <div class="mx-auto max-w-7xl sm:px-6 lg:px-8">
                <div class="overflow-hidden bg-white shadow-sm sm:rounded-lg">
                    <div class="p-6">
                        <div v-if="transfers.data.length === 0" class="text-center py-12">
                            <svg class="mx-auto h-12 w-12 text-gray-400" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M8 7h12m0 0l-4-4m4 4l-4 4m0 6H4m0 0l4 4m-4-4l4-4" />
                            </svg>
                            <h3 class="mt-2 text-sm font-medium text-gray-900">No transfers</h3>
                            <p class="mt-1 text-sm text-gray-500">Get started by creating a new transfer request.</p>
                            <div class="mt-6">
                                <Link :href="route('locations.transfers.create', location.id)">
                                    <PrimaryButton>Create Transfer</PrimaryButton>
                                </Link>
                            </div>
                        </div>
                        <div v-else class="overflow-x-auto">
                            <table class="min-w-full divide-y divide-gray-200">
                                <thead class="bg-gray-50">
                                    <tr>
                                        <th class="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">Item</th>
                                        <th class="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">From → To</th>
                                        <th class="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">Qty</th>
                                        <th class="px-6 py-3 text-right text-xs font-medium text-gray-500 uppercase tracking-wider">Value</th>
                                        <th class="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">Type</th>
                                        <th class="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">Status</th>
                                        <th class="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">Date</th>
                                        <th class="px-6 py-3 text-right text-xs font-medium text-gray-500 uppercase tracking-wider">Actions</th>
                                    </tr>
                                </thead>
                                <tbody class="bg-white divide-y divide-gray-200">
                                    <tr v-for="transfer in transfers.data" :key="transfer.id">
                                        <td class="px-6 py-4 whitespace-nowrap text-sm font-medium text-gray-900">{{ getItemName(transfer) }}</td>
                                        <td class="px-6 py-4 whitespace-nowrap text-sm text-gray-500">
                                            {{ transfer.source_location?.name ?? 'Awaiting pairing' }} → {{ transfer.destination_location?.name ?? 'Awaiting pairing' }}
                                        </td>
                                        <td class="px-6 py-4 whitespace-nowrap text-sm text-gray-900">{{ getTotalQuantity(transfer) }}</td>
                                        <td class="px-6 py-4 whitespace-nowrap text-sm text-right" :class="transfer.source_location?.id === location.id ? 'text-green-600' : 'text-red-600'">
                                            <span v-if="transfer.source_location?.id === location.id">+</span>
                                            <span v-else>-</span>
                                            {{ formatCurrency(getTransferValue(transfer)) }}
                                        </td>
                                        <td class="px-6 py-4 whitespace-nowrap text-sm text-gray-500 capitalize">{{ transfer.transfer_type }}</td>
                                        <td class="px-6 py-4 whitespace-nowrap">
                                            <span :class="['inline-flex items-center rounded-full px-2.5 py-0.5 text-xs font-medium capitalize', statusColors[transfer.status]]">
                                                {{ transfer.status }}
                                            </span>
                                        </td>
                                        <td class="px-6 py-4 whitespace-nowrap text-sm text-gray-500">{{ formatDate(transfer.created_at) }}</td>
                                        <td class="px-6 py-4 whitespace-nowrap text-right text-sm font-medium">
                                            <Link :href="route('locations.transfers.show', [location.id, transfer.id])" class="text-indigo-600 hover:text-indigo-900">
                                                View
                                            </Link>
                                        </td>
                                    </tr>
                                </tbody>
                            </table>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    </AuthenticatedLayout>
</template>

