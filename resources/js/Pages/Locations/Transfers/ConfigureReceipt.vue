<script setup lang="ts">
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import { Head, Link, useForm } from '@inertiajs/vue3';
import PrimaryButton from '@/Components/PrimaryButton.vue';
import SecondaryButton from '@/Components/SecondaryButton.vue';
import InputLabel from '@/Components/InputLabel.vue';
import InputError from '@/Components/InputError.vue';
import TextInput from '@/Components/TextInput.vue';
import { computed } from 'vue';

interface Location { id: number; name: string }
interface Item { id: number; name: string; sku: string | null; quantity_on_hand: number; price?: number | null }
interface SuggestedMatch extends Item { confidence?: number }

const props = defineProps<{
  location: Location
  transfer: any
  destinationItems: Item[]
  suggestedMatch: SuggestedMatch | null
  sourceItem: Item | null
}>()

const defaultOption = computed(() => {
  if (props.suggestedMatch && props.suggestedMatch.confidence && props.suggestedMatch.confidence >= 70) {
    return 'merge_suggested';
  }
  return 'create_new';
});

const form = useForm({
  completion_option: (props.transfer.completion_option ?? defaultOption.value) as 'merge_suggested' | 'merge_manual' | 'create_new',
  merge_with_item_id: (props.transfer.merge_with_item_id ?? props.suggestedMatch?.id ?? null) as number | null,
  create_new_item: false, // derived below
  new_item_name: props.transfer.new_item_name ?? props.sourceItem?.name ?? '',
  new_item_sku: props.transfer.new_item_sku ?? props.sourceItem?.sku ?? '',
  new_item_price: props.transfer.new_item_price ?? props.sourceItem?.price ?? null,
  new_item_notes: props.transfer.new_item_notes ?? '',
})

// Keep create_new_item in sync with completion_option
const syncCreateNew = () => {
  form.create_new_item = form.completion_option === 'create_new'
}
syncCreateNew()

const handleCompletionOptionChange = (option: 'merge_suggested' | 'merge_manual' | 'create_new') => {
  form.completion_option = option;

  if (option === 'merge_suggested' && props.suggestedMatch) {
    form.merge_with_item_id = props.suggestedMatch.id;
  } else if (option === 'merge_manual') {
    form.merge_with_item_id = null;
  } else if (option === 'create_new') {
    form.merge_with_item_id = null;
    // Pre-fill new item fields from source item
    if (props.sourceItem) {
      form.new_item_name = props.sourceItem.name;
      form.new_item_sku = props.sourceItem.sku || '';
      form.new_item_price = props.sourceItem.price ?? null;
      form.new_item_notes = '';
    }
  }
  syncCreateNew();
};

const submit = () => {
  // Map selection to expected payload for backend complete() which also supports saving while pending
  syncCreateNew()
  form.post(route('locations.transfers.complete', [props.location.id, props.transfer.id]))
}

const hasSourceItem = computed(() => !!props.sourceItem)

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
  if (confidence >= 70) return 'bg-green-100 text-green-700';
  if (confidence >= 50) return 'bg-yellow-100 text-yellow-800';
  return 'bg-gray-100 text-gray-700';
};
</script>

<template>
  <Head :title="`Configure Receipt - ${location.name}`" />
  <AuthenticatedLayout>
    <template #header>
      <div class="flex items-center gap-4">
        <Link :href="route('locations.transfers.show', [location.id, transfer.id])">
          <svg class="h-6 w-6 text-gray-600" fill="none" stroke="currentColor" viewBox="0 0 24 24">
            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M15 19l-7-7 7-7" />
          </svg>
        </Link>
        <h2 class="text-xl font-semibold leading-tight text-gray-800">Configure Receipt</h2>
      </div>
    </template>

    <div class="py-10">
      <div class="mx-auto max-w-4xl sm:px-6 lg:px-8">
        <!-- Step Indicator -->
        <div class="mb-8">
          <div class="flex items-center justify-center">
            <div class="flex items-center">
              <div class="flex items-center text-indigo-600">
                <div class="flex h-10 w-10 items-center justify-center rounded-full bg-indigo-600 text-white font-semibold">
                  1
                </div>
                <span class="ml-3 text-sm font-medium">Review Transfer</span>
              </div>
              <svg class="mx-4 h-5 w-5 text-gray-400" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 5l7 7-7 7" />
              </svg>
              <div class="flex items-center text-indigo-600">
                <div class="flex h-10 w-10 items-center justify-center rounded-full bg-indigo-600 text-white font-semibold">
                  2
                </div>
                <span class="ml-3 text-sm font-medium">Configure Receipt</span>
              </div>
              <svg class="mx-4 h-5 w-5 text-gray-400" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 5l7 7-7 7" />
              </svg>
              <div class="flex items-center text-gray-400">
                <div class="flex h-10 w-10 items-center justify-center rounded-full border-2 border-gray-300 bg-white font-semibold">
                  3
                </div>
                <span class="ml-3 text-sm font-medium">Approve</span>
              </div>
            </div>
          </div>
        </div>

        <!-- Main Content Card -->
        <div class="overflow-hidden bg-white shadow-lg sm:rounded-lg border border-gray-200">
          <div class="bg-gradient-to-r from-indigo-500 to-indigo-600 px-6 py-8 text-white">
            <h3 class="text-2xl font-bold">How would you like to receive these items?</h3>
            <p class="mt-2 text-indigo-100">
              Choose whether to merge with an existing item or create a new one at <strong>{{ location.name }}</strong>.
              You can change this later before the transfer completes.
            </p>
          </div>

          <div class="p-8 space-y-6">
            <!-- Source Item Info (if available) -->
            <div v-if="hasSourceItem && sourceItem" class="rounded-lg bg-gray-50 border border-gray-200 p-5">
              <div class="flex items-start gap-3">
                <svg class="h-6 w-6 text-gray-400 mt-0.5" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                  <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M20 7l-8-4-8 4m16 0l-8 4m8-4v10l-8 4m0-10L4 7m8 4v10M4 7v10l8 4" />
                </svg>
                <div class="flex-1">
                  <h4 class="text-sm font-medium text-gray-900">Incoming Item</h4>
                  <p class="mt-1 text-base font-semibold text-gray-900">{{ sourceItem.name }}</p>
                  <div class="mt-1 flex gap-4 text-sm text-gray-600">
                    <span v-if="sourceItem.sku">SKU: {{ sourceItem.sku }}</span>
                    <span v-if="sourceItem.price">Price: ${{ sourceItem.price }}</span>
                  </div>
                </div>
              </div>
            </div>

            <!-- No Source Item Yet -->
            <div v-else class="rounded-lg border-2 border-dashed border-amber-300 bg-amber-50 p-5">
              <div class="flex items-start gap-3">
                <svg class="h-6 w-6 text-amber-500 mt-0.5" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                  <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 8v4l3 3m6-3a9 9 0 11-18 0 9 9 0 0118 0z" />
                </svg>
                <div>
                  <h4 class="text-sm font-medium text-amber-900">Waiting for Sender</h4>
                  <p class="mt-1 text-sm text-amber-800">
                    The sender hasn't selected an item yet. You can still configure your preferred receipt option now, and we'll save it for when they do.
                  </p>
                </div>
              </div>
            </div>

            <form @submit.prevent="submit" class="space-y-6">
              <!-- Receipt Options -->
              <div class="space-y-4">
                <h4 class="text-lg font-semibold text-gray-900">Select Receipt Option</h4>

                <!-- Option 1: Merge with Suggested Match (if available) -->
                <div v-if="suggestedMatch"
                     class="border-2 rounded-xl p-6 cursor-pointer transition-all hover:shadow-md"
                     :class="form.completion_option === 'merge_suggested'
                         ? 'border-indigo-500 bg-indigo-50 ring-2 ring-indigo-500 shadow-md'
                         : 'border-gray-300 hover:border-indigo-300 bg-white'"
                     @click="handleCompletionOptionChange('merge_suggested')">
                  <div class="flex items-start gap-4">
                    <input
                      type="radio"
                      id="merge_suggested"
                      value="merge_suggested"
                      v-model="form.completion_option"
                      @change="handleCompletionOptionChange('merge_suggested')"
                      class="mt-1.5 h-5 w-5 text-indigo-600 focus:ring-indigo-500"
                    />
                    <div class="flex-1">
                      <div class="flex items-center gap-2">
                        <label for="merge_suggested" class="text-lg font-semibold text-gray-900 cursor-pointer">
                          Merge with Suggested Match
                        </label>
                        <span :class="['inline-flex items-center px-3 py-1 rounded-full text-xs font-bold', getConfidenceColor(suggestedMatch.confidence ?? 0)]">
                          {{ suggestedMatch.confidence ?? 0 }}% match
                        </span>
                      </div>
                      <p class="mt-2 text-sm text-gray-700">
                        Add quantity to existing item: <strong class="text-gray-900">{{ suggestedMatch.name }}</strong>
                        <span v-if="suggestedMatch.sku" class="text-gray-600">(SKU: {{ suggestedMatch.sku }})</span>
                      </p>
                      <div class="mt-3 flex items-center gap-4 text-sm text-gray-600">
                        <span class="flex items-center gap-1">
                          <svg class="h-4 w-4" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M20 7l-8-4-8 4m16 0l-8 4m8-4v10l-8 4m0-10L4 7m8 4v10M4 7v10l8 4" />
                          </svg>
                          Current quantity: {{ suggestedMatch.quantity_on_hand }} units
                        </span>
                        <span v-if="suggestedMatch.price" class="flex items-center gap-1">
                          <svg class="h-4 w-4" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 8c-1.657 0-3 .895-3 2s1.343 2 3 2 3 .895 3 2-1.343 2-3 2m0-8c1.11 0 2.08.402 2.599 1M12 8V7m0 1v8m0 0v1m0-1c-1.11 0-2.08-.402-2.599-1M21 12a9 9 0 11-18 0 9 9 0 0118 0z" />
                          </svg>
                          Price: ${{ suggestedMatch.price }}
                        </span>
                      </div>
                    </div>
                  </div>
                </div>

                <!-- Option 2: Manual Merge -->
                <div
                     class="border-2 rounded-xl p-6 cursor-pointer transition-all hover:shadow-md"
                     :class="form.completion_option === 'merge_manual'
                         ? 'border-indigo-500 bg-indigo-50 ring-2 ring-indigo-500 shadow-md'
                         : 'border-gray-300 hover:border-indigo-300 bg-white'"
                     @click="handleCompletionOptionChange('merge_manual')">
                  <div class="flex items-start gap-4">
                    <input
                      type="radio"
                      id="merge_manual"
                      value="merge_manual"
                      v-model="form.completion_option"
                      @change="handleCompletionOptionChange('merge_manual')"
                      class="mt-1.5 h-5 w-5 text-indigo-600 focus:ring-indigo-500"
                    />
                    <div class="flex-1">
                      <label for="merge_manual" class="text-lg font-semibold text-gray-900 cursor-pointer">
                        Merge with Existing Item (Manual Selection)
                      </label>
                      <p class="mt-2 text-sm text-gray-700">
                        Choose a specific item from your inventory to merge with
                      </p>

                      <!-- Manual item selector (shown when this option is selected) -->
                      <div v-if="form.completion_option === 'merge_manual'" class="mt-4">
                        <InputLabel for="merge_with_item_id" value="Select destination item" class="text-sm font-medium text-gray-900" />
                        <select
                          id="merge_with_item_id"
                          v-model="form.merge_with_item_id"
                          class="mt-2 block w-full rounded-lg border-gray-300 shadow-sm focus:border-indigo-500 focus:ring-indigo-500 text-base"
                          @click.stop>
                          <option :value="null">— Select an item —</option>
                          <option v-for="item in destinationItems" :key="item.id" :value="item.id">
                            {{ item.name }}<span v-if="item.sku"> (SKU: {{ item.sku }})</span> — {{ item.quantity_on_hand }} units
                          </option>
                        </select>
                        <InputError :message="form.errors.merge_with_item_id" class="mt-2" />
                      </div>
                    </div>
                  </div>
                </div>

                <!-- Option 3: Create New Item -->
                <div
                     class="border-2 rounded-xl p-6 cursor-pointer transition-all hover:shadow-md"
                     :class="form.completion_option === 'create_new'
                         ? 'border-indigo-500 bg-indigo-50 ring-2 ring-indigo-500 shadow-md'
                         : 'border-gray-300 hover:border-indigo-300 bg-white'"
                     @click="handleCompletionOptionChange('create_new')">
                  <div class="flex items-start gap-4">
                    <input
                      type="radio"
                      id="create_new"
                      value="create_new"
                      v-model="form.completion_option"
                      @change="handleCompletionOptionChange('create_new')"
                      class="mt-1.5 h-5 w-5 text-indigo-600 focus:ring-indigo-500"
                    />
                    <div class="flex-1">
                      <label for="create_new" class="text-lg font-semibold text-gray-900 cursor-pointer">
                        Create New Item
                      </label>
                      <p class="mt-2 text-sm text-gray-700">
                        Add this as a brand new item in your inventory
                      </p>

                      <!-- New item fields (shown when this option is selected) -->
                      <div v-if="form.completion_option === 'create_new'" class="mt-4 space-y-4" @click.stop>
                        <div>
                          <InputLabel for="new_item_name" value="Item Name *" class="text-sm font-medium text-gray-900" />
                          <TextInput
                            id="new_item_name"
                            v-model="form.new_item_name"
                            class="mt-2 block w-full"
                            placeholder="Enter item name"
                          />
                          <InputError :message="form.errors.new_item_name" class="mt-2" />
                        </div>

                        <div class="grid grid-cols-1 gap-4 sm:grid-cols-2">
                          <div>
                            <InputLabel for="new_item_sku" value="SKU" class="text-sm font-medium text-gray-900" />
                            <TextInput
                              id="new_item_sku"
                              v-model="form.new_item_sku"
                              class="mt-2 block w-full"
                              placeholder="Optional"
                            />
                          </div>
                          <div>
                            <InputLabel for="new_item_price" value="Price" class="text-sm font-medium text-gray-900" />
                            <TextInput
                              id="new_item_price"
                              type="number"
                              step="0.01"
                              v-model="form.new_item_price as any"
                              class="mt-2 block w-full"
                              placeholder="0.00"
                            />
                          </div>
                        </div>

                        <div>
                          <InputLabel for="new_item_notes" value="Notes" class="text-sm font-medium text-gray-900" />
                          <TextInput
                            id="new_item_notes"
                            v-model="form.new_item_notes"
                            class="mt-2 block w-full"
                            placeholder="Optional notes"
                          />
                        </div>
                      </div>
                    </div>
                  </div>
                </div>
              </div>

              <!-- Action Buttons -->
              <div class="flex items-center justify-between pt-6 border-t border-gray-200">
                <Link :href="route('locations.transfers.show', [location.id, transfer.id])">
                  <SecondaryButton type="button">
                    <svg class="h-4 w-4 mr-2" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                      <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M15 19l-7-7 7-7" />
                    </svg>
                    Back to Transfer
                  </SecondaryButton>
                </Link>
                <PrimaryButton :disabled="form.processing" :class="[willAutoCompleteOnSave ? 'bg-green-600 hover:bg-green-700' : '', 'px-8 py-3 text-base']">
                  <svg v-if="!form.processing" class="h-5 w-5 mr-2" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M5 13l4 4L19 7" />
                  </svg>
                  <svg v-else class="animate-spin h-5 w-5 mr-2" fill="none" viewBox="0 0 24 24">
                    <circle class="opacity-25" cx="12" cy="12" r="10" stroke="currentColor" stroke-width="4"></circle>
                    <path class="opacity-75" fill="currentColor" d="M4 12a8 8 0 018-8V0C5.373 0 0 5.373 0 12h4zm2 5.291A7.962 7.962 0 014 12H0c0 3.042 1.135 5.824 3 7.938l3-2.647z"></path>
                  </svg>
                  {{ willAutoCompleteOnSave ? 'Save & Complete Transfer' : 'Save Receipt Settings' }}
                </PrimaryButton>
              </div>
            </form>
          </div>
        </div>

        <!-- Help Text -->
        <div :class="[willAutoCompleteOnSave ? 'bg-green-50 border-green-200' : 'bg-blue-50 border-blue-200', 'mt-6 rounded-lg border p-4']">
          <div class="flex items-start gap-3">
            <svg :class="[willAutoCompleteOnSave ? 'text-green-500' : 'text-blue-500', 'h-5 w-5 mt-0.5']" fill="none" stroke="currentColor" viewBox="0 0 24 24">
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
