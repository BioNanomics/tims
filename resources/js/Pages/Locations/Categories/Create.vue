<script setup lang="ts">
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import { Head, Link, useForm } from '@inertiajs/vue3';
import PrimaryButton from '@/Components/PrimaryButton.vue';
import SecondaryButton from '@/Components/SecondaryButton.vue';
import InputLabel from '@/Components/InputLabel.vue';
import TextInput from '@/Components/TextInput.vue';
import InputError from '@/Components/InputError.vue';
import CustomFieldBuilder, { type CustomField } from '@/Components/CustomFieldBuilder.vue';

interface Category {
    id: number;
    name: string;
}

interface Location {
    id: number;
    name: string;
}

const props = defineProps<{
    location: Location;
    categories: Category[];
}>();

const form = useForm({
    name: '',
    description: '',
    parent_id: null as number | null,
    custom_fields: [] as CustomField[],
});

const submit = () => {
    form.post(route('locations.categories.store', props.location.id));
};
</script>

<template>
    <Head :title="`Create Category - ${location.name}`" />

    <AuthenticatedLayout>
        <template #header>
            <div class="flex items-center gap-4">
                <Link :href="route('locations.categories.index', location.id)" class="text-gray-500 hover:text-gray-700">
                    <svg class="h-5 w-5" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M15 19l-7-7 7-7" />
                    </svg>
                </Link>
                <h2 class="text-xl font-semibold leading-tight text-gray-800">
                    Create Category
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
                                <option v-for="category in categories" :key="category.id" :value="category.id">
                                    {{ category.name }}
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

                        <div class="flex flex-col sm:flex-row items-stretch sm:items-center gap-3">
                            <Link :href="route('locations.categories.index', location.id)" class="w-full sm:w-auto">
                                <SecondaryButton type="button" class="w-full sm:w-auto justify-center min-h-[44px]">Cancel</SecondaryButton>
                            </Link>
                            <PrimaryButton :disabled="form.processing" class="w-full sm:w-auto justify-center min-h-[44px]">Create Category</PrimaryButton>
                        </div>
                    </form>
                </div>
            </div>
        </div>
    </AuthenticatedLayout>
</template>

