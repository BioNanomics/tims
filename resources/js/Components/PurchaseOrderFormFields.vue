<script setup lang="ts">
import InputLabel from '@/Components/InputLabel.vue';
import TextInput from '@/Components/TextInput.vue';
import InputError from '@/Components/InputError.vue';
import VendorSelectWithCreate from '@/Components/VendorSelectWithCreate.vue';

export type PurchaseOrderFormFieldsVendor = {
    id: number;
    name: string;
    is_global: boolean;
};

type FormFields = {
    /** Inertia / select may use string or number while editing. */
    vendor_id: number | string | '';
    order_date: string;
    expected_delivery_date: string;
    vendor_order_number: string;
    tracking_number: string;
    notes: string;
    confirmation_file: File | null;
    errors: Record<string, unknown>;
};

const props = defineProps<{
    form: FormFields;
    locationId: number;
    vendors: PurchaseOrderFormFieldsVendor[];
    canCreateVendor?: boolean;
    /** When set, shows current filename and replace hint (edit mode). */
    existingConfirmationFilePath?: string | null;
    onConfirmationFileChange: (event: Event) => void;
}>();

function formError(key: string): string | undefined {
    const v = (props.form.errors as Record<string, unknown>)[key];
    return typeof v === 'string' ? v : undefined;
}

const canCreate = props.canCreateVendor ?? true;
</script>

<template>
    <div class="space-y-6">
        <div>
            <InputLabel for="vendor_id" value="Vendor *" />
            <VendorSelectWithCreate
                v-model="form.vendor_id"
                :vendors="vendors"
                :location-id="locationId"
                :can-create-vendor="canCreate"
                id="vendor_id"
                required
            />
            <InputError :message="formError('vendor_id')" class="mt-2" />
        </div>

        <div class="grid grid-cols-1 md:grid-cols-2 gap-6">
            <div>
                <InputLabel for="order_date" value="Order Date *" />
                <TextInput
                    id="order_date"
                    v-model="form.order_date"
                    type="date"
                    class="mt-1 block w-full min-h-[44px]"
                    required
                />
                <InputError :message="formError('order_date')" class="mt-2" />
            </div>

            <div>
                <InputLabel for="expected_delivery_date" value="Expected Delivery Date (Optional)" />
                <TextInput
                    id="expected_delivery_date"
                    v-model="form.expected_delivery_date"
                    type="date"
                    class="mt-1 block w-full min-h-[44px]"
                />
                <InputError :message="formError('expected_delivery_date')" class="mt-2" />
            </div>
        </div>

        <div class="grid grid-cols-1 md:grid-cols-2 gap-6">
            <div>
                <InputLabel for="vendor_order_number" value="Order Number (Optional)" />
                <TextInput
                    id="vendor_order_number"
                    v-model="form.vendor_order_number"
                    type="text"
                    class="mt-1 block w-full min-h-[44px]"
                    placeholder="Vendor's order reference number"
                />
                <InputError :message="formError('vendor_order_number')" class="mt-2" />
            </div>

            <div>
                <InputLabel for="tracking_number" value="Tracking Number (Optional)" />
                <TextInput
                    id="tracking_number"
                    v-model="form.tracking_number"
                    type="text"
                    class="mt-1 block w-full min-h-[44px]"
                />
                <InputError :message="formError('tracking_number')" class="mt-2" />
            </div>
        </div>

        <div>
            <InputLabel for="notes" value="Notes (Optional)" />
            <textarea
                id="notes"
                v-model="form.notes"
                class="mt-1 block w-full min-h-[88px] border-gray-300 focus:border-indigo-500 focus:ring-indigo-500 rounded-md shadow-sm"
                rows="3"
            ></textarea>
            <InputError :message="formError('notes')" class="mt-2" />
        </div>

        <div>
            <InputLabel for="confirmation_file" value="Order Confirmation/Receipt (Optional)" />
            <div v-if="existingConfirmationFilePath" class="mb-2 text-sm text-gray-600">
                Current file: {{ existingConfirmationFilePath.split('/').pop() }}
            </div>
            <input
                id="confirmation_file"
                type="file"
                accept=".pdf,.png,.jpg,.jpeg"
                @change="onConfirmationFileChange"
                class="mt-1 block w-full text-sm text-gray-500
                    file:mr-4 file:py-2 file:px-4
                    file:rounded-md file:border-0
                    file:text-sm file:font-semibold
                    file:bg-indigo-50 file:text-indigo-700
                    hover:file:bg-indigo-100
                    file:min-h-[44px]"
            />
            <p class="mt-1 text-sm text-gray-500">
                <template v-if="existingConfirmationFilePath">
                    Accepted formats: PDF, PNG, JPG, JPEG (Max 10MB). Upload a new file to replace the existing one.
                </template>
                <template v-else>Accepted formats: PDF, PNG, JPG, JPEG (Max 10MB)</template>
            </p>
            <InputError :message="formError('confirmation_file')" class="mt-2" />
        </div>
    </div>
</template>
