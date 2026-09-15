<script setup lang="ts">
import InputLabel from '@/Components/InputLabel.vue';
import TextInput from '@/Components/TextInput.vue';
import InputError from '@/Components/InputError.vue';
import type { InertiaForm } from '@inertiajs/vue3';
import type { Transfer } from '@/types';

type PriceForm = {
    override_charge_amount: number | null;
};

defineProps<{
    transfer: Transfer;
    shouldShowPriceConfirmation: boolean;
    hasPendingPriceOverride: boolean;
    isSource: boolean;
    isDestination: boolean;
    canApprovePriceOverride: boolean;
    needsUnifiedReceiverApproval: boolean;
    calculatedPrice: number;
    isReceiverInitiated: boolean;
    priceDifference: number | null;
    priceConfirmationForm: InertiaForm<PriceForm>;
    formatCurrency: (amount: number | null) => string;
    formatDateTimeDisplay: (date: string | null) => string;
    confirmPrice: () => void;
    submitPriceOverride: () => void;
    approvePriceOverride: () => void;
    rejectPriceOverride: () => void;
}>();

const showPricePanel = defineModel<boolean>('showPriceConfirmation', { required: true });
</script>

<template>
<!-- Price Confirmation Section (for sender on trusted transfers with pricing enabled) -->
<div v-if="shouldShowPriceConfirmation" class="overflow-hidden bg-gradient-to-r from-amber-500 to-amber-600 shadow-xl sm:rounded-xl border-2 border-amber-400">
    <div class="p-8">
        <div class="flex items-start gap-6">
            <div class="flex h-12 w-12 items-center justify-center rounded-full bg-white/20 flex-shrink-0">
                <svg class="h-7 w-7 text-white" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 8c-1.657 0-3 .895-3 2s1.343 2 3 2 3 .895 3 2-1.343 2-3 2m0-8c1.11 0 2.08.402 2.599 1M12 8V7m0 1v8m0 0v1m0-1c-1.11 0-2.08-.402-2.599-1M21 12a9 9 0 11-18 0 9 9 0 0118 0z" />
                </svg>
            </div>
            <div class="flex-1">
                <h3 class="text-2xl font-bold text-white mb-2">Action Required: Confirm Transfer Price</h3>
                <p class="text-lg text-amber-100 leading-relaxed mb-4">
                    <template v-if="isReceiverInitiated">
                        {{ transfer.destination_location?.name }} has requested items from your inventory.
                    </template>
                    <template v-else>
                        You are transferring items to {{ transfer.destination_location?.name }}.
                    </template>
                    Please review and confirm the pricing before approving.
                </p>

                <!-- Price Summary -->
                <div class="bg-white/10 rounded-lg p-4 mb-4">
                    <div class="grid grid-cols-1 sm:grid-cols-2 gap-4">
                        <div>
                            <p class="text-amber-200 text-sm">Calculated Price (based on your item prices)</p>
                            <p class="text-white text-2xl font-bold">{{ formatCurrency(calculatedPrice) }}</p>
                        </div>
                        <div v-if="transfer.price_overridden">
                            <p class="text-amber-200 text-sm">Your Proposed Price</p>
                            <p class="text-white text-2xl font-bold">{{ formatCurrency(transfer.override_charge_amount) }}</p>
                            <p v-if="transfer.awaiting_price_override_approval" class="text-amber-200 text-xs mt-1">
                                Awaiting receiver approval
                            </p>
                        </div>
                    </div>
                </div>

                <!-- Price Confirmation Options -->
                <div v-if="!transfer.price_overridden" class="space-y-4">
                    <div class="flex flex-col sm:flex-row gap-3">
                        <button
                            @click="confirmPrice"
                            :disabled="priceConfirmationForm.processing"
                            class="inline-flex items-center justify-center px-6 py-3 bg-surface border border-transparent rounded-lg font-bold text-amber-600 hover:bg-amber-50 focus:outline-none focus:ring-2 focus:ring-offset-2 focus:ring-white transition-all shadow-lg disabled:opacity-50"
                        >
                            <svg class="h-5 w-5 mr-2" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M5 13l4 4L19 7" />
                            </svg>
                            Confirm Price & Approve
                        </button>
                        <button
                            @click="showPricePanel = !showPricePanel"
                            class="inline-flex items-center justify-center px-6 py-3 bg-white/20 border border-white/30 rounded-lg font-medium text-white hover:bg-white/30 focus:outline-none focus:ring-2 focus:ring-offset-2 focus:ring-white transition-all"
                        >
                            <svg class="h-5 w-5 mr-2" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M11 5H6a2 2 0 00-2 2v11a2 2 0 002 2h11a2 2 0 002-2v-5m-1.414-9.414a2 2 0 112.828 2.828L11.828 15H9v-2.828l8.586-8.586z" />
                            </svg>
                            Propose Different Price
                        </button>
                    </div>

                    <!-- Price Override Form -->
                    <div v-if="showPricePanel" class="bg-white/10 rounded-lg p-4 mt-4">
                        <h4 class="text-white font-medium mb-3">Propose a Different Price</h4>
                        <p class="text-amber-100 text-sm mb-3">
                            If you believe the calculated price is incorrect, you can propose a different amount.
                            <template v-if="isReceiverInitiated">
                                The receiver will need to approve your proposed price.
                            </template>
                        </p>
                        <div class="flex flex-col sm:flex-row gap-3">
                            <div class="flex-1">
                                <InputLabel for="override_price" value="Proposed Price" class="text-white" />
                                <TextInput
                                    id="override_price"
                                    type="number"
                                    step="0.01"
                                    min="0"
                                    v-model="priceConfirmationForm.override_charge_amount"
                                    class="mt-1 block w-full"
                                    placeholder="Enter proposed price"
                                />
                                <InputError :message="priceConfirmationForm.errors.override_charge_amount" class="mt-2" />
                            </div>
                            <div class="flex items-end">
                                <button
                                    @click="submitPriceOverride"
                                    :disabled="priceConfirmationForm.processing || !priceConfirmationForm.override_charge_amount"
                                    class="inline-flex items-center justify-center px-6 py-2 bg-surface border border-transparent rounded-lg font-bold text-amber-600 hover:bg-amber-50 focus:outline-none focus:ring-2 focus:ring-offset-2 focus:ring-white transition-all shadow-lg disabled:opacity-50"
                                >
                                    Submit Proposal
                                </button>
                            </div>
                        </div>
                    </div>
                </div>

                <!-- Waiting for approval message -->
                <div v-else-if="transfer.awaiting_price_override_approval" class="bg-white/10 rounded-lg p-4">
                    <div class="flex items-center gap-3">
                        <svg class="h-5 w-5 text-amber-200 animate-pulse" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 8v4l3 3m6-3a9 9 0 11-18 0 9 9 0 0118 0z" />
                        </svg>
                        <p class="text-white">
                            Waiting for {{ transfer.destination_location?.name }} to approve your proposed price of {{ formatCurrency(transfer.override_charge_amount) }}.
                        </p>
                    </div>
                </div>
            </div>
        </div>
    </div>
</div>

<!-- Waiting for Price Override Approval Section (for sender after proposing different price) -->
<div v-if="hasPendingPriceOverride && isSource && transfer.status === 'pending'" class="overflow-hidden bg-gradient-to-r from-amber-500 to-amber-600 shadow-xl sm:rounded-xl border-2 border-amber-400">
    <div class="p-8">
        <div class="flex items-start gap-6">
            <div class="flex h-12 w-12 items-center justify-center rounded-full bg-white/20 flex-shrink-0">
                <svg class="h-7 w-7 text-white animate-pulse" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 8v4l3 3m6-3a9 9 0 11-18 0 9 9 0 0118 0z" />
                </svg>
            </div>
            <div class="flex-1">
                <h3 class="text-2xl font-bold text-white mb-2">Awaiting Price Approval</h3>
                <p class="text-lg text-amber-100 leading-relaxed mb-4">
                    You have proposed a different price for this transfer. Waiting for {{ transfer.destination_location?.name }} to review and approve your proposal.
                </p>

                <!-- Price Summary -->
                <div class="bg-white/10 rounded-lg p-4">
                    <div class="grid grid-cols-1 sm:grid-cols-3 gap-4">
                        <div>
                            <p class="text-amber-200 text-sm">Original Calculated Price</p>
                            <p class="text-white text-xl font-bold">{{ formatCurrency(transfer.calculated_charge_amount) }}</p>
                        </div>
                        <div>
                            <p class="text-amber-200 text-sm">Your Proposed Price</p>
                            <p class="text-white text-xl font-bold">{{ formatCurrency(transfer.override_charge_amount) }}</p>
                        </div>
                        <div>
                            <p class="text-amber-200 text-sm">Difference</p>
                            <p :class="[
                                'text-xl font-bold',
                                priceDifference && priceDifference > 0 ? 'text-red-300' : 'text-green-300'
                            ]">
                                {{ priceDifference && priceDifference > 0 ? '+' : '' }}{{ formatCurrency(priceDifference) }}
                            </p>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    </div>
</div>

<!-- Price Override Approval Section (for receiver when sender proposed different price, but NOT when unified approval is shown) -->
<div v-if="hasPendingPriceOverride && isDestination && canApprovePriceOverride && !needsUnifiedReceiverApproval" class="overflow-hidden bg-gradient-to-r from-blue-500 to-blue-600 shadow-xl sm:rounded-xl border-2 border-blue-400">
    <div class="p-8">
        <div class="flex items-start gap-6">
            <div class="flex h-12 w-12 items-center justify-center rounded-full bg-white/20 flex-shrink-0">
                <svg class="h-7 w-7 text-white" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 12l2 2 4-4m6 2a9 9 0 11-18 0 9 9 0 0118 0z" />
                </svg>
            </div>
            <div class="flex-1">
                <h3 class="text-2xl font-bold text-white mb-2">Action Required: Review Price Proposal</h3>
                <p class="text-lg text-blue-100 leading-relaxed mb-4">
                    {{ transfer.source_location?.name }} has proposed a different price for this transfer. Please review and decide whether to accept or reject.
                </p>

                <!-- Price Comparison -->
                <div class="bg-white/10 rounded-lg p-4 mb-4">
                    <div class="grid grid-cols-1 sm:grid-cols-3 gap-4">
                        <div>
                            <p class="text-blue-200 text-sm">Original Calculated Price</p>
                            <p class="text-white text-xl font-bold">{{ formatCurrency(transfer.calculated_charge_amount) }}</p>
                        </div>
                        <div>
                            <p class="text-blue-200 text-sm">Sender's Proposed Price</p>
                            <p class="text-white text-xl font-bold">{{ formatCurrency(transfer.override_charge_amount) }}</p>
                        </div>
                        <div>
                            <p class="text-blue-200 text-sm">Difference</p>
                            <p :class="[
                                'text-xl font-bold',
                                priceDifference && priceDifference > 0 ? 'text-red-300' : 'text-green-300'
                            ]">
                                {{ priceDifference && priceDifference > 0 ? '+' : '' }}{{ formatCurrency(priceDifference) }}
                            </p>
                        </div>
                    </div>
                </div>

                <!-- Approval Buttons -->
                <div class="flex flex-col sm:flex-row gap-3">
                    <button
                        @click="approvePriceOverride"
                        class="inline-flex items-center justify-center px-6 py-3 bg-surface border border-transparent rounded-lg font-bold text-blue-600 hover:bg-blue-50 focus:outline-none focus:ring-2 focus:ring-offset-2 focus:ring-white transition-all shadow-lg"
                    >
                        <svg class="h-5 w-5 mr-2" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M5 13l4 4L19 7" />
                        </svg>
                        Accept Proposed Price
                    </button>
                    <button
                        @click="rejectPriceOverride"
                        class="inline-flex items-center justify-center px-6 py-3 bg-red-500 border border-transparent rounded-lg font-bold text-white hover:bg-red-600 focus:outline-none focus:ring-2 focus:ring-offset-2 focus:ring-red-500 transition-all shadow-lg"
                    >
                        <svg class="h-5 w-5 mr-2" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M6 18L18 6M6 6l12 12" />
                        </svg>
                        Reject & Cancel Transfer
                    </button>
                </div>
            </div>
        </div>
    </div>
</div>

</template>
