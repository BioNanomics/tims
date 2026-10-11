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

// Mobile-friendly reordering functions (alternative to drag-and-drop)
const moveFieldUp = (index: number) => {
    if (index === 0) return; // Already at top

    const newFields = [...props.modelValue];
    const temp = newFields[index];
    newFields[index] = newFields[index - 1];
    newFields[index - 1] = temp;

    // Recalculate sort_order based on new positions
    const reorderedFields = newFields.map((f, i) => ({ ...f, sort_order: i * 10 }));
    emit('update:modelValue', reorderedFields);
};

const moveFieldDown = (index: number) => {
    if (index === props.modelValue.length - 1) return; // Already at bottom

    const newFields = [...props.modelValue];
    const temp = newFields[index];
    newFields[index] = newFields[index + 1];
    newFields[index + 1] = temp;

    // Recalculate sort_order based on new positions
    const reorderedFields = newFields.map((f, i) => ({ ...f, sort_order: i * 10 }));
    emit('update:modelValue', reorderedFields);
};
</script>

<template>
    <div class="space-y-4">
        <div class="flex flex-col sm:flex-row items-stretch sm:items-center justify-between gap-3">
            <InputLabel value="Custom Fields" class="text-base font-medium" />
            <SecondaryButton type="button" @click="addField" class="w-full sm:w-auto justify-center min-h-[44px]">
                + Add Custom Field
            </SecondaryButton>
        </div>

        <div v-if="modelValue.length === 0" class="text-sm text-gray-500 italic">
            No custom fields defined. Click "Add Custom Field" to define fields for items in this category.
        </div>

        <div v-if="modelValue.length > 1" class="text-xs text-gray-500">
            <span class="hidden md:inline">Drag fields to reorder them.</span>
            <span class="md:hidden">Use arrow buttons to reorder fields.</span>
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
                'border-brand-400 border-2 bg-brand-50': dragOverIndex === index && draggedIndex !== index,
                'cursor-grab': modelValue.length > 1
            }"
        >
            <div class="flex items-start justify-between gap-2">
                <div class="flex items-center gap-2">
                    <!-- Desktop: Drag handle -->
                    <div v-if="modelValue.length > 1" class="hidden md:flex cursor-grab text-gray-500 hover:text-gray-700 min-h-[44px] min-w-[44px] items-center justify-center">
                        <svg class="h-5 w-5" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M4 8h16M4 16h16" />
                        </svg>
                    </div>

                    <!-- Mobile: Up/Down buttons (touch-friendly 44x44px) -->
                    <div v-if="modelValue.length > 1" class="flex md:hidden flex-col gap-1">
                        <button
                            type="button"
                            @click="moveFieldUp(index)"
                            :disabled="index === 0"
                            class="p-2 text-gray-500 hover:text-gray-700 active:text-gray-800 disabled:opacity-30 disabled:cursor-not-allowed min-h-[44px] min-w-[44px] flex items-center justify-center border border-gray-300 rounded-md hover:bg-gray-50 active:bg-gray-100"
                            :aria-label="`Move field ${index + 1} up`"
                        >
                            <svg class="h-5 w-5" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M5 15l7-7 7 7" />
                            </svg>
                        </button>
                        <button
                            type="button"
                            @click="moveFieldDown(index)"
                            :disabled="index === modelValue.length - 1"
                            class="p-2 text-gray-500 hover:text-gray-700 active:text-gray-800 disabled:opacity-30 disabled:cursor-not-allowed min-h-[44px] min-w-[44px] flex items-center justify-center border border-gray-300 rounded-md hover:bg-gray-50 active:bg-gray-100"
                            :aria-label="`Move field ${index + 1} down`"
                        >
                            <svg class="h-5 w-5" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M19 9l-7 7-7-7" />
                            </svg>
                        </button>
                    </div>

                    <span class="text-sm font-medium text-gray-700">Field {{ index + 1 }}</span>
                </div>
                <DangerButton type="button" @click="removeField(index)" class="text-xs py-2 px-3 min-h-[44px] flex items-center">
                    Remove
                </DangerButton>
            </div>

            <div class="grid grid-cols-1 gap-4 md:grid-cols-3">
                <div>
                    <InputLabel :for="`field_name_${index}`" value="Field Name" />
                    <TextInput
                        :id="`field_name_${index}`"
                        :model-value="field.name"
                        @update:model-value="updateField(index, 'name', $event)"
                        type="text"
                        class="mt-1 block w-full min-h-[44px]"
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
                        class="mt-1 block w-full border-gray-500 focus:border-brand-500 focus:ring-brand-500 rounded-md shadow-sm min-h-[44px]"
                    >
                        <option v-for="ft in fieldTypes" :key="ft.value" :value="ft.value">
                            {{ ft.label }}
                        </option>
                    </select>
                    <InputError :message="errors?.[`custom_fields.${index}.type`]" class="mt-2" />
                </div>

                <div class="flex items-center md:pt-6">
                    <Checkbox
                        :id="`field_required_${index}`"
                        :checked="field.required"
                        @update:checked="updateField(index, 'required', $event)"
                        class="min-h-[44px] min-w-[44px]"
                    />
                    <InputLabel :for="`field_required_${index}`" value="Required" class="ml-2" />
                </div>
            </div>

            <!-- Options for select/multiselect fields -->
            <div v-if="needsOptions(field.type)" class="mt-4 pl-4 border-l-2 border-brand-200">
                <div class="flex flex-col sm:flex-row items-stretch sm:items-center justify-between gap-2 mb-2">
                    <InputLabel value="Options" class="text-sm" />
                    <button type="button" @click="addOption(index)" class="text-sm text-link hover:text-brand-800 min-h-[44px] px-3 border border-brand-300 rounded-md hover:bg-brand-50">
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
                        class="block w-full min-h-[44px]"
                        :placeholder="`Option ${optIndex + 1}`"
                    />
                    <button aria-label="Remove option" type="button" @click="removeOption(index, optIndex)" class="text-red-700 hover:text-red-800 min-h-[44px] min-w-[44px] flex items-center justify-center">
                        <svg class="h-5 w-5" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M6 18L18 6M6 6l12 12" />
                        </svg>
                    </button>
                </div>
            </div>
        </div>
    </div>
</template>

