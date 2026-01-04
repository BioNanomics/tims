<script setup lang="ts">
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import { Head, Link, useForm, router } from '@inertiajs/vue3';
import PrimaryButton from '@/Components/PrimaryButton.vue';
import SecondaryButton from '@/Components/SecondaryButton.vue';
import DangerButton from '@/Components/DangerButton.vue';
import InputLabel from '@/Components/InputLabel.vue';
import TextInput from '@/Components/TextInput.vue';
import InputError from '@/Components/InputError.vue';
import CustomFieldBuilder, { type CustomField } from '@/Components/CustomFieldBuilder.vue';

interface Category {
    id: number;
    name: string;
    description: string | null;
    parent_id: number | null;
    custom_fields: CustomField[] | null;
}

interface Location {
    id: number;
    name: string;
}

const props = defineProps<{
    location: Location;
    category: Category;
    categories: Category[];
}>();

// Ensure all custom fields have sort_order values, preserving original order for fields without one
const initializeCustomFields = (): CustomField[] => {
    const fields = props.category.custom_fields || [];
    // Check if any field has a sort_order set
    const hasAnySortOrder = fields.some(f => f.sort_order !== undefined && f.sort_order !== null);

    if (!hasAnySortOrder) {
        // No sort_order values exist - assign based on current array position
        return fields.map((f, i) => ({ ...f, sort_order: i * 10 })) as CustomField[];
    }

    // Some fields have sort_order - sort by it (fields without default to 0)
    return [...fields]
        .map((f, i) => ({ ...f, sort_order: f.sort_order ?? i * 10 }))
        .sort((a, b) => {
            if (a.sort_order !== b.sort_order) return a.sort_order - b.sort_order;
            return a.name.localeCompare(b.name);
        }) as CustomField[];
};

const form = useForm({
    name: props.category.name,
    description: props.category.description || '',
    parent_id: props.category.parent_id,
    custom_fields: initializeCustomFields(),
});

const submit = () => {
    form.patch(route('locations.categories.update', [props.location.id, props.category.id]));
};

const deleteCategory = () => {
    if (confirm('Are you sure you want to delete this category?')) {
        router.delete(route('locations.categories.destroy', [props.location.id, props.category.id]));
    }
};
</script>

<template>
    <Head :title="`Edit ${category.name} - ${location.name}`" />

    <AuthenticatedLayout>
        <template #header>
            <div class="flex items-center gap-4">
                <Link :href="route('locations.categories.index', location.id)" class="text-gray-500 hover:text-gray-700">
                    <svg class="h-5 w-5" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M15 19l-7-7 7-7" />
                    </svg>
                </Link>
                <h2 class="text-xl font-semibold leading-tight text-gray-800">
                    Edit {{ category.name }}
                </h2>
            </div>
        </template>

        <div class="py-12">
            <div class="mx-auto max-w-2xl sm:px-6 lg:px-8">
                <div class="overflow-hidden bg-white shadow-sm sm:rounded-lg">
                    <form @submit.prevent="submit" class="p-6 space-y-6">
                        <div>
                            <InputLabel for="name" value="Name" />
                            <TextInput
                                id="name"
                                v-model="form.name"
                                type="text"
                                class="mt-1 block w-full min-h-[44px]"
                                required
                                autofocus
                            />
                            <InputError :message="form.errors.name" class="mt-2" />
                        </div>

                        <div>
                            <InputLabel for="description" value="Description" />
                            <TextInput
                                id="description"
                                v-model="form.description"
                                type="text"
                                class="mt-1 block w-full min-h-[44px]"
                            />
                            <InputError :message="form.errors.description" class="mt-2" />
                        </div>

                        <div>
                            <InputLabel for="parent_id" value="Parent Category (Optional)" />
                            <select
                                id="parent_id"
                                v-model="form.parent_id"
                                class="mt-1 block w-full border-gray-300 focus:border-indigo-500 focus:ring-indigo-500 rounded-md shadow-sm min-h-[44px]"
                            >
                                <option :value="null">None (Root Category)</option>
                                <option v-for="cat in categories" :key="cat.id" :value="cat.id">
                                    {{ cat.name }}
                                </option>
                            </select>
                            <InputError :message="form.errors.parent_id" class="mt-2" />
                        </div>

                        <!-- Custom Fields Builder -->
                        <div class="border-t pt-6">
                            <CustomFieldBuilder
                                v-model="form.custom_fields"
                                :errors="form.errors as Record<string, string>"
                            />
                        </div>

                        <!-- Desktop Button Layout (hidden on mobile) -->
                        <div class="hidden md:flex items-center justify-between">
                            <div class="flex items-center gap-4">
                                <Link :href="route('locations.categories.index', location.id)">
                                    <SecondaryButton type="button" class="min-h-[44px]">Cancel</SecondaryButton>
                                </Link>
                                <PrimaryButton :disabled="form.processing" class="min-h-[44px]">Update Category</PrimaryButton>
                            </div>
                            <DangerButton type="button" @click="deleteCategory" class="min-h-[44px]">Delete</DangerButton>
                        </div>

                        <!-- Mobile Button Layout (visible only on mobile) -->
                        <div class="md:hidden flex flex-col gap-3">
                            <div class="flex flex-col gap-3">
                                <Link :href="route('locations.categories.index', location.id)" class="w-full">
                                    <SecondaryButton type="button" class="w-full justify-center min-h-[44px]">Cancel</SecondaryButton>
                                </Link>
                                <PrimaryButton :disabled="form.processing" class="w-full justify-center min-h-[44px]">Update Category</PrimaryButton>
                            </div>
                            <DangerButton type="button" @click="deleteCategory" class="w-full justify-center min-h-[44px]">Delete Category</DangerButton>
                        </div>
                    </form>
                </div>
            </div>
        </div>
    </AuthenticatedLayout>
</template>

