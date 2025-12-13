<script setup lang="ts">
import { computed } from 'vue';
import InputLabel from '@/Components/InputLabel.vue';
import TextInput from '@/Components/TextInput.vue';
import Checkbox from '@/Components/Checkbox.vue';
import InputError from '@/Components/InputError.vue';

export interface CustomFieldDefinition {
    name: string;
    type: 'text' | 'number' | 'select' | 'multiselect' | 'date' | 'boolean';
    required: boolean;
    options: string[];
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

const updateValue = (value: any) => {
    emit('update:modelValue', value);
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
            {{ field.name }}
            <span v-if="field.required" class="text-red-500">*</span>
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

        <!-- Number Input -->
        <TextInput
            v-else-if="field.type === 'number'"
            :id="fieldId"
            :model-value="modelValue"
            @update:model-value="updateValue($event)"
            type="number"
            step="any"
            class="mt-1 block w-full"
            :required="field.required"
        />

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
                :checked="!!modelValue"
                @update:checked="updateValue($event)"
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

