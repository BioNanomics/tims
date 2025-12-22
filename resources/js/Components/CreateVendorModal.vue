<script setup lang="ts">
import { ref, watch } from 'vue';
import Modal from '@/Components/Modal.vue';
import InputLabel from '@/Components/InputLabel.vue';
import TextInput from '@/Components/TextInput.vue';
import InputError from '@/Components/InputError.vue';
import PrimaryButton from '@/Components/PrimaryButton.vue';
import SecondaryButton from '@/Components/SecondaryButton.vue';
import Checkbox from '@/Components/Checkbox.vue';
import { usePage } from '@inertiajs/vue3';

interface Vendor {
    id: number;
    name: string;
    is_global: boolean;
    website?: string;
    customer_service_email?: string;
    customer_service_phone?: string;
    sales_email?: string;
    sales_phone?: string;
}

const props = defineProps<{
    show: boolean;
    locationId: number;
}>();

const emit = defineEmits<{
    close: [];
    vendorCreated: [vendor: Vendor];
}>();

const page = usePage();
const isSystemAdmin = page.props.auth?.isGlobalAdmin ?? false;

const form = ref({
    name: '',
    website: '',
    customer_service_email: '',
    customer_service_phone: '',
    sales_email: '',
    sales_phone: '',
    is_global: false,
});

const errors = ref<Record<string, string[]>>({});
const processing = ref(false);
const successMessage = ref('');

// Reset form when modal is closed
watch(() => props.show, (newValue) => {
    if (!newValue) {
        // Reset after animation completes
        setTimeout(() => {
            form.value = {
                name: '',
                website: '',
                customer_service_email: '',
                customer_service_phone: '',
                sales_email: '',
                sales_phone: '',
                is_global: false,
            };
            errors.value = {};
            successMessage.value = '';
        }, 300);
    }
});

const submit = async () => {
    processing.value = true;
    errors.value = {};
    successMessage.value = '';

    try {
        const response = await window.axios.post(
            route('locations.vendors.store-quick', props.locationId),
            form.value
        );

        successMessage.value = response.data.message;
        
        // Show success message briefly, then emit the created vendor
        setTimeout(() => {
            emit('vendorCreated', response.data.vendor);
            emit('close');
        }, 800);
    } catch (error: any) {
        if (error.response?.status === 422) {
            errors.value = error.response.data.errors || {};
        } else {
            errors.value = {
                general: ['An error occurred while creating the vendor. Please try again.'],
            };
        }
    } finally {
        processing.value = false;
    }
};

const close = () => {
    if (!processing.value) {
        emit('close');
    }
};
</script>

<template>
    <Modal :show="show" @close="close" max-width="lg" :closeable="!processing">
        <div class="p-6">
            <h2 class="text-lg font-medium text-gray-900 mb-4">
                Create New Vendor
            </h2>

            <!-- Success Message -->
            <div v-if="successMessage" class="mb-4 p-3 bg-green-50 border border-green-200 rounded-md">
                <p class="text-sm text-green-800">{{ successMessage }}</p>
            </div>

            <!-- General Error -->
            <div v-if="errors.general" class="mb-4 p-3 bg-red-50 border border-red-200 rounded-md">
                <p class="text-sm text-red-800">{{ errors.general[0] }}</p>
            </div>

            <form @submit.prevent="submit" class="space-y-4">
                <!-- Name -->
                <div>
                    <InputLabel for="vendor_name" value="Name *" />
                    <TextInput
                        id="vendor_name"
                        v-model="form.name"
                        type="text"
                        class="mt-1 block w-full"
                        :disabled="processing"
                        required
                        autofocus
                    />
                    <InputError v-if="errors.name" :message="errors.name[0]" class="mt-2" />
                </div>

                <!-- Website -->
                <div>
                    <InputLabel for="vendor_website" value="Website" />
                    <TextInput
                        id="vendor_website"
                        v-model="form.website"
                        type="url"
                        class="mt-1 block w-full"
                        :disabled="processing"
                        placeholder="https://example.com"
                    />
                    <InputError v-if="errors.website" :message="errors.website[0]" class="mt-2" />
                </div>

                <!-- Customer Service Email -->
                <div>
                    <InputLabel for="vendor_cs_email" value="Customer Service Email" />
                    <TextInput
                        id="vendor_cs_email"
                        v-model="form.customer_service_email"
                        type="email"
                        class="mt-1 block w-full"
                        :disabled="processing"
                    />
                    <InputError v-if="errors.customer_service_email" :message="errors.customer_service_email[0]" class="mt-2" />
                </div>

                <!-- Customer Service Phone -->
                <div>
                    <InputLabel for="vendor_cs_phone" value="Customer Service Phone" />
                    <TextInput
                        id="vendor_cs_phone"
                        v-model="form.customer_service_phone"
                        type="tel"
                        class="mt-1 block w-full"
                        :disabled="processing"
                    />
                    <InputError v-if="errors.customer_service_phone" :message="errors.customer_service_phone[0]" class="mt-2" />
                </div>

                <!-- Sales Email -->
                <div>
                    <InputLabel for="vendor_sales_email" value="Sales Email" />
                    <TextInput
                        id="vendor_sales_email"
                        v-model="form.sales_email"
                        type="email"
                        class="mt-1 block w-full"
                        :disabled="processing"
                    />
                    <InputError v-if="errors.sales_email" :message="errors.sales_email[0]" class="mt-2" />
                </div>

                <!-- Sales Phone -->
                <div>
                    <InputLabel for="vendor_sales_phone" value="Sales Phone" />
                    <TextInput
                        id="vendor_sales_phone"
                        v-model="form.sales_phone"
                        type="tel"
                        class="mt-1 block w-full"
                        :disabled="processing"
                    />
                    <InputError v-if="errors.sales_phone" :message="errors.sales_phone[0]" class="mt-2" />
                </div>

                <!-- Global Vendor Option -->
                <div class="rounded-lg border border-gray-200 p-4">
                    <div class="flex items-start">
                        <Checkbox
                            id="vendor_is_global"
                            v-model:checked="form.is_global"
                            :disabled="processing"
                        />
                        <div class="ml-3">
                            <InputLabel for="vendor_is_global" class="font-medium">
                                {{ isSystemAdmin ? 'Create as Global Vendor' : 'Request Global Vendor Status' }}
                            </InputLabel>
                            <p class="text-sm text-gray-600 mt-1">
                                <template v-if="isSystemAdmin">
                                    Global vendors are available to all locations in the system.
                                </template>
                                <template v-else>
                                    Request this vendor to be available to all locations. A system administrator will review your request.
                                    <span class="block mt-1 text-amber-600">
                                        The vendor will be created as a local vendor until approved.
                                    </span>
                                </template>
                            </p>
                        </div>
                    </div>
                </div>
                <InputError v-if="errors.is_global" :message="errors.is_global[0]" class="mt-2" />

                <!-- Actions -->
                <div class="flex items-center justify-end gap-4 mt-6">
                    <SecondaryButton @click="close" :disabled="processing">
                        Cancel
                    </SecondaryButton>
                    <PrimaryButton :disabled="processing">
                        {{ processing ? 'Creating...' : (form.is_global && !isSystemAdmin ? 'Create & Request Global Status' : 'Create Vendor') }}
                    </PrimaryButton>
                </div>
            </form>
        </div>
    </Modal>
</template>

