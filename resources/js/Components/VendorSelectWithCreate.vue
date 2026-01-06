<script setup lang="ts">
import { ref, watch } from 'vue';
import CreateVendorModal from '@/Components/CreateVendorModal.vue';

interface Vendor {
    id: number;
    name: string;
    is_global: boolean;
    website?: string | null;
    customer_service_email?: string | null;
    customer_service_phone?: string | null;
}

const props = defineProps<{
    modelValue: number | string;
    vendors: Vendor[];
    locationId: number;
    canCreateVendor?: boolean;
    disabled?: boolean;
    required?: boolean;
    id?: string;
    selectClass?: string;
}>();

const emit = defineEmits<{
    'update:modelValue': [value: number | string];
    'vendorCreated': [vendor: Vendor];
}>();

const CREATE_NEW_VALUE = '__create_new__';
const showCreateModal = ref(false);
const internalValue = ref(props.modelValue);

// Watch for external changes to modelValue
watch(() => props.modelValue, (newValue) => {
    internalValue.value = newValue;
});

// Handle select change
const handleChange = (event: Event) => {
    const target = event.target as HTMLSelectElement;
    const value = target.value;

    if (value === CREATE_NEW_VALUE) {
        // Open the create modal
        showCreateModal.value = true;
        // Reset the select to previous value
        internalValue.value = props.modelValue;
    } else {
        // Update the value normally
        const numericValue = value === '' ? '' : Number(value);
        internalValue.value = numericValue;
        emit('update:modelValue', numericValue);
    }
};

// Handle vendor creation
const handleVendorCreated = (vendor: Vendor) => {
    // Emit the vendor-created event so parent can add it to the list
    emit('vendorCreated', vendor);
    // Select the newly created vendor
    internalValue.value = vendor.id;
    emit('update:modelValue', vendor.id);
};

const closeModal = () => {
    showCreateModal.value = false;
};
</script>

<template>
    <div>
        <select
            :id="id"
            :value="internalValue"
            @change="handleChange"
            :class="selectClass || 'mt-1 block w-full border-gray-300 focus:border-indigo-500 focus:ring-indigo-500 rounded-md shadow-sm'"
            :disabled="disabled"
            :required="required"
        >
            <option value="">Select...</option>
            
            <!-- Global Vendors -->
            <optgroup v-if="vendors.filter(v => v.is_global).length > 0" label="Global">
                <option 
                    v-for="vendor in vendors.filter(v => v.is_global)" 
                    :key="vendor.id" 
                    :value="vendor.id"
                >
                    {{ vendor.name }}
                </option>
            </optgroup>
            
            <!-- Local Vendors -->
            <optgroup v-if="vendors.filter(v => !v.is_global).length > 0" label="Local">
                <option 
                    v-for="vendor in vendors.filter(v => !v.is_global)" 
                    :key="vendor.id" 
                    :value="vendor.id"
                >
                    {{ vendor.name }}
                </option>
            </optgroup>
            
            <!-- Create New Option (only if user has permission) -->
            <option v-if="canCreateVendor !== false" :value="CREATE_NEW_VALUE" class="font-semibold">
                + Create New Vendor
            </option>
        </select>

        <!-- Create Vendor Modal -->
        <CreateVendorModal
            :show="showCreateModal"
            :location-id="locationId"
            @close="closeModal"
            @vendor-created="handleVendorCreated"
        />
    </div>
</template>

