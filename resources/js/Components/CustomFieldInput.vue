<script setup lang="ts">
import { computed, ref, watch } from 'vue';
import InputLabel from '@/Components/InputLabel.vue';
import TextInput from '@/Components/TextInput.vue';
import Checkbox from '@/Components/Checkbox.vue';
import InputError from '@/Components/InputError.vue';
import { parseFraction, formatNumberDisplay, isValidFractionInput } from '@/Utils/fractionUtils';

export interface CustomFieldDefinition {
    name: string;
    type: 'text' | 'number' | 'select' | 'multiselect' | 'date' | 'boolean';
    required: boolean;
    options: string[];
    sort_order?: number;
    categoryName?: string; // To show which category the field comes from
}

const props = defineProps<{
    field: CustomFieldDefinition;
    modelValue: any;
    error?: string;
}>();

const emit = defineEmits<{
    (e: 'update:modelValue', value: any): void;
}>();

const fieldId = computed(() => `custom_field_${props.field.name.replace(/\s+/g, '_').toLowerCase()}`);

// For number fields: track the display value (which may be a fraction)
const numberDisplayValue = ref('');
const numberInputError = ref('');

// Initialize and watch modelValue for number fields
watch(() => props.modelValue, (newVal) => {
    if (props.field.type === 'number') {
        // Display the value exactly as stored (preserve original format)
        numberDisplayValue.value = newVal !== null && newVal !== undefined ? String(newVal) : '';
    }
}, { immediate: true });

const updateValue = (value: any) => {
    emit('update:modelValue', value);
};

// Handle number input with fraction support - preserve original format
const handleNumberInput = (inputValue: string) => {
    numberDisplayValue.value = inputValue;
    numberInputError.value = '';

    if (inputValue.trim() === '') {
        updateValue(null);
        return;
    }

    if (!isValidFractionInput(inputValue)) {
        numberInputError.value = 'Invalid number format. Use decimals (1.25) or fractions (1-1/4, 3/4)';
        return;
    }

    // Store the original string format instead of converting to decimal
    // Validation passed, so we know it's a valid number/fraction
    updateValue(inputValue.trim());
};

// No formatting on blur - preserve original user input
const handleNumberBlur = () => {
    // Just validate, don't reformat
    if (numberDisplayValue.value.trim() !== '' && !numberInputError.value) {
        if (!isValidFractionInput(numberDisplayValue.value)) {
            numberInputError.value = 'Invalid number format. Use decimals (1.25) or fractions (1-1/4, 3/4)';
        }
    }
};

const toggleMultiSelectOption = (option: string) => {
    const currentValue = Array.isArray(props.modelValue) ? props.modelValue : [];
    if (currentValue.includes(option)) {
        updateValue(currentValue.filter((v: string) => v !== option));
    } else {
        updateValue([...currentValue, option]);
    }
};
</script>

<template>
    <div>
        <InputLabel :for="fieldId">
            {{ field.name }}<span v-if="!field.required" class="text-gray-500"> (Optional)</span>
            <span v-if="field.categoryName" class="text-xs text-gray-400 ml-1">({{ field.categoryName }})</span>
        </InputLabel>

        <!-- Text Input -->
        <TextInput
            v-if="field.type === 'text'"
            :id="fieldId"
            :model-value="modelValue || ''"
            @update:model-value="updateValue($event)"
            type="text"
            class="mt-1 block w-full"
            :required="field.required"
        />

        <!-- Number Input (supports fractions like 1-1/4, 3/4) -->
        <div v-else-if="field.type === 'number'" class="mt-1">
            <input
                :id="fieldId"
                :value="numberDisplayValue"
                @input="handleNumberInput(($event.target as HTMLInputElement).value)"
                @blur="handleNumberBlur"
                type="text"
                inputmode="decimal"
                class="block w-full border-gray-300 focus:border-indigo-500 focus:ring-indigo-500 rounded-md shadow-sm"
                :class="{ 'border-red-300': numberInputError }"
                :required="field.required"
                placeholder="e.g., 1.25 or 1-1/4"
            />
            <p v-if="numberInputError" class="mt-1 text-xs text-red-600">{{ numberInputError }}</p>
            <p v-else class="mt-1 text-xs text-gray-500">Accepts decimals (1.25) or fractions (3/4, 1-1/4)</p>
        </div>

        <!-- Date Input -->
        <TextInput
            v-else-if="field.type === 'date'"
            :id="fieldId"
            :model-value="modelValue || ''"
            @update:model-value="updateValue($event)"
            type="date"
            class="mt-1 block w-full"
            :required="field.required"
        />

        <!-- Boolean (Checkbox) -->
        <div v-else-if="field.type === 'boolean'" class="mt-1 flex items-center">
            <Checkbox
                :id="fieldId"
                :checked="modelValue === true"
                @update:checked="updateValue($event ?? false)"
            />
            <span class="ml-2 text-sm text-gray-600">Yes</span>
        </div>

        <!-- Single Select Dropdown -->
        <select
            v-else-if="field.type === 'select'"
            :id="fieldId"
            :value="modelValue || ''"
            @change="updateValue(($event.target as HTMLSelectElement).value)"
            class="mt-1 block w-full border-gray-300 focus:border-indigo-500 focus:ring-indigo-500 rounded-md shadow-sm"
            :required="field.required"
        >
            <option value="">Select an option...</option>
            <option v-for="option in field.options" :key="option" :value="option">
                {{ option }}
            </option>
        </select>

        <!-- Multi Select (Checkboxes) -->
        <div v-else-if="field.type === 'multiselect'" class="mt-2 space-y-2">
            <label
                v-for="option in field.options"
                :key="option"
                class="flex items-center"
            >
                <input
                    type="checkbox"
                    :checked="Array.isArray(modelValue) && modelValue.includes(option)"
                    @change="toggleMultiSelectOption(option)"
                    class="rounded border-gray-300 text-indigo-600 shadow-sm focus:ring-indigo-500"
                />
                <span class="ml-2 text-sm text-gray-600">{{ option }}</span>
            </label>
        </div>

        <InputError :message="error" class="mt-2" />
    </div>
</template>

