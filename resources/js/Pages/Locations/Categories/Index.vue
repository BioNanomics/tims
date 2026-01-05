<script setup lang="ts">
import { ref, computed, watch } from 'vue';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import { Head, Link, useForm, router } from '@inertiajs/vue3';
import axios from 'axios';
import draggable from 'vuedraggable';
import PrimaryButton from '@/Components/PrimaryButton.vue';
import SecondaryButton from '@/Components/SecondaryButton.vue';
import InputLabel from '@/Components/InputLabel.vue';
import TextInput from '@/Components/TextInput.vue';
import InputError from '@/Components/InputError.vue';

interface Category {
    id: number;
    name: string;
    description: string | null;
    parent_id: number | null;
    sort_order: number;
    children?: Category[];
}

interface Location {
    id: number;
    name: string;
}

const props = defineProps<{
    location: Location;
    categories: Category[];
    can: {
        manageCategories: boolean;
    };
}>();

const isSaving = ref(false);

// Create a reactive copy of categories for drag-and-drop
const localCategories = ref<Category[]>(JSON.parse(JSON.stringify(props.categories)));

// Watch for prop changes (e.g., after Inertia form submission) and sync local copy
watch(() => props.categories, (newCategories) => {
    localCategories.value = JSON.parse(JSON.stringify(newCategories));
}, { deep: true });

const deleteCategory = (catId: number) => {
    if (confirm('Are you sure you want to delete this category? This will also remove it from all items.')) {
        router.delete(route('locations.categories.destroy', [props.location.id, catId]), {
            preserveScroll: true,
        });
    }
};

// Handle drag end for root level categories
const onDragEnd = async () => {
    isSaving.value = true;
    const items = localCategories.value.map((cat, index) => ({
        id: cat.id,
        sort_order: index,
    }));

    try {
        await axios.post(route('locations.categories.reorder', props.location.id), { items });
    } catch (error) {
        console.error('Failed to save order:', error);
        // Reload page to reset order on error
        router.reload();
    } finally {
        isSaving.value = false;
    }
};

// Handle drag end for child categories
const onChildDragEnd = async (parentId: number) => {
    const parent = allCategories.value.find(c => c.id === parentId);
    if (!parent || !parent.children) return;

    isSaving.value = true;
    const items = parent.children.map((cat, index) => ({
        id: cat.id,
        sort_order: index,
    }));

    try {
        await axios.post(route('locations.categories.reorder', props.location.id), { items });
    } catch (error) {
        console.error('Failed to save order:', error);
        router.reload();
    } finally {
        isSaving.value = false;
    }
};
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
                    <PrimaryButton type="button" class="min-h-[44px]">
                        Create Category
                    </PrimaryButton>
                </Link>
            </div>
        </template>

        <div class="py-12">
            <div class="mx-auto max-w-7xl sm:px-6 lg:px-8 space-y-6">
                <!-- Mobile Action Button (visible only on mobile) -->
                <div v-if="can.manageCategories" class="md:hidden px-4">
                    <Link :href="route('locations.categories.create', location.id)" class="block">
                        <PrimaryButton type="button" class="w-full justify-center min-h-[44px]">
                            Create Category
                        </PrimaryButton>
                    </Link>
                </div>

                <!-- Categories Tree -->
                <div class="overflow-hidden bg-white shadow-sm sm:rounded-lg">
                    <div class="p-4 sm:p-6">
                        <div class="flex items-center justify-between mb-4">
                            <h3 class="text-lg font-medium text-gray-900">Category Hierarchy</h3>
                            <span v-if="isSaving" class="text-sm text-gray-500">
                                <svg class="animate-spin h-4 w-4 inline mr-1" xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24">
                                    <circle class="opacity-25" cx="12" cy="12" r="10" stroke="currentColor" stroke-width="4"></circle>
                                    <path class="opacity-75" fill="currentColor" d="M4 12a8 8 0 018-8V0C5.373 0 0 5.373 0 12h4zm2 5.291A7.962 7.962 0 014 12H0c0 3.042 1.135 5.824 3 7.938l3-2.647z"></path>
                                </svg>
                                Saving...
                            </span>
                        </div>

                        <p class="text-sm text-gray-500 mb-4">
                            <svg class="inline h-4 w-4 mr-1" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M7 16V4m0 0L3 8m4-4l4 4m6 0v12m0 0l4-4m-4 4l-4-4" />
                            </svg>
                            Drag and drop to reorder categories within the same level.
                        </p>

                        <div v-if="localCategories.length === 0" class="text-gray-500 italic">
                            No categories defined yet. Click "Add Root Category" to create one.
                        </div>

                        <!-- Root Level Draggable -->
                        <draggable
                            v-else
                            v-model="localCategories"
                            item-key="id"
                            handle=".drag-handle"
                            ghost-class="opacity-50"
                            @end="onDragEnd"
                            class="space-y-2"
                        >
                            <template #item="{ element: cat }">
                                <div>
                                    <!-- Category Item -->
                                    <div class="p-3 bg-gray-50 rounded-lg border border-transparent hover:border-gray-200">
                                        <div class="md:flex md:items-center md:justify-between">
                                            <div class="flex items-center flex-1">
                                                <span class="drag-handle cursor-grab mr-2 text-gray-400 hover:text-gray-600 min-h-[44px] min-w-[44px] flex items-center justify-center flex-shrink-0">
                                                    <svg class="h-5 w-5" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M4 8h16M4 16h16" />
                                                    </svg>
                                                </span>
                                                <div class="flex-1">
                                                    <Link :href="route('locations.categories.show', [location.id, cat.id])" class="font-medium text-gray-900 hover:text-gray-700">
                                                        {{ cat.name }}
                                                    </Link>
                                                    <p v-if="cat.description" class="mt-1 text-sm text-gray-500">{{ cat.description }}</p>
                                                </div>
                                            </div>
                                            <!-- Desktop buttons (hidden on mobile) -->
                                            <div v-if="can.manageCategories" class="hidden md:flex items-center gap-2">
                                                <Link
                                                    :href="route('locations.categories.edit', [location.id, cat.id])"
                                                    class="text-sm text-gray-600 hover:text-gray-800"
                                                >
                                                    Edit
                                                </Link>
                                                <button
                                                    @click="deleteCategory(cat.id)"
                                                    class="text-sm text-red-600 hover:text-red-800"
                                                >
                                                    Delete
                                                </button>
                                            </div>
                                        </div>
                                        <!-- Mobile buttons (visible only on mobile) -->
                                        <div v-if="can.manageCategories" class="md:hidden mt-3 grid grid-cols-2 gap-2">
                                            <Link
                                                :href="route('locations.categories.edit', [location.id, cat.id])"
                                                class="text-sm text-gray-600 hover:text-gray-800 border border-gray-600 rounded-md px-3 py-2 min-h-[44px] flex items-center justify-center"
                                            >
                                                Edit
                                            </Link>
                                            <button
                                                @click="deleteCategory(cat.id)"
                                                class="text-sm text-red-600 hover:text-red-800 border border-red-600 rounded-md px-3 py-2 min-h-[44px] flex items-center justify-center"
                                            >
                                                Delete
                                            </button>
                                        </div>
                                    </div>

                                    <!-- Children (nested draggable) -->
                                    <div v-if="cat.children && cat.children.length > 0" class="ml-4 sm:ml-6 mt-2">
                                        <draggable
                                            v-model="cat.children"
                                            item-key="id"
                                            handle=".drag-handle"
                                            ghost-class="opacity-50"
                                            @end="onChildDragEnd(cat.id)"
                                            class="space-y-2"
                                        >
                                            <template #item="{ element: child }">
                                                <div>
                                                    <div class="p-3 bg-gray-100 rounded-lg border border-transparent hover:border-gray-200">
                                                        <div class="md:flex md:items-center md:justify-between">
                                                            <div class="flex items-center flex-1">
                                                                <span class="drag-handle cursor-grab mr-2 text-gray-400 hover:text-gray-600 min-h-[44px] min-w-[44px] flex items-center justify-center flex-shrink-0">
                                                                    <svg class="h-5 w-5" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                                                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M4 8h16M4 16h16" />
                                                                    </svg>
                                                                </span>
                                                                <div class="flex-1">
                                                                    <Link :href="route('locations.categories.show', [location.id, child.id])" class="font-medium text-gray-900 hover:text-gray-700">
                                                                        {{ child.name }}
                                                                    </Link>
                                                                    <p v-if="child.description" class="mt-1 text-sm text-gray-500">{{ child.description }}</p>
                                                                </div>
                                                            </div>
                                                            <!-- Desktop buttons (hidden on mobile) -->
                                                            <div v-if="can.manageCategories" class="hidden md:flex items-center gap-2">
                                                                <Link
                                                                    :href="route('locations.categories.edit', [location.id, child.id])"
                                                                    class="text-sm text-gray-600 hover:text-gray-800"
                                                                >
                                                                    Edit
                                                                </Link>
                                                                <button
                                                                    @click="deleteCategory(child.id)"
                                                                    class="text-sm text-red-600 hover:text-red-800"
                                                                >
                                                                    Delete
                                                                </button>
                                                            </div>
                                                        </div>
                                                        <!-- Mobile buttons (visible only on mobile) -->
                                                        <div v-if="can.manageCategories" class="md:hidden mt-3 grid grid-cols-2 gap-2">
                                                            <Link
                                                                :href="route('locations.categories.edit', [location.id, child.id])"
                                                                class="text-sm text-gray-600 hover:text-gray-800 border border-gray-600 rounded-md px-3 py-2 min-h-[44px] flex items-center justify-center"
                                                            >
                                                                Edit
                                                            </Link>
                                                            <button
                                                                @click="deleteCategory(child.id)"
                                                                class="text-sm text-red-600 hover:text-red-800 border border-red-600 rounded-md px-3 py-2 min-h-[44px] flex items-center justify-center"
                                                            >
                                                                Delete
                                                            </button>
                                                        </div>
                                                    </div>

                                                    <!-- Grandchildren (3rd level and beyond) - Recursive pattern -->
                                                    <div v-if="child.children && child.children.length > 0" class="ml-4 sm:ml-6 mt-2">
                                                        <draggable
                                                            v-model="child.children"
                                                            item-key="id"
                                                            handle=".drag-handle"
                                                            ghost-class="opacity-50"
                                                            @end="onChildDragEnd(child.id)"
                                                            class="space-y-2"
                                                        >
                                                            <template #item="{ element: grandchild }">
                                                                <div class="p-3 bg-gray-50 rounded-lg border border-transparent hover:border-gray-200">
                                                                    <div class="md:flex md:items-center md:justify-between">
                                                                        <div class="flex items-center flex-1">
                                                                            <span class="drag-handle cursor-grab mr-2 text-gray-400 hover:text-gray-600 min-h-[44px] min-w-[44px] flex items-center justify-center flex-shrink-0">
                                                                                <svg class="h-5 w-5" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                                                                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M4 8h16M4 16h16" />
                                                                                </svg>
                                                                            </span>
                                                                            <div class="flex-1">
                                                                                <Link :href="route('locations.categories.show', [location.id, grandchild.id])" class="font-medium text-gray-900 hover:text-gray-700">
                                                                                    {{ grandchild.name }}
                                                                                </Link>
                                                                                <p v-if="grandchild.description" class="mt-1 text-sm text-gray-500">{{ grandchild.description }}</p>
                                                                            </div>
                                                                        </div>
                                                                        <!-- Desktop buttons (hidden on mobile) -->
                                                                        <div v-if="can.manageCategories" class="hidden md:flex items-center gap-2">
                                                                            <Link
                                                                                :href="route('locations.categories.edit', [location.id, grandchild.id])"
                                                                                class="text-sm text-gray-600 hover:text-gray-800"
                                                                            >
                                                                                Edit
                                                                            </Link>
                                                                            <button
                                                                                @click="deleteCategory(grandchild.id)"
                                                                                class="text-sm text-red-600 hover:text-red-800"
                                                                            >
                                                                                Delete
                                                                            </button>
                                                                        </div>
                                                                    </div>
                                                                    <!-- Mobile buttons (visible only on mobile) -->
                                                                    <div v-if="can.manageCategories" class="md:hidden mt-3 grid grid-cols-2 gap-2">
                                                                        <Link
                                                                            :href="route('locations.categories.edit', [location.id, grandchild.id])"
                                                                            class="text-sm text-gray-600 hover:text-gray-800 border border-gray-600 rounded-md px-3 py-2 min-h-[44px] flex items-center justify-center"
                                                                        >
                                                                            Edit
                                                                        </Link>
                                                                        <button
                                                                            @click="deleteCategory(grandchild.id)"
                                                                            class="text-sm text-red-600 hover:text-red-800 border border-red-600 rounded-md px-3 py-2 min-h-[44px] flex items-center justify-center"
                                                                        >
                                                                            Delete
                                                                        </button>
                                                                    </div>
                                                                </div>
                                                            </template>
                                                        </draggable>
                                                    </div>
                                                </div>
                                            </template>
                                        </draggable>
                                    </div>
                                </div>
                            </template>
                        </draggable>
                    </div>
                </div>
            </div>
        </div>
    </AuthenticatedLayout>
</template>

