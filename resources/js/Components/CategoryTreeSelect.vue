<script setup lang="ts">
import { computed } from 'vue';
import InputLabel from '@/Components/InputLabel.vue';
import InputError from '@/Components/InputError.vue';

export interface CategoryWithHierarchy {
    id: number;
    name: string;
    parent_id: number | null;
    custom_fields: any[] | null;
    depth: number;
    full_path: string;
}

interface CategoryTreeNode extends CategoryWithHierarchy {
    children: CategoryTreeNode[];
}

const props = defineProps<{
    categories: CategoryWithHierarchy[];
    modelValue: number[];
    error?: string;
    label?: string;
}>();

const emit = defineEmits<{
    (e: 'update:modelValue', value: number[]): void;
}>();

// Build tree structure from flat list
const categoryTree = computed((): CategoryTreeNode[] => {
    const categoryMap = new Map<number, CategoryTreeNode>();
    const roots: CategoryTreeNode[] = [];

    // Initialize all categories with empty children arrays
    props.categories.forEach(cat => {
        categoryMap.set(cat.id, { ...cat, children: [] });
    });

    // Build tree structure
    props.categories.forEach(cat => {
        const categoryNode = categoryMap.get(cat.id)!;
        if (cat.parent_id === null) {
            roots.push(categoryNode);
        } else {
            const parent = categoryMap.get(cat.parent_id);
            if (parent) {
                parent.children.push(categoryNode);
            } else {
                // Parent not in current location, treat as root
                roots.push(categoryNode);
            }
        }
    });

    // Sort roots and children alphabetically
    const sortNodes = (nodes: CategoryTreeNode[]) => {
        nodes.sort((a, b) => a.name.localeCompare(b.name));
        nodes.forEach(node => sortNodes(node.children));
    };
    sortNodes(roots);

    return roots;
});

const toggleCategory = (categoryId: number) => {
    const current = [...props.modelValue];
    const index = current.indexOf(categoryId);
    if (index > -1) {
        current.splice(index, 1);
    } else {
        current.push(categoryId);
    }
    emit('update:modelValue', current);
};

const isSelected = (categoryId: number) => {
    return props.modelValue.includes(categoryId);
};
</script>

<template>
    <div>
        <InputLabel v-if="label" :value="label" />
        
        <div v-if="categories.length === 0" class="text-sm text-gray-500 italic mt-2">
            No categories available.
        </div>
        
        <div v-else class="mt-2 border border-gray-200 rounded-lg p-3 max-h-64 overflow-y-auto bg-white">
            <template v-for="category in categoryTree" :key="category.id">
                <div class="category-node">
                    <!-- Root category -->
                    <label class="flex items-center py-1 hover:bg-gray-50 rounded px-1 cursor-pointer">
                        <input
                            type="checkbox"
                            :checked="isSelected(category.id)"
                            @change="toggleCategory(category.id)"
                            class="rounded border-gray-300 text-indigo-600 shadow-sm focus:ring-indigo-500"
                        />
                        <span class="ml-2 text-sm text-gray-700 font-medium">{{ category.name }}</span>
                        <span v-if="category.children.length > 0" class="ml-1 text-xs text-gray-400">
                            ({{ category.children.length }})
                        </span>
                    </label>
                    
                    <!-- First level children -->
                    <div v-if="category.children.length > 0" class="ml-5 border-l border-gray-200 pl-3">
                        <template v-for="child in category.children" :key="child.id">
                            <label class="flex items-center py-1 hover:bg-gray-50 rounded px-1 cursor-pointer">
                                <input
                                    type="checkbox"
                                    :checked="isSelected(child.id)"
                                    @change="toggleCategory(child.id)"
                                    class="rounded border-gray-300 text-indigo-600 shadow-sm focus:ring-indigo-500"
                                />
                                <span class="ml-2 text-sm text-gray-600">{{ child.name }}</span>
                                <span v-if="child.children.length > 0" class="ml-1 text-xs text-gray-400">
                                    ({{ child.children.length }})
                                </span>
                            </label>
                            
                            <!-- Second level children (grandchildren) -->
                            <div v-if="child.children.length > 0" class="ml-5 border-l border-gray-200 pl-3">
                                <template v-for="grandchild in child.children" :key="grandchild.id">
                                    <label class="flex items-center py-1 hover:bg-gray-50 rounded px-1 cursor-pointer">
                                        <input
                                            type="checkbox"
                                            :checked="isSelected(grandchild.id)"
                                            @change="toggleCategory(grandchild.id)"
                                            class="rounded border-gray-300 text-indigo-600 shadow-sm focus:ring-indigo-500"
                                        />
                                        <span class="ml-2 text-sm text-gray-500">{{ grandchild.name }}</span>
                                    </label>
                                    
                                    <!-- Third level (great-grandchildren) - show with full path -->
                                    <div v-if="grandchild.children && grandchild.children.length > 0" class="ml-5 border-l border-gray-200 pl-3">
                                        <label v-for="ggc in grandchild.children" :key="ggc.id" class="flex items-center py-1 hover:bg-gray-50 rounded px-1 cursor-pointer">
                                            <input
                                                type="checkbox"
                                                :checked="isSelected(ggc.id)"
                                                @change="toggleCategory(ggc.id)"
                                                class="rounded border-gray-300 text-indigo-600 shadow-sm focus:ring-indigo-500"
                                            />
                                            <span class="ml-2 text-sm text-gray-400">{{ ggc.name }}</span>
                                        </label>
                                    </div>
                                </template>
                            </div>
                        </template>
                    </div>
                </div>
            </template>
        </div>
        
        <!-- Selected categories summary -->
        <div v-if="modelValue.length > 0" class="mt-2 flex flex-wrap gap-1">
            <span
                v-for="catId in modelValue"
                :key="catId"
                class="inline-flex items-center px-2 py-0.5 rounded text-xs font-medium bg-indigo-100 text-indigo-800"
            >
                {{ categories.find(c => c.id === catId)?.full_path || 'Unknown' }}
                <button
                    type="button"
                    @click="toggleCategory(catId)"
                    class="ml-1 text-indigo-600 hover:text-indigo-900"
                >
                    ×
                </button>
            </span>
        </div>
        
        <InputError v-if="error" :message="error" class="mt-2" />
    </div>
</template>

