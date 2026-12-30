<script setup lang="ts">
import { formatUnitPrice, unitPriceInput } from '@/Utils/currencyUtils'
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import { Head, useForm } from '@inertiajs/vue3';
import BackButton from '@/Components/BackButton.vue';
import PrimaryButton from '@/Components/PrimaryButton.vue';
import SecondaryButton from '@/Components/SecondaryButton.vue';
import InputLabel from '@/Components/InputLabel.vue';
import InputError from '@/Components/InputError.vue';
import TextInput from '@/Components/TextInput.vue';
import SearchableSelect from '@/Components/SearchableSelect.vue';
import { computed, reactive, watch } from 'vue';
import { formatDate } from '@/Utils/dateUtils';
import ReceiveIntoSelect from '@/Components/Locations/Transfers/ReceiveIntoSelect.vue';
import { receiptStorageChoices, resolveReceiptStorageLocation, type StorageLocationChoice } from '@/Utils/receiptStorageLocation';

interface Location { id: number; name: string }
interface Item {
  id: number; name: string; sku: string | null; quantity_on_hand: number; price?: number | null; vendor_item_numbers?: string[]
  // Set for items tracked per storage location: where merged stock can go
  storage_location_choices?: StorageLocationChoice[]
  default_storage_location_id?: number | null
}
interface SuggestedMatch extends Item { confidence?: number }
interface TransferItemData {
  id: number
  source_item_id: number | null
  source_item: Item | null
  quantity: number
  quantity_approved: number | null
  transfer_type: 'permanent' | 'loan'
  expected_return_at: string | null
  completion_option: string | null
  merge_with_item_id: number | null
  destination_storage_location_id: number | null
  merge_with_item: Item | null
  new_item_name: string | null
  new_item_sku: string | null
  new_item_price: number | null
  new_item_notes: string | null
  receipt_configured_at: string | null
  suggested_match: SuggestedMatch | null
}

const props = defineProps<{
  location: Location
  transfer: any
  destinationItems: Item[]
  transferItems?: TransferItemData[]
  // Legacy single-item props for backward compatibility
  suggestedMatch: SuggestedMatch | null
  sourceItem: Item | null
}>()

// Determine if we have multiple items
const hasMultipleItems = computed(() => (props.transferItems?.length ?? 0) > 1)
const itemCount = computed(() => props.transferItems?.length ?? 1)

// Build per-item form state
interface ItemFormState {
  transfer_item_id: number
  completion_option: 'merge_suggested' | 'merge_manual' | 'create_new'
  merge_with_item_id: number | null
  destination_storage_location_id: number | null
  new_item_name: string
  new_item_sku: string
  new_item_price: string | number | null
  new_item_notes: string
}

const getDefaultOption = (item: TransferItemData): 'merge_suggested' | 'merge_manual' | 'create_new' => {
  if (item.completion_option) {
    return item.completion_option as 'merge_suggested' | 'merge_manual' | 'create_new'
  }
  if (item.suggested_match && item.suggested_match.confidence && item.suggested_match.confidence >= 70) {
    return 'merge_suggested'
  }
  return 'create_new'
}

const itemForms = reactive<ItemFormState[]>(
  (props.transferItems ?? []).map(item => ({
    transfer_item_id: item.id,
    completion_option: getDefaultOption(item),
    merge_with_item_id: item.merge_with_item_id ?? item.suggested_match?.id ?? null,
    destination_storage_location_id: item.destination_storage_location_id ?? null,
    new_item_name: item.new_item_name ?? item.source_item?.name ?? '',
    new_item_sku: item.new_item_sku ?? item.source_item?.sku ?? '',
    new_item_price: unitPriceInput(item.new_item_price ?? item.source_item?.price),
    new_item_notes: item.new_item_notes ?? '',
  }))
)

// "Receive into" choices for a line (see receiptStorageLocation.ts).
const storageChoicesFor = (itemForm: ItemFormState): StorageLocationChoice[] =>
  receiptStorageChoices(itemForm.completion_option, itemForm.merge_with_item_id, props.destinationItems)

// Keep each line's chosen location valid when its option or merge target changes.
watch(
  () => itemForms.map(f => `${f.completion_option}:${f.merge_with_item_id}`),
  () => {
    for (const itemForm of itemForms) {
      itemForm.destination_storage_location_id = resolveReceiptStorageLocation(
        itemForm.destination_storage_location_id, itemForm.completion_option, itemForm.merge_with_item_id,
        props.destinationItems,
      )
    }
  },
  { immediate: true },
)

// Legacy single-item form for backward compatibility
const defaultOption = computed(() => {
  if (props.suggestedMatch && props.suggestedMatch.confidence && props.suggestedMatch.confidence >= 70) {
    return 'merge_suggested';
  }
  return 'create_new';
});

const form = useForm({
  items: [] as ItemFormState[],
  // Legacy fields for single-item backward compatibility
  completion_option: (props.transfer.completion_option ?? defaultOption.value) as 'merge_suggested' | 'merge_manual' | 'create_new',
  merge_with_item_id: (props.transfer.merge_with_item_id ?? props.suggestedMatch?.id ?? null) as number | null,
  create_new_item: false,
  new_item_name: props.transfer.new_item_name ?? props.sourceItem?.name ?? '',
  new_item_sku: props.transfer.new_item_sku ?? props.sourceItem?.sku ?? '',
  new_item_price: unitPriceInput(props.transfer.new_item_price ?? props.sourceItem?.price),
  new_item_notes: props.transfer.new_item_notes ?? '',
})

const handleItemOptionChange = (index: number, option: 'merge_suggested' | 'merge_manual' | 'create_new') => {
  const itemForm = itemForms[index]
  const transferItem = props.transferItems?.[index]
  itemForm.completion_option = option

  if (option === 'merge_suggested' && transferItem?.suggested_match) {
    itemForm.merge_with_item_id = transferItem.suggested_match.id
  } else if (option === 'merge_manual') {
    itemForm.merge_with_item_id = null
  } else if (option === 'create_new') {
    itemForm.merge_with_item_id = null
    if (transferItem?.source_item) {
      itemForm.new_item_name = transferItem.source_item.name
      itemForm.new_item_sku = transferItem.source_item.sku || ''
      itemForm.new_item_price = unitPriceInput(transferItem.source_item.price)
      itemForm.new_item_notes = ''
    }
  }
}

// Legacy single-item handler
const handleCompletionOptionChange = (option: 'merge_suggested' | 'merge_manual' | 'create_new') => {
  form.completion_option = option;
  if (option === 'merge_suggested' && props.suggestedMatch) {
    form.merge_with_item_id = props.suggestedMatch.id;
  } else if (option === 'merge_manual') {
    form.merge_with_item_id = null;
  } else if (option === 'create_new') {
    form.merge_with_item_id = null;
    if (props.sourceItem) {
      form.new_item_name = props.sourceItem.name;
      form.new_item_sku = props.sourceItem.sku || '';
      form.new_item_price = unitPriceInput(props.sourceItem.price);
      form.new_item_notes = '';
    }
  }
  form.create_new_item = option === 'create_new'
}

const submit = () => {
  // Use multi-item format if we have transferItems
  if (props.transferItems && props.transferItems.length > 0) {
    form.items = itemForms.map(item => ({ ...item }))
  } else {
    form.create_new_item = form.completion_option === 'create_new'
  }
  form.post(route('locations.transfers.complete', [props.location.id, props.transfer.id]))
}

const hasSourceItem = computed(() => !!props.sourceItem || (props.transferItems?.some(ti => ti.source_item) ?? false))

// For receiver-initiated ad-hoc transfers where sender has approved:
// Saving receipt settings will auto-approve and complete the transfer in one step
const willAutoCompleteOnSave = computed(() =>
    !props.transfer.is_trusted_transfer &&
    props.transfer.status === 'pending' &&
    props.transfer.sender_approved_at &&
    !props.transfer.receiver_approved_at
)

const getConfidenceColor = (confidence: number) => {
  if (confidence >= 90) return 'bg-green-100 text-green-800';
  if (confidence >= 70) return 'bg-green-100 text-green-fg';
  if (confidence >= 50) return 'bg-yellow-100 text-yellow-800';
  return 'bg-gray-100 text-gray-700';
};

// Check if all items are configured
const allItemsConfigured = computed(() => {
  return itemForms.every(item => {
    if (item.completion_option === 'create_new') {
      return !!item.new_item_name
    }
    if (item.completion_option === 'merge_suggested' || item.completion_option === 'merge_manual') {
      return !!item.merge_with_item_id
    }
    return false
  })
})
</script>

<template>
  <Head :title="`Configure Receipt - ${location.name}`" />
  <AuthenticatedLayout>
    <template #header>
      <div class="flex items-center gap-4">
        <BackButton :href="route('locations.transfers.show', [location.id, transfer.id])" aria-label="Back to transfer details" />
        <h2 class="text-xl font-semibold leading-tight text-gray-800">Configure Receipt</h2>
      </div>
    </template>

    <div class="py-10">
      <div class="mx-auto max-w-4xl sm:px-6 lg:px-8">
        <!-- Step Indicator -->
        <div class="mb-8">
          <div class="flex items-center justify-center px-4">
            <div class="flex items-center flex-wrap justify-center gap-2 sm:gap-0">
              <div class="flex items-center text-link">
                <div class="flex h-8 w-8 sm:h-10 sm:w-10 items-center justify-center rounded-full bg-brand-600 text-white font-semibold text-sm sm:text-base">
                  1
                </div>
                <span class="ml-2 sm:ml-3 text-xs sm:text-sm font-medium">Review</span>
              </div>
              <svg class="mx-2 sm:mx-4 h-4 w-4 sm:h-5 sm:w-5 text-gray-500" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 5l7 7-7 7" />
              </svg>
              <div class="flex items-center text-link">
                <div class="flex h-8 w-8 sm:h-10 sm:w-10 items-center justify-center rounded-full bg-brand-600 text-white font-semibold text-sm sm:text-base">
                  2
                </div>
                <span class="ml-2 sm:ml-3 text-xs sm:text-sm font-medium">Configure</span>
              </div>
              <svg class="mx-2 sm:mx-4 h-4 w-4 sm:h-5 sm:w-5 text-gray-500" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 5l7 7-7 7" />
              </svg>
              <div class="flex items-center text-gray-500">
                <div class="flex h-8 w-8 sm:h-10 sm:w-10 items-center justify-center rounded-full border-2 border-gray-300 bg-surface font-semibold text-sm sm:text-base">
                  3
                </div>
                <span class="ml-2 sm:ml-3 text-xs sm:text-sm font-medium">Approve</span>
              </div>
            </div>
          </div>
        </div>

        <!-- Main Content Card -->
        <div class="overflow-hidden bg-surface shadow-lg sm:rounded-lg border border-gray-200">
          <div class="bg-brand-600 px-6 py-8 text-white">
            <h3 class="text-2xl font-bold">
              How would you like to receive {{ itemCount > 1 ? `these ${itemCount} items` : 'this item' }}?
            </h3>
            <p class="mt-2 text-white">
              Choose whether to merge with existing items or create new ones at <strong>{{ location.name }}</strong>.
              You can change this later before the transfer completes.
            </p>
          </div>

          <div class="p-8 space-y-6">
            <form @submit.prevent="submit" class="space-y-8">
              <!-- Multi-Item Configuration -->
              <div v-for="(itemForm, index) in itemForms" :key="itemForm.transfer_item_id" class="space-y-4">
                <!-- Item Header -->
                <div class="flex items-center gap-3 pb-2" :class="{ 'border-t pt-6': index > 0 }">
                  <div class="flex h-8 w-8 items-center justify-center rounded-full bg-brand-100 text-brand-fg font-semibold text-sm">
                    {{ index + 1 }}
                  </div>
                  <div class="flex-1">
                    <h4 class="text-lg font-semibold text-gray-900">
                      {{ transferItems?.[index]?.source_item?.name ?? 'Unknown Item' }}
                    </h4>
                    <p class="text-sm text-gray-500">
                      Quantity: {{ transferItems?.[index]?.quantity ?? 0 }}
                      <span v-if="transferItems?.[index]?.source_item?.sku"> · SKU: {{ transferItems[index].source_item.sku }}</span>
                      <span v-if="transferItems?.[index]?.source_item?.price"> · {{ formatUnitPrice(transferItems[index].source_item.price) }}</span>
                    </p>
                  </div>
                  <!-- Transfer Type Badge -->
                  <span :class="transferItems?.[index]?.transfer_type === 'loan' ? 'bg-amber-100 text-amber-800' : 'bg-green-100 text-green-800'"
                        class="inline-flex items-center px-2 py-1 rounded-full text-xs font-medium">
                    {{ transferItems?.[index]?.transfer_type === 'loan' ? 'Loan' : 'Permanent' }}
                  </span>
                  <span v-if="transferItems?.[index]?.transfer_type === 'loan' && transferItems?.[index]?.expected_return_at"
                        class="text-xs text-gray-500">
                    Return: {{ formatDate(transferItems[index].expected_return_at!, 'short') }}
                  </span>
                  <span v-if="transferItems?.[index]?.receipt_configured_at" class="inline-flex items-center px-2 py-1 rounded-full text-xs font-medium bg-green-100 text-green-800">
                    Configured
                  </span>
                </div>

                <!-- Receipt Options for this item -->
                <div class="space-y-3 pl-11">
                  <!-- Option 1: Merge with Suggested Match (if available) -->
                  <div v-if="transferItems?.[index]?.suggested_match"
                       class="border-2 rounded-lg p-4 cursor-pointer transition-all hover:shadow-sm"
                       :class="itemForm.completion_option === 'merge_suggested'
                           ? 'border-brand-500 bg-brand-50'
                           : 'border-gray-200 hover:border-brand-300 bg-surface'"
                       @click="handleItemOptionChange(index, 'merge_suggested')">
                    <div class="flex items-start gap-3">
                      <input type="radio" :id="`merge_suggested_${index}`" value="merge_suggested"
                             v-model="itemForm.completion_option"
                             @change="handleItemOptionChange(index, 'merge_suggested')"
                             class="mt-1 h-4 w-4 text-link focus:ring-brand-500" />
                      <div class="flex-1">
                        <div class="flex items-center gap-2">
                          <label :for="`merge_suggested_${index}`" class="font-medium text-gray-900 cursor-pointer">
                            Merge with Suggested Match
                          </label>
                          <span :class="['inline-flex items-center px-2 py-0.5 rounded-full text-xs font-bold', getConfidenceColor(transferItems[index].suggested_match?.confidence ?? 0)]">
                            {{ transferItems[index].suggested_match?.confidence ?? 0 }}% match
                          </span>
                        </div>
                        <p class="mt-1 text-sm text-gray-600">
                          {{ transferItems[index].suggested_match?.name }}
                          <span v-if="transferItems[index].suggested_match?.sku" class="text-gray-500">({{ transferItems[index].suggested_match.sku }})</span>
                        </p>
                      </div>
                    </div>
                  </div>

                  <!-- Option 2: Manual Merge -->
                  <div class="border-2 rounded-lg p-4 cursor-pointer transition-all hover:shadow-sm"
                       :class="itemForm.completion_option === 'merge_manual'
                           ? 'border-brand-500 bg-brand-50'
                           : 'border-gray-200 hover:border-brand-300 bg-surface'"
                       @click="handleItemOptionChange(index, 'merge_manual')">
                    <div class="flex items-start gap-3">
                      <input type="radio" :id="`merge_manual_${index}`" value="merge_manual"
                             v-model="itemForm.completion_option"
                             @change="handleItemOptionChange(index, 'merge_manual')"
                             class="mt-1 h-4 w-4 text-link focus:ring-brand-500" />
                      <div class="flex-1">
                        <label :for="`merge_manual_${index}`" class="font-medium text-gray-900 cursor-pointer">
                          Merge with Existing Item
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
                  <div class="border-2 rounded-lg p-4 cursor-pointer transition-all hover:shadow-sm"
                       :class="itemForm.completion_option === 'create_new'
                           ? 'border-brand-500 bg-brand-50'
                           : 'border-gray-200 hover:border-brand-300 bg-surface'"
                       @click="handleItemOptionChange(index, 'create_new')">
                    <div class="flex items-start gap-3">
                      <input type="radio" :id="`create_new_${index}`" value="create_new"
                             v-model="itemForm.completion_option"
                             @change="handleItemOptionChange(index, 'create_new')"
                             class="mt-1 h-4 w-4 text-link focus:ring-brand-500" />
                      <div class="flex-1">
                        <label :for="`create_new_${index}`" class="font-medium text-gray-900 cursor-pointer">
                          Create New Item
                        </label>
                        <div v-if="itemForm.completion_option === 'create_new'" class="mt-3 space-y-3" @click.stop>
                          <div>
                            <InputLabel :for="`new_item_name_${index}`" value="Item Name *" class="text-sm font-medium text-gray-700" />
                            <TextInput :id="`new_item_name_${index}`" v-model="itemForm.new_item_name"
                                       class="mt-1 block w-full" placeholder="Enter item name" />
                          </div>
                          <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
                            <div>
                              <InputLabel :for="`new_item_sku_${index}`" value="SKU" class="text-sm font-medium text-gray-700" />
                              <TextInput :id="`new_item_sku_${index}`" v-model="itemForm.new_item_sku"
                                         class="mt-1 block w-full" placeholder="Optional" />
                            </div>
                            <div>
                              <InputLabel :for="`new_item_price_${index}`" value="Price" class="text-sm font-medium text-gray-700" />
                              <TextInput :id="`new_item_price_${index}`" type="number" step="0.0001"
                                         v-model="itemForm.new_item_price as any"
                                         class="mt-1 block w-full" placeholder="0.00" />
                            </div>
                          </div>
                        </div>
                      </div>
                    </div>
                  </div>

                  <!-- Destination storage location -->
                  <ReceiveIntoSelect
                    :id="`destination_storage_location_${index}`"
                    v-model="itemForm.destination_storage_location_id"
                    :choices="storageChoicesFor(itemForm)"
                    :error="(form.errors as Record<string, string>)[`items.${index}.destination_storage_location_id`]"
                  />
                </div>
              </div>

              <InputError :message="(form.errors as Record<string, string>).error" />

              <!-- Action Buttons -->
              <div class="flex flex-col sm:flex-row items-stretch sm:items-center justify-between gap-3 pt-6 border-t border-gray-200">
                <Link :href="route('locations.transfers.show', [location.id, transfer.id])" class="w-full sm:w-auto">
                  <SecondaryButton type="button" class="w-full min-h-[44px] justify-center">
                    <svg class="h-4 w-4 mr-2" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                      <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M15 19l-7-7 7-7" />
                    </svg>
                    Back to Transfer
                  </SecondaryButton>
                </Link>
                <PrimaryButton :disabled="form.processing || !allItemsConfigured" :class="[willAutoCompleteOnSave ? 'bg-green-600 hover:bg-green-700' : '', 'px-8 py-3 text-base min-h-[44px] w-full sm:w-auto justify-center']">
                  <svg v-if="!form.processing" class="h-5 w-5 mr-2" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M5 13l4 4L19 7" />
                  </svg>
                  <svg v-else class="animate-spin h-5 w-5 mr-2" fill="none" viewBox="0 0 24 24">
                    <circle class="opacity-25" cx="12" cy="12" r="10" stroke="currentColor" stroke-width="4"></circle>
                    <path class="opacity-75" fill="currentColor" d="M4 12a8 8 0 018-8V0C5.373 0 0 5.373 0 12h4zm2 5.291A7.962 7.962 0 014 12H0c0 3.042 1.135 5.824 3 7.938l3-2.647z"></path>
                  </svg>
                  {{ willAutoCompleteOnSave ? `Save & Complete Transfer (${itemCount} item${itemCount > 1 ? 's' : ''})` : 'Save Receipt Settings' }}
                </PrimaryButton>
              </div>
            </form>
          </div>
        </div>

        <!-- Help Text -->
        <div :class="[willAutoCompleteOnSave ? 'bg-green-50 border-green-200' : 'bg-blue-50 border-blue-200', 'mt-6 rounded-lg border p-4']">
          <div class="flex items-start gap-3">
            <svg :class="[willAutoCompleteOnSave ? 'text-green-fg' : 'text-blue-fg', 'h-5 w-5 mt-0.5']" fill="none" stroke="currentColor" viewBox="0 0 24 24">
              <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M13 16h-1v-4h-1m1-4h.01M21 12a9 9 0 11-18 0 9 9 0 0118 0z" />
            </svg>
            <div :class="[willAutoCompleteOnSave ? 'text-green-800' : 'text-blue-800', 'text-sm']">
              <p class="font-medium">What happens next?</p>
              <p v-if="willAutoCompleteOnSave" class="mt-1">The sender has already approved. When you save these settings, your approval will be recorded automatically and the transfer will complete immediately.</p>
              <p v-else class="mt-1">After saving these settings, you'll be able to approve the transfer. The transfer will complete once both parties have approved.</p>
            </div>
          </div>
        </div>
      </div>
    </div>
  </AuthenticatedLayout>
</template>
