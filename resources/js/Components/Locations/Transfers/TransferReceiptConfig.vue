<script setup lang="ts">
import PrimaryButton from '@/Components/PrimaryButton.vue';
import TextInput from '@/Components/TextInput.vue';
import InputLabel from '@/Components/InputLabel.vue';
import InputError from '@/Components/InputError.vue';
import SearchableSelect from '@/Components/SearchableSelect.vue';
import ReceiveIntoSelect from '@/Components/Locations/Transfers/ReceiveIntoSelect.vue';
import type { StorageLocationChoice } from '@/Utils/receiptStorageLocation';
import type { InertiaForm } from '@inertiajs/vue3';
import type {
    SuggestedMatch,
    Transfer,
    TransferDestinationItem,
    TransferItemData,
    TransferReceiptItemFormState,
} from '@/types';

defineProps<{
    transfer: Transfer;
    destinationItems: TransferDestinationItem[];
    suggestedMatch: SuggestedMatch | null;
    transferItemsData?: TransferItemData[];
    completeForm: InertiaForm<{
        items: TransferReceiptItemFormState[];
        new_item_name: string;
        new_item_sku: string;
        new_item_price: string;
        new_item_notes: string;
        completion_option: string;
        merge_with_item_id: number | null;
        destination_storage_location_id: number | null;
        create_new_item: boolean;
    }>;
    itemForms: TransferReceiptItemFormState[];
    hasMultipleItems: boolean;
    itemCount: number;
    allItemsConfigured: boolean;
    canComplete: boolean;
    isGlobalAdmin: boolean;
    isSource: boolean;
    isDestination: boolean;
    formatCurrency: (amount: number | null) => string;
    getConfidenceColor: (confidence: number) => string;
    handleCompletionOptionChange: (option: string) => void;
    handleItemCompletionOptionChange: (
        index: number,
        option: 'merge_suggested' | 'merge_manual' | 'create_new'
    ) => void;
    // "Receive into" choices for a completion option + merge target
    storageChoicesFor: (option: string, mergeWithItemId: number | null) => StorageLocationChoice[];
}>();

const emit = defineEmits<{ complete: [] }>();
</script>

<template>
<!-- Approved Actions (Destination can complete/receive items) -->
<!-- Also shown for pending transfers where receiver has approved (to configure merge settings) -->
<!-- Only show if canComplete AND (user is at destination OR is global admin at destination) -->
<div v-if="canComplete && (isDestination || (isGlobalAdmin && !isSource))" class="overflow-hidden bg-white shadow-sm sm:rounded-lg">
    <div class="p-6">
        <h3 class="text-lg font-medium text-gray-900 mb-4">
            {{ transfer.status === 'approved' ? 'Receive Items' : 'Configure Receipt Settings' }}
            <span v-if="isGlobalAdmin && !isDestination" class="text-sm font-normal text-indigo-600">(Admin Override)</span>
        </h3>

        <!-- Show indicator if receipt settings are already configured -->
        <div v-if="transfer.receipt_configured_at && transfer.status === 'pending'" class="mb-4 rounded-md bg-blue-50 border border-blue-200 p-3">
            <div class="flex items-start">
                <svg class="h-5 w-5 text-blue-400 mt-0.5" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 12l2 2 4-4m6 2a9 9 0 11-18 0 9 9 0 0118 0z" />
                </svg>
                <div class="ml-3">
                    <p class="text-sm text-blue-800">
                        Receipt settings already configured. You can update them below if needed.
                    </p>
                </div>
            </div>
        </div>

        <p class="text-sm text-gray-600 mb-6">
            <template v-if="transfer.status === 'approved'">
                Receive {{ transfer.quantity_approved }} units of
                <span class="font-semibold">{{ transfer.transfer_items?.[0]?.source_item?.name }}</span>
                from {{ transfer.source_location?.name || 'source location' }}.
            </template>
            <template v-else-if="transfer.receiver_approved_at">
                Configure how you want to receive {{ transfer.quantity_requested }} units of
                <span class="font-semibold">{{ transfer.transfer_items?.[0]?.source_item?.name }}</span>
                from {{ transfer.source_location?.name || 'source location' }}.
                The transfer will be completed automatically when the sender approves.
            </template>
            <template v-else>
                Configure how you want to receive {{ transfer.quantity_requested }} units of
                <span class="font-semibold">{{ transfer.transfer_items?.[0]?.source_item?.name }}</span>
                from {{ transfer.source_location?.name || 'source location' }}.
                You can approve the transfer after configuring these settings.
            </template>
        </p>

        <form @submit.prevent="emit('complete')" class="space-y-6">
            <!-- Multi-item header -->
            <div v-if="hasMultipleItems" class="bg-indigo-50 border border-indigo-200 rounded-lg p-4 mb-4">
                <div class="flex items-center gap-2">
                    <svg class="h-5 w-5 text-indigo-600" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M19 11H5m14 0a2 2 0 012 2v6a2 2 0 01-2 2H5a2 2 0 01-2-2v-6a2 2 0 012-2m14 0V9a2 2 0 00-2-2M5 11V9a2 2 0 012-2m0 0V5a2 2 0 012-2h6a2 2 0 012 2v2M7 7h10" />
                    </svg>
                    <span class="font-medium text-indigo-900">Multi-Item Transfer</span>
                    <span class="text-sm text-indigo-700">({{ itemCount }} items)</span>
                </div>
                <p class="mt-1 text-sm text-indigo-700">Configure how you want to receive each item below.</p>
            </div>

            <!-- Single-item Source Details (legacy) -->
            <div v-if="!hasMultipleItems" class="bg-gray-50 p-4 rounded-md border border-gray-200">
                <h4 class="text-sm font-medium text-gray-700 mb-2">Source Item Details</h4>
                <div class="grid grid-cols-1 sm:grid-cols-2 gap-3 text-sm">
                    <div>
                        <span class="text-gray-500">Name:</span>
                        <span class="ml-2 font-medium">{{ transfer.transfer_items?.[0]?.source_item?.name }}</span>
                    </div>
                    <div>
                        <span class="text-gray-500">SKU:</span>
                        <span class="ml-2 font-medium">{{ transfer.transfer_items?.[0]?.source_item?.sku || 'N/A' }}</span>
                    </div>
                    <div>
                        <span class="text-gray-500">Price:</span>
                        <span class="ml-2 font-medium">{{ formatCurrency(transfer.transfer_items?.[0]?.source_item?.price ?? null) }}</span>
                    </div>
                    <div>
                        <span class="text-gray-500">Quantity:</span>
                        <span class="ml-2 font-medium">{{ transfer.quantity_approved }}</span>
                    </div>
                </div>
            </div>

            <!-- Multi-item Configuration -->
            <div v-if="hasMultipleItems" class="space-y-6">
                <div v-for="(itemForm, index) in itemForms" :key="itemForm.transfer_item_id" class="space-y-4">
                    <!-- Item Header -->
                    <div class="flex items-center gap-3 pb-2" :class="{ 'border-t pt-6': index > 0 }">
                        <div class="flex h-8 w-8 items-center justify-center rounded-full bg-indigo-100 text-indigo-700 font-semibold text-sm">
                            {{ index + 1 }}
                        </div>
                        <div class="flex-1">
                            <h4 class="text-lg font-semibold text-gray-900">
                                {{ transferItemsData?.[index]?.source_item?.name ?? 'Unknown Item' }}
                            </h4>
                            <p class="text-sm text-gray-500">
                                Quantity: {{ transferItemsData?.[index]?.quantity ?? 0 }}
                                <span v-if="transferItemsData?.[index]?.source_item?.sku"> · SKU: {{ transferItemsData[index].source_item?.sku }}</span>
                                <span v-if="transferItemsData?.[index]?.source_item?.price"> · {{ formatCurrency(transferItemsData[index].source_item?.price ?? null) }}</span>
                            </p>
                        </div>
                        <span v-if="transferItemsData?.[index]?.receipt_configured_at" class="inline-flex items-center px-2 py-1 rounded-full text-xs font-medium bg-green-100 text-green-800">
                            Configured
                        </span>
                    </div>

                    <!-- Receipt Options for this item -->
                    <div class="space-y-3 pl-11">
                        <!-- Option 1: Merge with Suggested Match (if available) -->
                        <div v-if="transferItemsData?.[index]?.suggested_match"
                             class="border rounded-lg p-4 cursor-pointer transition-all"
                             :class="itemForm.completion_option === 'merge_suggested'
                                 ? 'border-indigo-500 bg-indigo-50 ring-2 ring-indigo-500'
                                 : 'border-gray-300 hover:border-indigo-300'"
                             @click="handleItemCompletionOptionChange(index, 'merge_suggested')">
                            <div class="flex items-start gap-3">
                                <input type="radio" :id="`merge_suggested_${index}`" value="merge_suggested"
                                       v-model="itemForm.completion_option"
                                       @change="handleItemCompletionOptionChange(index, 'merge_suggested')"
                                       class="mt-1 text-indigo-600 focus:ring-indigo-500" />
                                <div class="flex-1">
                                    <div class="flex items-center gap-2">
                                        <label :for="`merge_suggested_${index}`" class="font-medium text-gray-900 cursor-pointer">
                                            Merge with Suggested Match
                                        </label>
                                        <span :class="['inline-flex items-center px-2 py-0.5 rounded-full text-xs font-bold', getConfidenceColor(transferItemsData[index].suggested_match?.confidence ?? 0)]">
                                            {{ transferItemsData[index].suggested_match?.confidence ?? 0 }}% match
                                        </span>
                                    </div>
                                    <p class="mt-1 text-sm text-gray-600">
                                        {{ transferItemsData[index].suggested_match?.name }}
                                        <span v-if="transferItemsData[index].suggested_match?.sku" class="text-gray-500">({{ transferItemsData[index].suggested_match?.sku }})</span>
                                    </p>
                                </div>
                            </div>
                        </div>

                        <!-- Option 2: Manual Merge -->
                        <div v-if="destinationItems.length > 0"
                             class="border rounded-lg p-4 transition-all"
                             :class="itemForm.completion_option === 'merge_manual'
                                 ? 'border-indigo-500 bg-indigo-50 ring-2 ring-indigo-500'
                                 : 'border-gray-300 hover:border-indigo-300'">
                            <div class="flex items-start gap-3">
                                <input type="radio" :id="`merge_manual_${index}`" value="merge_manual"
                                       v-model="itemForm.completion_option"
                                       @change="handleItemCompletionOptionChange(index, 'merge_manual')"
                                       class="mt-1 text-indigo-600 focus:ring-indigo-500" />
                                <div class="flex-1">
                                    <label :for="`merge_manual_${index}`" class="font-medium text-gray-900 cursor-pointer"
                                           @click="handleItemCompletionOptionChange(index, 'merge_manual')">
                                        Merge with Different Existing Item
                                    </label>
                                    <div v-if="itemForm.completion_option === 'merge_manual'" class="mt-3" @click.stop>
                                        <SearchableSelect
                                            v-model="itemForm.merge_with_item_id"
                                            :options="destinationItems"
                                            placeholder="Search by name, SKU, or vendor item #..."
                                            empty-message="No items available at this location"
                                        />
                                    </div>
                                </div>
                            </div>
                        </div>

                        <!-- Option 3: Create New Item -->
                        <div class="border rounded-lg p-4 transition-all"
                             :class="itemForm.completion_option === 'create_new'
                                 ? 'border-indigo-500 bg-indigo-50 ring-2 ring-indigo-500'
                                 : 'border-gray-300 hover:border-indigo-300'">
                            <div class="flex items-start gap-3">
                                <input type="radio" :id="`create_new_${index}`" value="create_new"
                                       v-model="itemForm.completion_option"
                                       @change="handleItemCompletionOptionChange(index, 'create_new')"
                                       class="mt-1 text-indigo-600 focus:ring-indigo-500" />
                                <div class="flex-1">
                                    <label :for="`create_new_${index}`" class="font-medium text-gray-900 cursor-pointer"
                                           @click="handleItemCompletionOptionChange(index, 'create_new')">
                                        Create as New Item
                                    </label>
                                    <div v-if="itemForm.completion_option === 'create_new'" class="mt-4 space-y-3" @click.stop>
                                        <div>
                                            <InputLabel :for="`new_item_name_${index}`" value="Item Name *" />
                                            <TextInput :id="`new_item_name_${index}`" v-model="itemForm.new_item_name"
                                                        type="text" class="mt-1 block w-full" required />
                                        </div>
                                        <div class="grid grid-cols-2 gap-3">
                                            <div>
                                                <InputLabel :for="`new_item_sku_${index}`" value="SKU" />
                                                <TextInput :id="`new_item_sku_${index}`" v-model="itemForm.new_item_sku"
                                                            type="text" class="mt-1 block w-full" />
                                            </div>
                                            <div>
                                                <InputLabel :for="`new_item_price_${index}`" value="Price" />
                                                <TextInput :id="`new_item_price_${index}`" v-model="itemForm.new_item_price"
                                                            type="number" step="0.01" class="mt-1 block w-full" />
                                            </div>
                                        </div>
                                        <div>
                                            <InputLabel :for="`new_item_notes_${index}`" value="Notes" />
                                            <textarea :id="`new_item_notes_${index}`" v-model="itemForm.new_item_notes"
                                                      rows="2" class="mt-1 block w-full border-gray-300 rounded-md shadow-sm focus:border-indigo-500 focus:ring-indigo-500"></textarea>
                                        </div>
                                    </div>
                                </div>
                            </div>
                        </div>
                    </div>

                    <div class="pl-11">
                        <ReceiveIntoSelect
                            :id="`destination_storage_location_${index}`"
                            v-model="itemForm.destination_storage_location_id"
                            :choices="storageChoicesFor(itemForm.completion_option, itemForm.merge_with_item_id)"
                            :error="(completeForm.errors as Record<string, string>)[`items.${index}.destination_storage_location_id`]"
                        />
                    </div>
                </div>
            </div>

            <!-- Single-item Completion Options (legacy) -->
            <div v-if="!hasMultipleItems" class="space-y-4">
                <h4 class="text-sm font-medium text-gray-900">How would you like to receive these items?</h4>

                <!-- Option 1: Merge with Suggested Match (if available) -->
                <div v-if="suggestedMatch"
                     class="border rounded-lg p-4 cursor-pointer transition-all"
                     :class="completeForm.completion_option === 'merge_suggested'
                         ? 'border-indigo-500 bg-indigo-50 ring-2 ring-indigo-500'
                         : 'border-gray-300 hover:border-indigo-300'"
                     @click="handleCompletionOptionChange('merge_suggested')">
                    <div class="flex items-start gap-3">
                        <input
                            type="radio"
                            id="merge_suggested"
                            :value="'merge_suggested'"
                            v-model="completeForm.completion_option"
                            @change="handleCompletionOptionChange('merge_suggested')"
                            class="mt-1 text-indigo-600 focus:ring-indigo-500"
                        />
                        <div class="flex-1">
                            <label for="merge_suggested" class="block font-medium text-gray-900 cursor-pointer">
                                Merge with Suggested Match
                                <span class="ml-2 inline-flex items-center px-2.5 py-0.5 rounded-full text-xs font-medium bg-green-100 text-green-800">
                                    {{ suggestedMatch.confidence }}% match
                                </span>
                            </label>
                            <div class="mt-2 text-sm text-gray-600 space-y-1">
                                <div><span class="font-medium">Item:</span> {{ suggestedMatch.name }}</div>
                                <div><span class="font-medium">SKU:</span> {{ suggestedMatch.sku || 'N/A' }}</div>
                                <div><span class="font-medium">Current Quantity:</span> {{ suggestedMatch.quantity_on_hand }}</div>
                                <div><span class="font-medium">Price:</span> {{ formatCurrency(suggestedMatch.price ?? null) }}</div>
                                <div class="text-xs text-gray-500 mt-2">
                                    The transferred quantity will be added to this existing item.
                                </div>
                            </div>
                        </div>
                    </div>
                </div>

                <!-- Option 2: Merge with Manual Selection -->
                <div v-if="destinationItems.length > 0"
                     class="border rounded-lg p-4 transition-all"
                     :class="completeForm.completion_option === 'merge_manual'
                         ? 'border-indigo-500 bg-indigo-50 ring-2 ring-indigo-500'
                         : 'border-gray-300 hover:border-indigo-300'">
                    <div class="flex items-start gap-3">
                        <input
                            type="radio"
                            id="merge_manual"
                            :value="'merge_manual'"
                            v-model="completeForm.completion_option"
                            @change="handleCompletionOptionChange('merge_manual')"
                            class="mt-1 text-indigo-600 focus:ring-indigo-500"
                        />
                        <div class="flex-1">
                            <label for="merge_manual" class="block font-medium text-gray-900 cursor-pointer" @click="handleCompletionOptionChange('merge_manual')">
                                Merge with Different Existing Item
                            </label>
                            <p class="mt-1 text-sm text-gray-600">
                                Choose a different item from your inventory to merge with.
                            </p>

                            <!-- Manual item selection dropdown -->
                            <div v-if="completeForm.completion_option === 'merge_manual'" class="mt-3" @click.stop>
                                <SearchableSelect
                                    v-model="completeForm.merge_with_item_id"
                                    :options="destinationItems"
                                    placeholder="Search by name, SKU, or vendor item #..."
                                    empty-message="No items available at this location"
                                />
                                <InputError :message="completeForm.errors.merge_with_item_id" class="mt-2" />
                            </div>
                        </div>
                    </div>
                </div>

                <!-- Option 3: Create New Item -->
                <div class="border rounded-lg p-4 transition-all"
                     :class="completeForm.completion_option === 'create_new'
                         ? 'border-indigo-500 bg-indigo-50 ring-2 ring-indigo-500'
                         : 'border-gray-300 hover:border-indigo-300'">
                    <div class="flex items-start gap-3">
                        <input
                            type="radio"
                            id="create_new"
                            :value="'create_new'"
                            v-model="completeForm.completion_option"
                            @change="handleCompletionOptionChange('create_new')"
                            class="mt-1 text-indigo-600 focus:ring-indigo-500"
                        />
                        <div class="flex-1">
                            <label for="create_new" class="block font-medium text-gray-900 cursor-pointer" @click="handleCompletionOptionChange('create_new')">
                                Create as New Item
                            </label>
                            <p class="mt-1 text-sm text-gray-600">
                                Create a new item in your inventory with these details.
                            </p>

                            <!-- New item creation fields -->
                            <div v-if="completeForm.completion_option === 'create_new'" class="mt-4 space-y-3" @click.stop>
                                <div>
                                    <InputLabel for="new_item_name" value="Item Name *" />
                                    <TextInput
                                        id="new_item_name"
                                        v-model="completeForm.new_item_name"
                                        type="text"
                                        class="mt-1 block w-full"
                                        required
                                    />
                                    <InputError :message="completeForm.errors.new_item_name" class="mt-2" />
                                </div>

                                <div class="grid grid-cols-2 gap-3">
                                    <div>
                                        <InputLabel for="new_item_sku" value="SKU" />
                                        <TextInput
                                            id="new_item_sku"
                                            v-model="completeForm.new_item_sku"
                                            type="text"
                                            class="mt-1 block w-full"
                                        />
                                        <InputError :message="completeForm.errors.new_item_sku" class="mt-2" />
                                    </div>

                                    <div>
                                        <InputLabel for="new_item_price" value="Price" />
                                        <TextInput
                                            id="new_item_price"
                                            v-model="completeForm.new_item_price"
                                            type="number"
                                            step="0.01"
                                            class="mt-1 block w-full"
                                        />
                                        <InputError :message="completeForm.errors.new_item_price" class="mt-2" />
                                    </div>
                                </div>

                                <div>
                                    <InputLabel for="new_item_notes" value="Notes" />
                                    <textarea
                                        id="new_item_notes"
                                        v-model="completeForm.new_item_notes"
                                        rows="2"
                                        class="mt-1 block w-full border-gray-300 rounded-md shadow-sm focus:border-indigo-500 focus:ring-indigo-500"
                                    ></textarea>
                                    <InputError :message="completeForm.errors.new_item_notes" class="mt-2" />
                                </div>

                                <p class="text-xs text-gray-500">
                                    Fields are pre-filled from the source item. You can modify them as needed.
                                </p>
                            </div>
                        </div>
                    </div>
                </div>

                <ReceiveIntoSelect
                    id="destination_storage_location"
                    v-model="completeForm.destination_storage_location_id"
                    :choices="storageChoicesFor(completeForm.completion_option, completeForm.merge_with_item_id)"
                    :error="(completeForm.errors as Record<string, string>).destination_storage_location_id"
                />
            </div>

            <!-- Submit Button -->
            <div class="flex justify-end pt-4 border-t">
                <PrimaryButton
                    :disabled="completeForm.processing || !allItemsConfigured"
                    class="px-6 min-h-[44px] w-full sm:w-auto justify-center"
                >
                    {{ transfer.status === 'approved' ? 'Complete Transfer' : 'Save Receipt Settings' }}
                </PrimaryButton>
            </div>
        </form>
    </div>
</div>

</template>
