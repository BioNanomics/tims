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
}

interface Location {
    id: number;
    name: string;
}

defineProps<{
    location: Location;
    categories: Category[];
    can: {
        manageCategories: boolean;
    };
}>();
</script>

<template>
    <Head :title="`Categories - ${location.name}`" />

    <AuthenticatedLayout>
        <template #header>
            <div class="flex items-center justify-between">
                <div class="flex items-center gap-4">
                    <Link :href="route('locations.show', location.id)" class="text-gray-500 hover:text-gray-700">
                        <svg class="h-5 w-5" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M15 19l-7-7 7-7" />
                        </svg>
                    </Link>
                    <h2 class="text-xl font-semibold leading-tight text-gray-800">
                        Categories - {{ location.name }}
                    </h2>
                </div>
                <!-- Desktop button (hidden on mobile) -->
                <Link v-if="can.manageCategories" :href="route('locations.categories.create', location.id)" class="hidden md:block">
                    <PrimaryButton class="min-h-[44px]">Create Category</PrimaryButton>
                </Link>
            </div>
        </template>

        <div class="py-12">
            <div class="mx-auto max-w-7xl sm:px-6 lg:px-8">
                <!-- Mobile Action Button (visible only on mobile) -->
                <div v-if="can.manageCategories" class="md:hidden mb-4 px-4">
                    <Link :href="route('locations.categories.create', location.id)" class="block">
                        <PrimaryButton class="w-full justify-center min-h-[44px]">Create Category</PrimaryButton>
                    </Link>
                </div>

                <div class="overflow-hidden bg-white shadow-sm sm:rounded-lg">
                    <div class="p-6">
                        <div v-if="categories.length === 0" class="text-center py-12">
                            <svg class="mx-auto h-12 w-12 text-gray-400" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M7 7h.01M7 3h5c.512 0 1.024.195 1.414.586l7 7a2 2 0 010 2.828l-7 7a2 2 0 01-2.828 0l-7-7A1.994 1.994 0 013 12V7a4 4 0 014-4z" />
                            </svg>
                            <h3 class="mt-2 text-sm font-medium text-gray-900">No categories</h3>
                            <p class="mt-1 text-sm text-gray-500">Get started by creating a new category.</p>
                            <div v-if="can.manageCategories" class="mt-6">
                                <Link :href="route('locations.categories.create', location.id)">
                                    <PrimaryButton class="min-h-[44px]">Create Category</PrimaryButton>
                                </Link>
                            </div>
                        </div>

                        <div v-else class="space-y-4">
                            <div v-for="category in categories" :key="category.id" class="border rounded-lg p-4">
                                <!-- Desktop Layout (hidden on mobile) -->
                                <div class="hidden md:block">
                                    <div class="flex items-center justify-between">
                                        <div>
                                            <Link :href="route('locations.categories.show', [location.id, category.id])" class="text-lg font-medium text-gray-900 hover:text-gray-700">
                                                {{ category.name }}
                                            </Link>
                                            <p v-if="category.description" class="mt-1 text-sm text-gray-500">{{ category.description }}</p>
                                        </div>
                                        <Link v-if="can.manageCategories" :href="route('locations.categories.edit', [location.id, category.id])">
                                            <PrimaryButton type="button" class="min-h-[44px]">Edit</PrimaryButton>
                                        </Link>
                                    </div>

                                    <!-- Subcategories -->
                                    <div v-if="category.children && category.children.length > 0" class="mt-4 ml-6 space-y-2">
                                        <div v-for="child in category.children" :key="child.id" class="border-l-2 border-gray-200 pl-4">
                                            <Link :href="route('locations.categories.show', [location.id, child.id])" class="text-sm font-medium text-gray-700 hover:text-gray-900">
                                                {{ child.name }}
                                            </Link>
                                            <p v-if="child.description" class="text-xs text-gray-500">{{ child.description }}</p>
                                        </div>
                                    </div>
                                </div>

                                <!-- Mobile Layout (visible only on mobile) -->
                                <div class="md:hidden">
                                    <div class="mb-3">
                                        <Link :href="route('locations.categories.show', [location.id, category.id])" class="text-lg font-semibold text-gray-900 hover:text-gray-700">
                                            {{ category.name }}
                                        </Link>
                                        <p v-if="category.description" class="mt-1 text-sm text-gray-500">{{ category.description }}</p>
                                    </div>

                                    <!-- Subcategories on Mobile -->
                                    <div v-if="category.children && category.children.length > 0" class="mb-3 ml-4 space-y-2">
                                        <div v-for="child in category.children" :key="child.id" class="border-l-2 border-gray-300 pl-3 py-1">
                                            <Link :href="route('locations.categories.show', [location.id, child.id])" class="text-sm font-medium text-gray-700 hover:text-gray-900 block min-h-[44px] flex items-center">
                                                {{ child.name }}
                                            </Link>
                                            <p v-if="child.description" class="text-xs text-gray-500 mt-1">{{ child.description }}</p>
                                        </div>
                                    </div>

                                    <!-- Edit Button on Mobile -->
                                    <Link v-if="can.manageCategories" :href="route('locations.categories.edit', [location.id, category.id])" class="block">
                                        <PrimaryButton type="button" class="w-full justify-center min-h-[44px]">Edit Category</PrimaryButton>
                                    </Link>
                                </div>
                            </div>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    </AuthenticatedLayout>
</template>

