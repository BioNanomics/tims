<script setup lang="ts">
import { computed, ref } from 'vue';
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

const props = withDefaults(defineProps<{
    categories: CategoryWithHierarchy[];
    modelValue: number[];
    error?: string;
    label?: string;
    cascadeSelection?: boolean;
}>(), {
    cascadeSelection: false,
});

const emit = defineEmits<{
    (e: 'update:modelValue', value: number[]): void;
}>();

// Track which categories are expanded (by id)
const expandedIds = ref<Set<number>>(new Set());

const isExpanded = (categoryId: number) => {
    return expandedIds.value.has(categoryId);
};

const toggleExpand = (categoryId: number) => {
    const newSet = new Set(expandedIds.value);
    if (newSet.has(categoryId)) {
        newSet.delete(categoryId);
    } else {
        newSet.add(categoryId);
    }
    expandedIds.value = newSet;
};

const hasChildren = (node: CategoryTreeNode) => {
    return node.children && node.children.length > 0;
};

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

// Flatten the category tree for lookup
const flattenedCategories = computed(() => {
    const result: CategoryTreeNode[] = [];

    const flatten = (nodes: CategoryTreeNode[]) => {
        for (const node of nodes) {
            result.push(node);
            if (node.children && node.children.length > 0) {
                flatten(node.children);
            }
        }
    };

    flatten(categoryTree.value);
    return result;
});

// Build a parent map: child ID -> parent ID (using the original categories with parent_id)
const parentMap = computed(() => {
    const map = new Map<number, number>();

    for (const cat of props.categories) {
        if (cat.parent_id !== null) {
            map.set(cat.id, cat.parent_id);
        }
    }

    return map;
});

// Get all ancestor IDs for a given category ID
const getAncestorIds = (categoryId: number): number[] => {
    const ancestors: number[] = [];
    let currentId: number | undefined = parentMap.value.get(categoryId);

    while (currentId !== undefined) {
        ancestors.push(currentId);
        currentId = parentMap.value.get(currentId);
    }

    return ancestors;
};

const toggleCategory = (categoryId: number) => {
    const current = [...props.modelValue];
    const index = current.indexOf(categoryId);
    if (index > -1) {
        // Unchecking: only remove the selected node, don't cascade
        current.splice(index, 1);
    } else {
        // Checking: add the selected node
        current.push(categoryId);

        // If cascadeSelection is enabled, also add all parent categories
        if (props.cascadeSelection) {
            const ancestorIds = getAncestorIds(categoryId);
            for (const ancestorId of ancestorIds) {
                if (!current.includes(ancestorId)) {
                    current.push(ancestorId);
                }
            }
        }

        // Auto-expand if the selected node has children
        const node = flattenedCategories.value.find(cat => cat.id === categoryId);
        if (node && hasChildren(node) && !isExpanded(categoryId)) {
            toggleExpand(categoryId);
        }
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
        
        <div v-else class="mt-2 border border-gray-200 rounded-lg p-3 md:p-4 max-h-64 overflow-y-auto bg-surface">
            <template v-for="category in categoryTree" :key="category.id">
                <div class="category-node">
                    <!-- Root category -->
                    <div class="flex items-center py-2 md:py-1 hover:bg-gray-50 rounded px-2 md:px-1 min-h-[44px]">
                        <button
                            v-if="hasChildren(category)"
                            type="button"
                            @click="toggleExpand(category.id)"
                            class="mr-2 p-2 md:p-1 rounded text-gray-500 hover:text-gray-600 focus:outline-none focus-visible:ring-2 focus-visible:ring-brand-500 min-h-[44px] md:min-h-0 min-w-[44px] md:min-w-0 flex items-center justify-center"
                            :aria-label="`${isExpanded(category.id) ? 'Collapse' : 'Expand'} ${category.name}`"
                        >
                            <svg class="w-5 h-5 md:w-4 md:h-4 transition-transform" :class="{ 'rotate-90': isExpanded(category.id) }" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 5l7 7-7 7" />
                            </svg>
                        </button>
                        <span v-else class="w-12 md:w-5 mr-2 md:mr-1"></span>
                        <label class="flex items-center cursor-pointer flex-1 min-h-[44px] md:min-h-0">
                            <input
                                type="checkbox"
                                :checked="isSelected(category.id)"
                                @change="toggleCategory(category.id)"
                                class="rounded text-brand-600 shadow-sm focus:ring-brand-500 h-6 w-6 md:h-5 md:w-5"
                            />
                            <span class="ml-3 md:ml-2 text-base md:text-sm text-gray-700 font-medium">{{ category.name }}</span>
                            <span v-if="hasChildren(category)" class="ml-2 md:ml-1 text-sm md:text-xs text-gray-500">
                                ({{ category.children.length }})
                            </span>
                        </label>
                    </div>

                    <!-- First level children -->
                    <div v-if="hasChildren(category) && isExpanded(category.id)" class="ml-6 md:ml-5 border-l border-gray-200 pl-3 md:pl-3">
                        <template v-for="child in category.children" :key="child.id">
                            <div class="flex items-center py-2 md:py-1 hover:bg-gray-50 rounded px-2 md:px-1 min-h-[44px]">
                                <button
                                    v-if="hasChildren(child)"
                                    type="button"
                                    @click="toggleExpand(child.id)"
                                    class="mr-2 p-2 md:p-1 rounded text-gray-500 hover:text-gray-600 focus:outline-none focus-visible:ring-2 focus-visible:ring-brand-500 min-h-[44px] md:min-h-0 min-w-[44px] md:min-w-0 flex items-center justify-center"
                                    :aria-label="`${isExpanded(child.id) ? 'Collapse' : 'Expand'} ${child.name}`"
                                >
                                    <svg class="w-5 h-5 md:w-4 md:h-4 transition-transform" :class="{ 'rotate-90': isExpanded(child.id) }" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 5l7 7-7 7" />
                                    </svg>
                                </button>
                                <span v-else class="w-12 md:w-5 mr-2 md:mr-1"></span>
                                <label class="flex items-center cursor-pointer flex-1 min-h-[44px] md:min-h-0">
                                    <input
                                        type="checkbox"
                                        :checked="isSelected(child.id)"
                                        @change="toggleCategory(child.id)"
                                        class="rounded text-brand-600 shadow-sm focus:ring-brand-500 h-6 w-6 md:h-5 md:w-5"
                                    />
                                    <span class="ml-3 md:ml-2 text-base md:text-sm text-gray-600">{{ child.name }}</span>
                                    <span v-if="hasChildren(child)" class="ml-2 md:ml-1 text-sm md:text-xs text-gray-500">
                                        ({{ child.children.length }})
                                    </span>
                                </label>
                            </div>

                            <!-- Second level children (grandchildren) -->
                            <div v-if="hasChildren(child) && isExpanded(child.id)" class="ml-6 md:ml-5 border-l border-gray-200 pl-3 md:pl-3">
                                <template v-for="grandchild in child.children" :key="grandchild.id">
                                    <div class="flex items-center py-2 md:py-1 hover:bg-gray-50 rounded px-2 md:px-1 min-h-[44px]">
                                        <button
                                            v-if="hasChildren(grandchild)"
                                            type="button"
                                            @click="toggleExpand(grandchild.id)"
                                            class="mr-2 p-2 md:p-1 rounded text-gray-500 hover:text-gray-600 focus:outline-none focus-visible:ring-2 focus-visible:ring-brand-500 min-h-[44px] md:min-h-0 min-w-[44px] md:min-w-0 flex items-center justify-center"
                                            :aria-label="`${isExpanded(grandchild.id) ? 'Collapse' : 'Expand'} ${grandchild.name}`"
                                        >
                                            <svg class="w-5 h-5 md:w-4 md:h-4 transition-transform" :class="{ 'rotate-90': isExpanded(grandchild.id) }" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 5l7 7-7 7" />
                                            </svg>
                                        </button>
                                        <span v-else class="w-12 md:w-5 mr-2 md:mr-1"></span>
                                        <label class="flex items-center cursor-pointer flex-1 min-h-[44px] md:min-h-0">
                                            <input
                                                type="checkbox"
                                                :checked="isSelected(grandchild.id)"
                                                @change="toggleCategory(grandchild.id)"
                                                class="rounded text-brand-600 shadow-sm focus:ring-brand-500 h-6 w-6 md:h-5 md:w-5"
                                            />
                                            <span class="ml-3 md:ml-2 text-base md:text-sm text-gray-500">{{ grandchild.name }}</span>
                                            <span v-if="hasChildren(grandchild)" class="ml-2 md:ml-1 text-sm md:text-xs text-gray-500">
                                                ({{ grandchild.children.length }})
                                            </span>
                                        </label>
                                    </div>

                                    <!-- Third level (great-grandchildren) -->
                                    <div v-if="hasChildren(grandchild) && isExpanded(grandchild.id)" class="ml-6 md:ml-5 border-l border-gray-200 pl-3 md:pl-3">
                                        <template v-for="ggc in grandchild.children" :key="ggc.id">
                                            <div class="flex items-center py-2 md:py-1 hover:bg-gray-50 rounded px-2 md:px-1 min-h-[44px]">
                                                <button
                                                    v-if="hasChildren(ggc)"
                                                    type="button"
                                                    @click="toggleExpand(ggc.id)"
                                                    class="mr-2 p-2 md:p-1 rounded text-gray-500 hover:text-gray-600 focus:outline-none focus-visible:ring-2 focus-visible:ring-brand-500 min-h-[44px] md:min-h-0 min-w-[44px] md:min-w-0 flex items-center justify-center"
                                                    :aria-label="`${isExpanded(ggc.id) ? 'Collapse' : 'Expand'} ${ggc.name}`"
                                                >
                                                    <svg class="w-5 h-5 md:w-4 md:h-4 transition-transform" :class="{ 'rotate-90': isExpanded(ggc.id) }" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 5l7 7-7 7" />
                                                    </svg>
                                                </button>
                                                <span v-else class="w-12 md:w-5 mr-2 md:mr-1"></span>
                                                <label class="flex items-center cursor-pointer flex-1 min-h-[44px] md:min-h-0">
                                                    <input
                                                        type="checkbox"
                                                        :checked="isSelected(ggc.id)"
                                                        @change="toggleCategory(ggc.id)"
                                                        class="rounded text-brand-600 shadow-sm focus:ring-brand-500 h-6 w-6 md:h-5 md:w-5"
                                                    />
                                                    <span class="ml-3 md:ml-2 text-base md:text-sm text-gray-500">{{ ggc.name }}</span>
                                                    <span v-if="hasChildren(ggc)" class="ml-2 md:ml-1 text-sm md:text-xs text-gray-500">
                                                        ({{ ggc.children.length }})
                                                    </span>
                                                </label>
                                            </div>

                                            <!-- Fourth level (great-great-grandchildren) - leaf nodes -->
                                            <div v-if="hasChildren(ggc) && isExpanded(ggc.id)" class="ml-6 md:ml-5 border-l border-gray-200 pl-3 md:pl-3">
                                                <div v-for="gggc in ggc.children" :key="gggc.id" class="flex items-center py-2 md:py-1 hover:bg-gray-50 rounded px-2 md:px-1 min-h-[44px]">
                                                    <span class="w-12 md:w-5 mr-2 md:mr-1"></span>
                                                    <label class="flex items-center cursor-pointer flex-1 min-h-[44px] md:min-h-0">
                                                        <input
                                                            type="checkbox"
                                                            :checked="isSelected(gggc.id)"
                                                            @change="toggleCategory(gggc.id)"
                                                            class="rounded text-brand-600 shadow-sm focus:ring-brand-500 h-6 w-6 md:h-5 md:w-5"
                                                        />
                                                        <span class="ml-3 md:ml-2 text-base md:text-sm text-gray-500">{{ gggc.name }}</span>
                                                    </label>
                                                </div>
                                            </div>
                                        </template>
                                    </div>
                                </template>
                            </div>
                        </template>
                    </div>
                </div>
            </template>
        </div>
        
        <!-- Selected categories summary -->
        <div v-if="modelValue.length > 0" class="mt-2 flex flex-wrap gap-2">
            <span
                v-for="catId in modelValue"
                :key="catId"
                class="inline-flex items-center px-3 py-2 md:px-2 md:py-0.5 rounded text-sm md:text-xs font-medium bg-brand-100 text-brand-800"
            >
                {{ categories.find(c => c.id === catId)?.full_path || 'Unknown' }}
                <button
                    type="button"
                    @click="toggleCategory(catId)"
                    class="ml-2 md:ml-1 text-link hover:text-brand-900 min-h-[24px] min-w-[24px] flex items-center justify-center"
                    :aria-label="`Remove ${categories.find(c => c.id === catId)?.full_path || 'category'}`"
                >
                    <span class="text-lg md:text-base">×</span>
                </button>
            </span>
        </div>
        
        <InputError v-if="error" :message="error" class="mt-2" />
    </div>
</template>

