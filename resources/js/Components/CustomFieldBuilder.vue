<script setup lang="ts">
import { defineProps, defineEmits, ref } from 'vue';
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
    sort_order: number;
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

// Drag and drop state
const draggedIndex = ref<number | null>(null);
const dragOverIndex = ref<number | null>(null);

const addField = () => {
    // New fields get sort_order based on array position (will be recalculated on reorder)
    const nextOrder = props.modelValue.length * 10;
    const newFields = [...props.modelValue, { name: '', type: 'text' as const, required: false, options: [], sort_order: nextOrder }];
    emit('update:modelValue', newFields);
};

const removeField = (index: number) => {
    const newFields = props.modelValue.filter((_, i) => i !== index);
    // Recalculate sort_order after removal
    const reorderedFields = newFields.map((f, i) => ({ ...f, sort_order: i * 10 }));
    emit('update:modelValue', reorderedFields);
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

// Drag and drop handlers
const onDragStart = (index: number, event: DragEvent) => {
    draggedIndex.value = index;
    if (event.dataTransfer) {
        event.dataTransfer.effectAllowed = 'move';
        event.dataTransfer.setData('text/plain', index.toString());
    }
};

const onDragOver = (index: number, event: DragEvent) => {
    event.preventDefault();
    if (event.dataTransfer) {
        event.dataTransfer.dropEffect = 'move';
    }
    dragOverIndex.value = index;
};

const onDragLeave = () => {
    dragOverIndex.value = null;
};

const onDrop = (targetIndex: number, event: DragEvent) => {
    event.preventDefault();

    if (draggedIndex.value === null || draggedIndex.value === targetIndex) {
        draggedIndex.value = null;
        dragOverIndex.value = null;
        return;
    }

    const newFields = [...props.modelValue];
    const [draggedItem] = newFields.splice(draggedIndex.value, 1);
    newFields.splice(targetIndex, 0, draggedItem);

    // Recalculate sort_order based on new positions
    const reorderedFields = newFields.map((f, i) => ({ ...f, sort_order: i * 10 }));

    emit('update:modelValue', reorderedFields);
    draggedIndex.value = null;
    dragOverIndex.value = null;
};

const onDragEnd = () => {
    draggedIndex.value = null;
    dragOverIndex.value = null;
};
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

        <div v-if="modelValue.length > 1" class="text-xs text-gray-500">
            Drag fields to reorder them.
        </div>

        <div
            v-for="(field, index) in modelValue"
            :key="index"
            :draggable="modelValue.length > 1"
            @dragstart="onDragStart(index, $event)"
            @dragover="onDragOver(index, $event)"
            @dragleave="onDragLeave"
            @drop="onDrop(index, $event)"
            @dragend="onDragEnd"
            class="p-4 border rounded-lg bg-gray-50 space-y-4 transition-all duration-150"
            :class="{
                'opacity-50': draggedIndex === index,
                'border-indigo-400 border-2 bg-indigo-50': dragOverIndex === index && draggedIndex !== index,
                'cursor-grab': modelValue.length > 1
            }"
        >
            <div class="flex items-start justify-between">
                <div class="flex items-center gap-2">
                    <!-- Drag handle -->
                    <div v-if="modelValue.length > 1" class="cursor-grab text-gray-400 hover:text-gray-600">
                        <svg class="h-5 w-5" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M4 8h16M4 16h16" />
                        </svg>
                    </div>
                    <span class="text-sm font-medium text-gray-700">Field {{ index + 1 }}</span>
                </div>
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

