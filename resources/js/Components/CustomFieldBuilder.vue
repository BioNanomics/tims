<script setup lang="ts">
import { defineProps, defineEmits } from 'vue';
import SecondaryButton from '@/Components/SecondaryButton.vue';
import DangerButton from '@/Components/DangerButton.vue';
import InputLabel from '@/Components/InputLabel.vue';
import TextInput from '@/Components/TextInput.vue';
import Checkbox from '@/Components/Checkbox.vue';
import InputError from '@/Components/InputError.vue';

export interface CustomField {
    name: string;
    type: 'text' | 'number' | 'select' | 'multiselect' | 'date' | 'boolean';
    required: boolean;
    options: string[];
}

const props = defineProps<{
    modelValue: CustomField[];
    errors?: Record<string, string>;
}>();

const emit = defineEmits<{
    (e: 'update:modelValue', value: CustomField[]): void;
}>();

const fieldTypes = [
    { value: 'text', label: 'Text' },
    { value: 'number', label: 'Number' },
    { value: 'date', label: 'Date' },
    { value: 'boolean', label: 'Checkbox (Yes/No)' },
    { value: 'select', label: 'Dropdown (Single Select)' },
    { value: 'multiselect', label: 'Dropdown (Multi Select)' },
];

const addField = () => {
    const newFields = [...props.modelValue, { name: '', type: 'text' as const, required: false, options: [] }];
    emit('update:modelValue', newFields);
};

const removeField = (index: number) => {
    const newFields = props.modelValue.filter((_, i) => i !== index);
    emit('update:modelValue', newFields);
};

const updateField = (index: number, key: keyof CustomField, value: any) => {
    const newFields = [...props.modelValue];
    newFields[index] = { ...newFields[index], [key]: value };
    emit('update:modelValue', newFields);
};

const addOption = (fieldIndex: number) => {
    const newFields = [...props.modelValue];
    newFields[fieldIndex] = {
        ...newFields[fieldIndex],
        options: [...(newFields[fieldIndex].options || []), '']
    };
    emit('update:modelValue', newFields);
};

const removeOption = (fieldIndex: number, optionIndex: number) => {
    const newFields = [...props.modelValue];
    newFields[fieldIndex] = {
        ...newFields[fieldIndex],
        options: newFields[fieldIndex].options.filter((_, i) => i !== optionIndex)
    };
    emit('update:modelValue', newFields);
};

const updateOption = (fieldIndex: number, optionIndex: number, value: string) => {
    const newFields = [...props.modelValue];
    const newOptions = [...newFields[fieldIndex].options];
    newOptions[optionIndex] = value;
    newFields[fieldIndex] = { ...newFields[fieldIndex], options: newOptions };
    emit('update:modelValue', newFields);
};

const needsOptions = (type: string) => type === 'select' || type === 'multiselect';
</script>

<template>
    <div class="space-y-4">
        <div class="flex items-center justify-between">
            <InputLabel value="Custom Fields" class="text-base font-medium" />
            <SecondaryButton type="button" @click="addField">
                + Add Custom Field
            </SecondaryButton>
        </div>

        <div v-if="modelValue.length === 0" class="text-sm text-gray-500 italic">
            No custom fields defined. Click "Add Custom Field" to define fields for items in this category.
        </div>

        <div v-for="(field, index) in modelValue" :key="index" class="p-4 border rounded-lg bg-gray-50 space-y-4">
            <div class="flex items-start justify-between">
                <span class="text-sm font-medium text-gray-700">Field {{ index + 1 }}</span>
                <DangerButton type="button" @click="removeField(index)" class="text-xs py-1 px-2">
                    Remove
                </DangerButton>
            </div>

            <div class="grid grid-cols-1 gap-4 sm:grid-cols-3">
                <div>
                    <InputLabel :for="`field_name_${index}`" value="Field Name" />
                    <TextInput
                        :id="`field_name_${index}`"
                        :model-value="field.name"
                        @update:model-value="updateField(index, 'name', $event)"
                        type="text"
                        class="mt-1 block w-full"
                        placeholder="e.g., Serial Number"
                        required
                    />
                    <InputError :message="errors?.[`custom_fields.${index}.name`]" class="mt-2" />
                </div>

                <div>
                    <InputLabel :for="`field_type_${index}`" value="Field Type" />
                    <select
                        :id="`field_type_${index}`"
                        :value="field.type"
                        @change="updateField(index, 'type', ($event.target as HTMLSelectElement).value)"
                        class="mt-1 block w-full border-gray-300 focus:border-indigo-500 focus:ring-indigo-500 rounded-md shadow-sm"
                    >
                        <option v-for="ft in fieldTypes" :key="ft.value" :value="ft.value">
                            {{ ft.label }}
                        </option>
                    </select>
                    <InputError :message="errors?.[`custom_fields.${index}.type`]" class="mt-2" />
                </div>

                <div class="flex items-center pt-6">
                    <Checkbox
                        :id="`field_required_${index}`"
                        :checked="field.required"
                        @update:checked="updateField(index, 'required', $event)"
                    />
                    <InputLabel :for="`field_required_${index}`" value="Required" class="ml-2" />
                </div>
            </div>

            <!-- Options for select/multiselect fields -->
            <div v-if="needsOptions(field.type)" class="mt-4 pl-4 border-l-2 border-indigo-200">
                <div class="flex items-center justify-between mb-2">
                    <InputLabel value="Options" class="text-sm" />
                    <button type="button" @click="addOption(index)" class="text-sm text-indigo-600 hover:text-indigo-800">
                        + Add Option
                    </button>
                </div>
                <div v-if="field.options.length === 0" class="text-sm text-gray-500 italic">
                    No options defined. Add at least one option for this dropdown field.
                </div>
                <div v-for="(option, optIndex) in field.options" :key="optIndex" class="flex items-center gap-2 mb-2">
                    <TextInput
                        :model-value="option"
                        @update:model-value="updateOption(index, optIndex, $event as string)"
                        type="text"
                        class="block w-full"
                        :placeholder="`Option ${optIndex + 1}`"
                    />
                    <button type="button" @click="removeOption(index, optIndex)" class="text-red-600 hover:text-red-800">
                        <svg class="h-5 w-5" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M6 18L18 6M6 6l12 12" />
                        </svg>
                    </button>
                </div>
            </div>
        </div>
    </div>
</template>

