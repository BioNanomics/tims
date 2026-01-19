<script setup lang="ts">
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import { Head, Link, router } from '@inertiajs/vue3';
import PrimaryButton from '@/Components/PrimaryButton.vue';
import PullToRefresh from '@/Components/PullToRefresh.vue';

interface TransferItem {
    id: number;
    quantity: number;
    quantity_approved?: number | null;
    transfer_type: string;
    source_item: { name: string; price: number | null } | null;
}

interface Transfer {
    id: number;
    transfer_items: TransferItem[];
    source_location: { id: number; name: string } | null;
    destination_location: { id: number; name: string } | null;
    status: string;
    effective_transfer_type: string;
    requested_by: { name: string };
    created_at: string;
    quantity_requested: number;
    quantity_approved: number | null;
    // Charge amount fields
    charge_amount?: number | null;
    override_charge_amount?: number | null;
    calculated_charge_amount?: number | null;
    // Price override fields
    awaiting_price_override_approval?: boolean;
    price_overridden?: boolean;
    price_override_approved?: boolean | null;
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
    // Match backend logic: getEffectiveChargeAmount() method
    // Priority: charge_amount > override_charge_amount > calculated_charge_amount > calculate from items

    // First priority: final charge_amount (set after price approval or confirmation)
    if (transfer.charge_amount !== null && transfer.charge_amount !== undefined) {
        return transfer.charge_amount;
    }

    // Second priority: override amount if price was overridden
    if (transfer.price_overridden && transfer.override_charge_amount !== null && transfer.override_charge_amount !== undefined) {
        return transfer.override_charge_amount;
    }

    // Third priority: calculated amount
    if (transfer.calculated_charge_amount !== null && transfer.calculated_charge_amount !== undefined) {
        return transfer.calculated_charge_amount;
    }

    // Fourth priority: calculate from items (matching calculateTotalValue() method)
    let total = 0;
    for (const item of transfer.transfer_items ?? []) {
        // Skip loan items - they are not charged since they will be returned
        if (item.transfer_type === 'loan') {
            continue;
        }
        // Use item-level quantity, not transfer-level quantity
        const quantity = item.quantity_approved ?? item.quantity;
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

function navigateToTransfer(transfer: Transfer): void {
    router.visit(route('locations.transfers.show', [props.location.id, transfer.id]));
}

// Handle pull-to-refresh
const handleRefresh = () => {
    router.reload({ only: ['transfers'] });
};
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
                <!-- Desktop button (hidden on mobile) -->
                <Link :href="route('locations.transfers.create', location.id)" class="hidden md:block">
                    <PrimaryButton>Create Transfer</PrimaryButton>
                </Link>
            </div>
        </template>
        <PullToRefresh @refresh="handleRefresh">
            <div class="py-12">
                <div class="mx-auto max-w-7xl sm:px-6 lg:px-8">
                <!-- Mobile Action Button (visible only on mobile) -->
                <div class="md:hidden mb-4 px-4">
                    <Link :href="route('locations.transfers.create', location.id)" class="block">
                        <PrimaryButton class="w-full justify-center">Create Transfer</PrimaryButton>
                    </Link>
                </div>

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
                        <!-- Desktop Table View (hidden on mobile) -->
                        <div v-else class="hidden md:block overflow-x-auto">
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
                                    </tr>
                                </thead>
                                <tbody class="bg-white divide-y divide-gray-200">
                                    <tr
                                        v-for="transfer in transfers.data"
                                        :key="transfer.id"
                                        @click="navigateToTransfer(transfer)"
                                        class="cursor-pointer hover:bg-gray-50 transition-colors"
                                    >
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
                                        <td class="px-6 py-4 whitespace-nowrap text-sm text-gray-500 capitalize">{{ transfer.effective_transfer_type }}</td>
                                        <td class="px-6 py-4 whitespace-nowrap">
                                            <div class="flex flex-col gap-1">
                                                <span :class="['inline-flex items-center rounded-full px-2.5 py-0.5 text-xs font-medium capitalize', statusColors[transfer.status]]">
                                                    {{ transfer.status }}
                                                </span>
                                                <span v-if="transfer.awaiting_price_override_approval" class="inline-flex items-center rounded-full px-2 py-0.5 text-xs font-medium bg-amber-100 text-amber-800">
                                                    <svg class="h-3 w-3 mr-1 animate-pulse" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 8c-1.657 0-3 .895-3 2s1.343 2 3 2 3 .895 3 2-1.343 2-3 2m0-8c1.11 0 2.08.402 2.599 1M12 8V7m0 1v8m0 0v1m0-1c-1.11 0-2.08-.402-2.599-1M21 12a9 9 0 11-18 0 9 9 0 0118 0z" />
                                                    </svg>
                                                    Price Review
                                                </span>
                                            </div>
                                        </td>
                                        <td class="px-6 py-4 whitespace-nowrap text-sm text-gray-500">{{ formatDate(transfer.created_at) }}</td>
                                    </tr>
                                </tbody>
                            </table>
                        </div>

                        <!-- Mobile Card View (visible only on mobile) -->
                        <div v-if="transfers.data.length > 0" class="md:hidden space-y-4">
                            <div
                                v-for="transfer in transfers.data"
                                :key="transfer.id"
                                @click="navigateToTransfer(transfer)"
                                class="bg-white border border-gray-200 rounded-lg p-4 cursor-pointer hover:shadow-md transition-shadow active:bg-gray-50"
                            >
                                <!-- Header with Item and Status -->
                                <div class="flex items-start justify-between mb-3">
                                    <div class="flex-1 min-w-0">
                                        <h3 class="text-sm font-semibold text-gray-900 truncate">
                                            {{ getItemName(transfer) }}
                                        </h3>
                                        <p class="text-xs text-gray-500 mt-1">
                                            {{ transfer.source_location?.name ?? 'Awaiting pairing' }} → {{ transfer.destination_location?.name ?? 'Awaiting pairing' }}
                                        </p>
                                    </div>
                                    <div class="flex flex-col items-end gap-1 ml-2 flex-shrink-0">
                                        <span :class="['inline-flex items-center rounded-full px-2.5 py-0.5 text-xs font-medium capitalize', statusColors[transfer.status]]">
                                            {{ transfer.status }}
                                        </span>
                                        <span v-if="transfer.awaiting_price_override_approval" class="inline-flex items-center rounded-full px-2 py-0.5 text-xs font-medium bg-amber-100 text-amber-800">
                                            <svg class="h-3 w-3 mr-1 animate-pulse" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 8c-1.657 0-3 .895-3 2s1.343 2 3 2 3 .895 3 2-1.343 2-3 2m0-8c1.11 0 2.08.402 2.599 1M12 8V7m0 1v8m0 0v1m0-1c-1.11 0-2.08-.402-2.599-1M21 12a9 9 0 11-18 0 9 9 0 0118 0z" />
                                            </svg>
                                            Price Review
                                        </span>
                                    </div>
                                </div>

                                <!-- Details Grid -->
                                <div class="grid grid-cols-2 gap-3 text-sm">
                                    <div>
                                        <span class="text-gray-500 text-xs">Quantity</span>
                                        <p class="font-medium text-gray-900">{{ getTotalQuantity(transfer) }}</p>
                                    </div>
                                    <div class="text-right">
                                        <span class="text-gray-500 text-xs">Value</span>
                                        <p class="font-medium" :class="transfer.source_location?.id === location.id ? 'text-green-600' : 'text-red-600'">
                                            <span v-if="transfer.source_location?.id === location.id">+</span>
                                            <span v-else>-</span>
                                            {{ formatCurrency(getTransferValue(transfer)) }}
                                        </p>
                                    </div>
                                    <div>
                                        <span class="text-gray-500 text-xs">Type</span>
                                        <p class="font-medium text-gray-900 capitalize">{{ transfer.effective_transfer_type }}</p>
                                    </div>
                                    <div class="text-right">
                                        <span class="text-gray-500 text-xs">Date</span>
                                        <p class="font-medium text-gray-900">{{ formatDate(transfer.created_at) }}</p>
                                    </div>
                                </div>

                                <!-- Chevron indicator -->
                                <div class="flex justify-end mt-2">
                                    <svg class="h-5 w-5 text-gray-400" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 5l7 7-7 7" />
                                    </svg>
                                </div>
                            </div>
                        </div>
                    </div>
                </div>
                </div>
            </div>
        </PullToRefresh>
    </AuthenticatedLayout>
</template>

