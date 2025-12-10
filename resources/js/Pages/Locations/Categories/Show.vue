<script setup lang="ts">
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import { Head, Link } from '@inertiajs/vue3';
import PrimaryButton from '@/Components/PrimaryButton.vue';

interface Category {
    id: number;
    name: string;
    description: string | null;
    parent_id: number | null;
    children?: Category[];
    parent?: Category;
}

interface Location {
    id: number;
    name: string;
}

defineProps<{
    location: Location;
    category: Category;
    fullPath: string;
}>();
</script>

<template>
    <Head :title="`${category.name} - ${location.name}`" />

    <AuthenticatedLayout>
        <template #header>
            <div class="flex items-center justify-between">
                <div class="flex items-center gap-4">
                    <Link :href="route('locations.categories.index', location.id)" class="text-gray-500 hover:text-gray-700">
                        <svg class="h-5 w-5" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M15 19l-7-7 7-7" />
                        </svg>
                    </Link>
                    <h2 class="text-xl font-semibold leading-tight text-gray-800">
                        {{ category.name }}
                    </h2>
                </div>
                <Link :href="route('locations.categories.edit', [location.id, category.id])">
                    <PrimaryButton>Edit</PrimaryButton>
                </Link>
            </div>
        </template>

        <div class="py-12">
            <div class="mx-auto max-w-7xl sm:px-6 lg:px-8 space-y-6">
                <!-- Category Details -->
                <div class="overflow-hidden bg-white shadow-sm sm:rounded-lg">
                    <div class="p-6">
                        <h3 class="text-lg font-medium text-gray-900 mb-4">Category Details</h3>
                        <dl class="grid grid-cols-1 gap-4">
                            <div>
                                <dt class="text-sm font-medium text-gray-500">Full Path</dt>
                                <dd class="mt-1 text-sm text-gray-900">{{ fullPath }}</dd>
                            </div>
                            <div v-if="category.description">
                                <dt class="text-sm font-medium text-gray-500">Description</dt>
                                <dd class="mt-1 text-sm text-gray-900">{{ category.description }}</dd>
                            </div>
                            <div v-if="category.parent">
                                <dt class="text-sm font-medium text-gray-500">Parent Category</dt>
                                <dd class="mt-1 text-sm text-gray-900">
                                    <Link :href="route('locations.categories.show', [location.id, category.parent.id])" class="text-indigo-600 hover:text-indigo-900">
                                        {{ category.parent.name }}
                                    </Link>
                                </dd>
                            </div>
                        </dl>
                    </div>
                </div>

                <!-- Subcategories -->
                <div v-if="category.children && category.children.length > 0" class="overflow-hidden bg-white shadow-sm sm:rounded-lg">
                    <div class="p-6">
                        <h3 class="text-lg font-medium text-gray-900 mb-4">Subcategories ({{ category.children.length }})</h3>
                        <ul class="divide-y divide-gray-200">
                            <li v-for="child in category.children" :key="child.id" class="py-4">
                                <Link :href="route('locations.categories.show', [location.id, child.id])" class="text-indigo-600 hover:text-indigo-900 font-medium">
                                    {{ child.name }}
                                </Link>
                                <p v-if="child.description" class="mt-1 text-sm text-gray-500">{{ child.description }}</p>
                            </li>
                        </ul>
                    </div>
                </div>
            </div>
        </div>
    </AuthenticatedLayout>
</template>

