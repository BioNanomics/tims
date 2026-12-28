<script setup lang="ts">
import { formatCurrency, formatUnitPrice } from '@/Utils/currencyUtils';
import type { Transfer, TransferItem } from '@/types';

defineProps<{
    transfer: Transfer;
    willChargeBeApplied: boolean | null;
    formatDateDisplay: (date: string | null) => string;
}>();

// Same rule as TransferItem::chargeableUnitPrice() on the server: the price saved when the
// charge amount was calculated, else the item's current price. Matches the PDF and CSV.
const unitPrice = (item: TransferItem): number | null => {
    if (item.charged_unit_price !== null && item.charged_unit_price !== undefined) {
        return Number(item.charged_unit_price);
    }

    return item.source_item?.price || null;
};

const lineTotal = (item: TransferItem): number | null => {
    const price = unitPrice(item);

    return price ? price * (item.quantity_approved ?? item.quantity) : null;
};
</script>

<template>
    <div v-if="transfer.transfer_items && transfer.transfer_items.length > 0" class="overflow-hidden bg-surface shadow-sm sm:rounded-lg">
        <div class="p-6">
            <h3 class="text-lg font-medium text-gray-900 mb-4">Items Being Transferred</h3>

            <div class="hidden md:block overflow-x-auto">
                <table class="min-w-full divide-y divide-gray-200">
                    <thead class="bg-gray-50">
                        <tr>
                            <th scope="col" class="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">
                                Source Item
                            </th>
                            <th v-if="transfer.status === 'completed'" scope="col" class="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">
                                Destination Item
                            </th>
                            <th scope="col" class="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">
                                Quantity
                            </th>
                            <th scope="col" class="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">
                                Type
                            </th>
                            <th scope="col" class="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">
                                Unit Price
                            </th>
                            <th scope="col" class="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">
                                Total
                            </th>
                        </tr>
                    </thead>
                    <tbody class="bg-surface divide-y divide-gray-200">
                        <tr v-for="item in transfer.transfer_items" :key="item.id">
                            <td class="px-6 py-4 text-sm font-medium text-gray-900">
                                <div>
                                    {{ item.source_item_name || item.source_item?.name || 'N/A' }}
                                </div>
                                <div v-if="transfer.status === 'completed' && item.source_item_name" class="text-xs text-gray-500 mt-1">
                                    (at time of transfer)
                                </div>
                            </td>
                            <td v-if="transfer.status === 'completed'" class="px-6 py-4 text-sm text-gray-900">
                                <div v-if="item.merged && item.destination_item_name">
                                    <div class="flex items-center gap-2">
                                        <span>{{ item.destination_item_name }}</span>
                                        <span class="inline-flex items-center rounded-full bg-green-100 px-2 py-0.5 text-xs font-medium text-green-800">
                                            Merged
                                        </span>
                                    </div>
                                    <div class="text-xs text-gray-500 mt-1">
                                        (at time of transfer)
                                    </div>
                                </div>
                                <div v-else-if="!item.merged">
                                    <div class="flex items-center gap-2">
                                        <span>{{ item.destination_item?.name || 'N/A' }}</span>
                                        <span class="inline-flex items-center rounded-full bg-blue-100 px-2 py-0.5 text-xs font-medium text-blue-800">
                                            New
                                        </span>
                                    </div>
                                </div>
                                <div v-else>
                                    N/A
                                </div>
                            </td>
                            <td class="px-6 py-4 whitespace-nowrap text-sm text-gray-900">
                                {{ item.quantity }}
                            </td>
                            <td class="px-6 py-4 whitespace-nowrap text-sm">
                                <span :class="item.transfer_type === 'loan' ? 'bg-amber-100 text-amber-800' : 'bg-green-100 text-green-800'"
                                      class="inline-flex items-center px-2 py-0.5 rounded text-xs font-medium">
                                    {{ item.transfer_type === 'loan' ? 'Loan' : 'Permanent' }}
                                </span>
                                <div v-if="item.transfer_type === 'loan' && item.expected_return_at" class="text-xs text-gray-500 mt-1">
                                    Return: {{ formatDateDisplay(item.expected_return_at) }}
                                </div>
                            </td>
                            <td class="px-6 py-4 whitespace-nowrap text-sm" :class="willChargeBeApplied === false ? 'text-gray-500' : 'text-gray-900'">
                                <template v-if="willChargeBeApplied === false">
                                    <span class="italic">—</span>
                                </template>
                                <template v-else>
                                    {{ formatUnitPrice(unitPrice(item)) }}
                                </template>
                            </td>
                            <td class="px-6 py-4 whitespace-nowrap text-sm" :class="willChargeBeApplied === false || item.transfer_type === 'loan' ? 'text-gray-500' : 'text-gray-900'">
                                <template v-if="willChargeBeApplied === false">
                                    <span class="italic">Not charged</span>
                                </template>
                                <template v-else-if="item.transfer_type === 'loan'">
                                    <span class="italic">Not charged</span>
                                </template>
                                <template v-else>
                                    {{ formatCurrency(lineTotal(item)) }}
                                </template>
                            </td>
                        </tr>
                    </tbody>
                </table>
            </div>

            <div class="md:hidden space-y-4">
                <div
                    v-for="item in transfer.transfer_items"
                    :key="item.id"
                    class="bg-surface border border-gray-200 rounded-lg p-4"
                >
                    <div class="mb-3">
                        <span class="text-gray-500 text-xs">Source Item</span>
                        <p class="font-semibold text-gray-900">
                            {{ item.source_item_name || item.source_item?.name || 'N/A' }}
                        </p>
                        <p v-if="transfer.status === 'completed' && item.source_item_name" class="text-xs text-gray-500 mt-1">
                            (at time of transfer)
                        </p>
                    </div>

                    <div v-if="transfer.status === 'completed'" class="mb-3">
                        <span class="text-gray-500 text-xs">Destination Item</span>
                        <div v-if="item.merged && item.destination_item_name">
                            <p class="font-medium text-gray-900">{{ item.destination_item_name }}</p>
                            <span class="inline-flex items-center rounded-full bg-green-100 px-2 py-0.5 text-xs font-medium text-green-800 mt-1">
                                Merged
                            </span>
                            <p class="text-xs text-gray-500 mt-1">(at time of transfer)</p>
                        </div>
                        <div v-else-if="!item.merged">
                            <p class="font-medium text-gray-900">{{ item.destination_item?.name || 'N/A' }}</p>
                            <span class="inline-flex items-center rounded-full bg-blue-100 px-2 py-0.5 text-xs font-medium text-blue-800 mt-1">
                                New
                            </span>
                        </div>
                        <p v-else class="font-medium text-gray-900">N/A</p>
                    </div>

                    <div class="grid grid-cols-2 gap-3 text-sm">
                        <div>
                            <span class="text-gray-500 text-xs">Quantity</span>
                            <p class="font-medium text-gray-900">{{ item.quantity }}</p>
                        </div>
                        <div>
                            <span class="text-gray-500 text-xs">Type</span>
                            <div>
                                <span :class="item.transfer_type === 'loan' ? 'bg-amber-100 text-amber-800' : 'bg-green-100 text-green-800'"
                                      class="inline-flex items-center px-2 py-0.5 rounded text-xs font-medium">
                                    {{ item.transfer_type === 'loan' ? 'Loan' : 'Permanent' }}
                                </span>
                                <p v-if="item.transfer_type === 'loan' && item.expected_return_at" class="text-xs text-gray-500 mt-1">
                                    Return: {{ formatDateDisplay(item.expected_return_at) }}
                                </p>
                            </div>
                        </div>
                        <div>
                            <span class="text-gray-500 text-xs">Unit Price</span>
                            <p class="font-medium" :class="willChargeBeApplied === false ? 'text-gray-500 italic' : 'text-gray-900'">
                                <template v-if="willChargeBeApplied === false">
                                    —
                                </template>
                                <template v-else>
                                    {{ formatUnitPrice(unitPrice(item)) }}
                                </template>
                            </p>
                        </div>
                        <div>
                            <span class="text-gray-500 text-xs">Total</span>
                            <p class="font-medium" :class="willChargeBeApplied === false || item.transfer_type === 'loan' ? 'text-gray-500 italic' : 'text-gray-900'">
                                <template v-if="willChargeBeApplied === false">
                                    Not charged
                                </template>
                                <template v-else-if="item.transfer_type === 'loan'">
                                    Not charged
                                </template>
                                <template v-else>
                                    {{ formatCurrency(lineTotal(item)) }}
                                </template>
                            </p>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    </div>
</template>
