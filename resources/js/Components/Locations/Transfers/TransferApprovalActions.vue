<script setup lang="ts">
import { Link } from '@inertiajs/vue3';
import type { Location, Transfer } from '@/types';

defineProps<{
    transfer: Transfer;
    location: Location;
    canSenderApprove: boolean;
    shouldShowPriceConfirmation: boolean;
    needsUnifiedReceiverApproval: boolean;
    canReceiverApprove: boolean;
    needsReceiptConfig: boolean;
    willAutoCompleteOnConfig: boolean;
    formatDateTimeDisplay: (date: string | null) => string;
    formatCurrency: (amount: number | null) => string;
    priceDifference: number | null;
    senderApprove: () => void;
    reject: () => void;
    receiverApprove: () => void;
    approveTransferAndPriceOverride: () => void;
    rejectTransferAndPriceOverride: () => void;
}>();
</script>

<template>
<!-- Sender Approval Action (when canSenderApprove and not showing price confirmation) -->
<div v-if="canSenderApprove && !shouldShowPriceConfirmation && transfer.status === 'pending'" class="overflow-hidden bg-gradient-to-r from-emerald-500 to-emerald-600 shadow-xl sm:rounded-xl border-2 border-emerald-400">
    <div class="p-8">
        <div class="flex items-start gap-6">
            <div class="flex h-12 w-12 items-center justify-center rounded-full bg-white/20 flex-shrink-0">
                <svg class="h-7 w-7 text-white" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 12l2 2 4-4m6 2a9 9 0 11-18 0 9 9 0 0118 0z" />
                </svg>
            </div>
            <div class="flex-1">
                <h3 class="text-2xl font-bold text-white mb-2">Action Required: Approve as Sender</h3>
                <p class="text-lg text-emerald-100 leading-relaxed mb-4">
                    {{ transfer.destination_location?.name || 'The receiver' }} is requesting items from your inventory.
                    Review and approve this transfer to proceed.
                </p>
                <div class="flex flex-col sm:flex-row gap-3">
                    <button
                        @click="senderApprove"
                        class="inline-flex items-center justify-center px-6 py-3 bg-surface border border-transparent rounded-lg font-bold text-emerald-600 hover:bg-emerald-50 focus:outline-none focus:ring-2 focus:ring-offset-2 focus:ring-white transition-all shadow-lg"
                    >
                        <svg class="h-5 w-5 mr-2" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M5 13l4 4L19 7" />
                        </svg>
                        Approve Transfer
                    </button>
                    <button
                        @click="reject"
                        class="inline-flex items-center justify-center px-6 py-3 bg-red-500 border border-transparent rounded-lg font-bold text-white hover:bg-red-600 focus:outline-none focus:ring-2 focus:ring-offset-2 focus:ring-red-500 transition-all shadow-lg"
                    >
                        <svg class="h-5 w-5 mr-2" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M6 18L18 6M6 6l12 12" />
                        </svg>
                        Reject Transfer
                    </button>
                </div>
            </div>
        </div>
    </div>
</div>

<!-- UNIFIED: Receiver Approval + Price Override (when both needed) -->
<div v-if="needsUnifiedReceiverApproval" class="overflow-hidden bg-gradient-to-r from-violet-500 to-purple-600 shadow-xl sm:rounded-xl border-2 border-violet-400">
    <div class="p-8">
        <div class="flex items-start gap-6">
            <div class="flex h-12 w-12 items-center justify-center rounded-full bg-white/20 flex-shrink-0">
                <svg class="h-7 w-7 text-white" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 12l2 2 4-4m6 2a9 9 0 11-18 0 9 9 0 0118 0z" />
                </svg>
            </div>
            <div class="flex-1">
                <h3 class="text-2xl font-bold text-white mb-2">Action Required: Approve Transfer & Price</h3>
                <p class="text-lg text-violet-100 leading-relaxed mb-4">
                    {{ transfer.source_location?.name || 'The sender' }} is transferring items to your inventory and has proposed a custom price.
                    Review the details below and approve both the transfer and pricing in one step.
                </p>

                <!-- Approval Status Summary -->
                <div class="bg-white/10 rounded-lg p-4 mb-4">
                    <h4 class="text-white font-medium mb-3">Transfer Status</h4>
                    <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
                        <!-- Sender Status -->
                        <div class="flex items-center gap-2">
                            <svg v-if="transfer.sender_approved_at" class="h-5 w-5 text-green-300 flex-shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M5 13l4 4L19 7" />
                            </svg>
                            <svg v-else class="h-5 w-5 text-violet-300 flex-shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 8v4l3 3m6-3a9 9 0 11-18 0 9 9 0 0118 0z" />
                            </svg>
                            <div>
                                <p class="text-white text-sm font-medium">
                                    Sender: {{ transfer.source_location?.name || 'Awaiting pairing' }}
                                </p>
                                <p class="text-violet-200 text-xs">
                                    <template v-if="transfer.sender_approved_at">
                                        Approved{{ transfer.sender_approved_by ? ` by ${transfer.sender_approved_by.name}` : '' }}
                                        <br>
                                        <span class="text-violet-300">{{ formatDateTimeDisplay(transfer.sender_approved_at) }}</span>
                                    </template>
                                    <template v-else>Awaiting approval</template>
                                </p>
                            </div>
                        </div>
                        <!-- Receiver Status (You) -->
                        <div class="flex items-center gap-2">
                            <svg class="h-5 w-5 text-amber-300 flex-shrink-0 animate-pulse" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 8v4l3 3m6-3a9 9 0 11-18 0 9 9 0 0118 0z" />
                            </svg>
                            <div>
                                <p class="text-white text-sm font-medium">
                                    Receiver: {{ transfer.destination_location?.name }} <span class="text-amber-300">(You)</span>
                                </p>
                                <p class="text-amber-200 text-xs">Your approval needed</p>
                            </div>
                        </div>
                    </div>
                    <!-- Initiated By -->
                    <div class="mt-3 pt-3 border-t border-white/20">
                        <p class="text-violet-200 text-xs">
                            Initiated by {{ transfer.requested_by?.name || 'Unknown' }} on {{ formatDateTimeDisplay(transfer.created_at) }}
                        </p>
                    </div>
                </div>

                <!-- Price Comparison -->
                <div class="bg-white/10 rounded-lg p-4 mb-4">
                    <h4 class="text-white font-medium mb-3">Price Details</h4>
                    <div class="grid grid-cols-1 sm:grid-cols-3 gap-4">
                        <div>
                            <p class="text-violet-200 text-sm">Original Calculated Price</p>
                            <p class="text-white text-xl font-bold">{{ formatCurrency(transfer.calculated_charge_amount) }}</p>
                        </div>
                        <div>
                            <p class="text-violet-200 text-sm">Sender's Proposed Price</p>
                            <p class="text-white text-xl font-bold">{{ formatCurrency(transfer.override_charge_amount) }}</p>
                        </div>
                        <div>
                            <p class="text-violet-200 text-sm">Difference</p>
                            <p :class="[
                                'text-xl font-bold',
                                priceDifference && priceDifference > 0 ? 'text-red-300' : 'text-green-300'
                            ]">
                                {{ priceDifference && priceDifference > 0 ? '+' : '' }}{{ formatCurrency(priceDifference) }}
                            </p>
                        </div>
                    </div>
                </div>

                <!-- Unified Action Buttons -->
                <div class="flex flex-col sm:flex-row gap-3">
                    <button
                        @click="approveTransferAndPriceOverride"
                        class="inline-flex items-center justify-center px-6 py-3 bg-surface border border-transparent rounded-lg font-bold text-violet-600 hover:bg-violet-50 focus:outline-none focus:ring-2 focus:ring-offset-2 focus:ring-white transition-all shadow-lg"
                    >
                        <svg class="h-5 w-5 mr-2" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M5 13l4 4L19 7" />
                        </svg>
                        Accept Transfer & Price
                    </button>
                    <button
                        @click="rejectTransferAndPriceOverride"
                        class="inline-flex items-center justify-center px-6 py-3 bg-red-500 border border-transparent rounded-lg font-bold text-white hover:bg-red-600 focus:outline-none focus:ring-2 focus:ring-offset-2 focus:ring-red-500 transition-all shadow-lg"
                    >
                        <svg class="h-5 w-5 mr-2" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M6 18L18 6M6 6l12 12" />
                        </svg>
                        Reject Transfer
                    </button>
                </div>
            </div>
        </div>
    </div>
</div>

<!-- Receiver Approval Action (when canReceiverApprove and not needsReceiptConfig and NO price override pending - trusted transfers) -->
<div v-if="canReceiverApprove && !needsReceiptConfig && !needsUnifiedReceiverApproval && transfer.status === 'pending'" class="overflow-hidden bg-gradient-to-r from-emerald-500 to-emerald-600 shadow-xl sm:rounded-xl border-2 border-emerald-400">
    <div class="p-8">
        <div class="flex items-start gap-6">
            <div class="flex h-12 w-12 items-center justify-center rounded-full bg-white/20 flex-shrink-0">
                <svg class="h-7 w-7 text-white" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 12l2 2 4-4m6 2a9 9 0 11-18 0 9 9 0 0118 0z" />
                </svg>
            </div>
            <div class="flex-1">
                <h3 class="text-2xl font-bold text-white mb-2">Action Required: Approve as Receiver</h3>
                <p class="text-lg text-emerald-100 leading-relaxed mb-4">
                    {{ transfer.source_location?.name || 'The sender' }} is transferring items to your inventory.
                    Review and approve this transfer to proceed.
                </p>
                <div class="flex flex-col sm:flex-row gap-3">
                    <button
                        @click="receiverApprove"
                        class="inline-flex items-center justify-center px-6 py-3 bg-surface border border-transparent rounded-lg font-bold text-emerald-600 hover:bg-emerald-50 focus:outline-none focus:ring-2 focus:ring-offset-2 focus:ring-white transition-all shadow-lg"
                    >
                        <svg class="h-5 w-5 mr-2" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M5 13l4 4L19 7" />
                        </svg>
                        Approve Transfer
                    </button>
                    <button
                        @click="reject"
                        class="inline-flex items-center justify-center px-6 py-3 bg-red-500 border border-transparent rounded-lg font-bold text-white hover:bg-red-600 focus:outline-none focus:ring-2 focus:ring-offset-2 focus:ring-red-500 transition-all shadow-lg"
                    >
                        <svg class="h-5 w-5 mr-2" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M6 18L18 6M6 6l12 12" />
                        </svg>
                        Reject Transfer
                    </button>
                </div>
            </div>
        </div>
    </div>
</div>

<!-- Receipt configuration CTA for ad-hoc destination -->
<div v-if="needsReceiptConfig" class="overflow-hidden bg-gradient-to-r from-indigo-500 to-indigo-600 shadow-xl sm:rounded-xl border-2 border-indigo-400">
    <div class="p-8">
        <div class="flex items-start justify-between gap-6">
            <div class="flex-1">
                <div class="flex items-center gap-3 mb-3">
                    <div class="flex h-12 w-12 items-center justify-center rounded-full bg-white/20">
                        <svg class="h-7 w-7 text-white" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 5H7a2 2 0 00-2 2v12a2 2 0 002 2h10a2 2 0 002-2V7a2 2 0 00-2-2h-2M9 5a2 2 0 002 2h2a2 2 0 002-2M9 5a2 2 0 012-2h2a2 2 0 012 2m-6 9l2 2 4-4" />
                        </svg>
                    </div>
                    <h3 class="text-2xl font-bold text-white">
                        {{ willAutoCompleteOnConfig ? 'Final Step: Configure & Complete Transfer' : 'Action Required: Configure Receipt Settings' }}
                    </h3>
                </div>
                <p class="text-lg text-indigo-100 leading-relaxed">
                    <template v-if="willAutoCompleteOnConfig">
                        The sender has approved this transfer. Configure how to receive these items and the transfer will complete automatically. Choose whether to merge with an existing item or create a new one.
                    </template>
                    <template v-else>
                        Before you can approve this transfer, you need to decide how to receive these items. Choose whether to merge with an existing item in your inventory or create a new one.
                    </template>
                </p>
                <div class="mt-4 flex items-center gap-2 text-indigo-100">
                    <svg class="h-5 w-5" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M13 16h-1v-4h-1m1-4h.01M21 12a9 9 0 11-18 0 9 9 0 0118 0z" />
                    </svg>
                    <span class="text-sm">
                        {{ willAutoCompleteOnConfig ? 'Saving will approve and complete the transfer' : 'This only takes a minute and can be changed later' }}
                    </span>
                </div>
            </div>
            <div class="flex flex-col gap-3">
                <Link :href="route('locations.transfers.configure-receipt', [location.id, transfer.id])">
                    <button class="inline-flex items-center px-8 py-4 bg-surface border border-transparent rounded-lg font-bold text-indigo-600 hover:bg-indigo-50 focus:outline-none focus:ring-2 focus:ring-offset-2 focus:ring-white transition-all shadow-lg hover:shadow-xl transform hover:scale-105">
                        <svg class="h-6 w-6 mr-2" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M13 7l5 5m0 0l-5 5m5-5H6" />
                        </svg>
                        {{ willAutoCompleteOnConfig ? 'Configure & Complete' : 'Configure Now' }}
                    </button>
                </Link>
            </div>
        </div>
    </div>
</div>

</template>
