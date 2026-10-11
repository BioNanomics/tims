<script setup lang="ts">
import { Link, router } from '@inertiajs/vue3';
import draggable from 'vuedraggable';
import { ref } from 'vue';

interface Category {
    id: number;
    name: string;
    description: string | null;
    parent_id: number | null;
    sort_order: number;
    children?: Category[];
}

interface Props {
    category: Category;
    locationId: number;
    canManage: boolean;
    level?: number;
    onDragEnd: (categoryId: number) => void;
}

const props = withDefaults(defineProps<Props>(), {
    level: 0,
});

const deleteCategory = (catId: number) => {
    if (confirm('Are you sure you want to delete this category? This will also remove it from all items.')) {
        router.delete(route('locations.categories.destroy', [props.locationId, catId]), {
            preserveScroll: true,
        });
    }
};

// Determine background color based on nesting level
const getBgClass = (level: number): string => {
    const classes = ['bg-gray-50', 'bg-gray-100', 'bg-gray-50', 'bg-gray-100'];
    return classes[level % classes.length];
};
</script>

<template>
    <div>
        <!-- Category Item -->
        <div :class="['p-3 rounded-lg border border-transparent hover:border-gray-200', getBgClass(level)]">
            <div class="md:flex md:items-center md:justify-between">
                <div class="flex items-center flex-1">
                    <span class="drag-handle cursor-grab mr-2 text-gray-500 hover:text-gray-600 min-h-[44px] min-w-[44px] flex items-center justify-center flex-shrink-0">
                        <svg class="h-5 w-5" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M4 8h16M4 16h16" />
                        </svg>
                    </span>
                    <div class="flex-1">
                        <Link :href="route('locations.categories.show', [locationId, category.id])" class="font-medium text-gray-900 hover:text-gray-700">
                            {{ category.name }}
                        </Link>
                        <p v-if="category.description" class="mt-1 text-sm text-gray-500">{{ category.description }}</p>
                    </div>
                </div>
                <!-- Desktop buttons (hidden on mobile) -->
                <div v-if="canManage" class="hidden md:flex items-center gap-2">
                    <Link
                        :href="route('locations.categories.edit', [locationId, category.id])"
                        class="text-sm text-gray-600 hover:text-gray-800"
                    >
                        Edit
                    </Link>
                    <button
                        @click="deleteCategory(category.id)"
                        class="text-sm text-red-700 hover:text-red-800"
                    >
                        Delete
                    </button>
                </div>
            </div>
            <!-- Mobile buttons (visible only on mobile) -->
            <div v-if="canManage" class="md:hidden mt-3 grid grid-cols-2 gap-2">
                <Link
                    :href="route('locations.categories.edit', [locationId, category.id])"
                    class="text-sm text-gray-600 hover:text-gray-800 border border-gray-600 rounded-md px-3 py-2 min-h-[44px] flex items-center justify-center"
                >
                    Edit
                </Link>
                <button
                    @click="deleteCategory(category.id)"
                    class="text-sm text-red-700 hover:text-red-800 border border-red-600 rounded-md px-3 py-2 min-h-[44px] flex items-center justify-center"
                >
                    Delete
                </button>
            </div>
        </div>

        <!-- Children (recursive) -->
        <div v-if="category.children && category.children.length > 0" class="ml-4 sm:ml-6 mt-2">
            <draggable
                v-model="category.children"
                item-key="id"
                handle=".drag-handle"
                ghost-class="opacity-50"
                @end="onDragEnd(category.id)"
                class="space-y-2"
            >
                <!-- Recursive call to render nested children (no comments inside #item: vuedraggable requires a single child) -->
                <template #item="{ element: child }">
                    <CategoryTreeItem
                        :category="child"
                        :location-id="locationId"
                        :can-manage="canManage"
                        :level="level + 1"
                        :on-drag-end="onDragEnd"
                    />
                </template>
            </draggable>
        </div>
    </div>
</template>

