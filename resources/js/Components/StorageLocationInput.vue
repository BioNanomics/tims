<script setup lang="ts">
import { computed, ref } from 'vue';
import InputLabel from '@/Components/InputLabel.vue';
import TextInput from '@/Components/TextInput.vue';
import InputError from '@/Components/InputError.vue';

export interface StorageLocationNode {
    id: number;
    name: string;
    path: string;
    depth: number;
    children?: StorageLocationNode[];
}

interface Props {
    mode: 'freeform' | 'hierarchy' | 'both';
    storageLocations?: StorageLocationNode[];
    freeformValue?: string;
    selectedIds?: number[];
    freeformError?: string;
    hierarchyError?: string;
    label?: string;
    cascadeSelection?: boolean;
}

const props = withDefaults(defineProps<Props>(), {
    mode: 'freeform',
    storageLocations: () => [],
    freeformValue: '',
    selectedIds: () => [],
    freeformError: '',
    hierarchyError: '',
    label: 'Storage Location (Optional)',
    cascadeSelection: false,
});

const emit = defineEmits<{
    'update:freeformValue': [value: string];
    'update:selectedIds': [value: number[]];
}>();

// Track which storage locations are expanded (by id)
const expandedIds = ref<Set<number>>(new Set());

const isExpanded = (locationId: number) => {
    return expandedIds.value.has(locationId);
};

const toggleExpand = (locationId: number) => {
    const newSet = new Set(expandedIds.value);
    if (newSet.has(locationId)) {
        newSet.delete(locationId);
    } else {
        newSet.add(locationId);
    }
    expandedIds.value = newSet;
};

const hasChildren = (node: StorageLocationNode) => {
    return node.children && node.children.length > 0;
};

// Flatten the hierarchical storage locations for lookup
const flattenedLocations = computed(() => {
    const result: StorageLocationNode[] = [];

    const flatten = (nodes: StorageLocationNode[]) => {
        for (const node of nodes) {
            result.push(node);
            if (node.children && node.children.length > 0) {
                flatten(node.children);
            }
        }
    };

    flatten(props.storageLocations);
    return result;
});

// Build a parent map: child ID -> parent ID
const parentMap = computed(() => {
    const map = new Map<number, number>();

    const buildMap = (nodes: StorageLocationNode[], parentId: number | null) => {
        for (const node of nodes) {
            if (parentId !== null) {
                map.set(node.id, parentId);
            }
            if (node.children && node.children.length > 0) {
                buildMap(node.children, node.id);
            }
        }
    };

    buildMap(props.storageLocations, null);
    return map;
});

// Get all ancestor IDs for a given location ID
const getAncestorIds = (locationId: number): number[] => {
    const ancestors: number[] = [];
    let currentId: number | undefined = parentMap.value.get(locationId);

    while (currentId !== undefined) {
        ancestors.push(currentId);
        currentId = parentMap.value.get(currentId);
    }

    return ancestors;
};

const showFreeform = computed(() => props.mode === 'freeform' || props.mode === 'both');
const showHierarchy = computed(() => (props.mode === 'hierarchy' || props.mode === 'both') && props.storageLocations.length > 0);

const toggleLocation = (locationId: number) => {
    const current = [...props.selectedIds];
    const index = current.indexOf(locationId);
    if (index > -1) {
        // Unchecking: only remove the selected node, don't cascade
        current.splice(index, 1);
    } else {
        // Checking: add the selected node
        current.push(locationId);

        // Auto-expand if the selected node has children
        const node = flattenedLocations.value.find(loc => loc.id === locationId);
        if (node && hasChildren(node) && !isExpanded(locationId)) {
            toggleExpand(locationId);
        }

        // If cascadeSelection is enabled, also add all parent storage locations
        if (props.cascadeSelection) {
            const ancestorIds = getAncestorIds(locationId);
            for (const ancestorId of ancestorIds) {
                if (!current.includes(ancestorId)) {
                    current.push(ancestorId);
                    // Auto-expand ancestor to show the hierarchy
                    if (!isExpanded(ancestorId)) {
                        toggleExpand(ancestorId);
                    }
                }
            }
        }
    }
    emit('update:selectedIds', current);
};

const isSelected = (locationId: number) => {
    return props.selectedIds.includes(locationId);
};

const updateFreeform = (value: string | number | null) => {
    emit('update:freeformValue', value !== null ? String(value) : '');
};
</script>

<template>
    <div class="space-y-4">
        <InputLabel :value="props.label" />

        <!-- Hierarchy Tree Select (Multi-select with checkboxes) -->
        <div v-if="showHierarchy">
            <label v-if="props.mode === 'both'" class="text-sm text-gray-600 block mb-2">
                Select from predefined locations:
            </label>

            <div class="border border-gray-200 rounded-lg p-3 max-h-64 overflow-y-auto bg-surface">
                <template v-for="loc in props.storageLocations" :key="loc.id">
                    <div class="storage-node">
                        <!-- Root location -->
                        <div class="flex items-center py-1 hover:bg-gray-50 rounded px-1">
                            <button
                                v-if="hasChildren(loc)"
                                type="button"
                                @click="toggleExpand(loc.id)"
                                :aria-label="`${isExpanded(loc.id) ? 'Collapse' : 'Expand'} ${loc.name}`"
                                :aria-expanded="isExpanded(loc.id)"
                                class="mr-1 p-1 rounded text-gray-500 hover:text-gray-600 focus:outline-none focus-visible:ring-2 focus-visible:ring-brand-500"
                            >
                                <svg class="w-4 h-4 transition-transform" :class="{ 'rotate-90': isExpanded(loc.id) }" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 5l7 7-7 7" />
                                </svg>
                            </button>
                            <span v-else class="w-6 mr-1"></span>
                            <label class="flex items-center cursor-pointer flex-1">
                                <input
                                    type="checkbox"
                                    :checked="isSelected(loc.id)"
                                    @change="toggleLocation(loc.id)"
                                    class="h-5 w-5 rounded text-brand-600 shadow-sm focus:ring-brand-500"
                                />
                                <span class="ml-2 text-sm text-gray-700 font-medium">{{ loc.name }}</span>
                                <span v-if="hasChildren(loc)" class="ml-1 text-xs text-gray-500">
                                    ({{ loc.children?.length }})
                                </span>
                            </label>
                        </div>

                        <!-- First level children -->
                        <div v-if="hasChildren(loc) && isExpanded(loc.id)" class="ml-5 border-l border-gray-200 pl-3">
                            <template v-for="child in loc.children" :key="child.id">
                                <div class="flex items-center py-1 hover:bg-gray-50 rounded px-1">
                                    <button
                                        v-if="hasChildren(child)"
                                        type="button"
                                        @click="toggleExpand(child.id)"
                                        :aria-label="`${isExpanded(child.id) ? 'Collapse' : 'Expand'} ${child.name}`"
                                        :aria-expanded="isExpanded(child.id)"
                                        class="mr-1 p-1 rounded text-gray-500 hover:text-gray-600 focus:outline-none focus-visible:ring-2 focus-visible:ring-brand-500"
                                    >
                                        <svg class="w-4 h-4 transition-transform" :class="{ 'rotate-90': isExpanded(child.id) }" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 5l7 7-7 7" />
                                        </svg>
                                    </button>
                                    <span v-else class="w-6 mr-1"></span>
                                    <label class="flex items-center cursor-pointer flex-1">
                                        <input
                                            type="checkbox"
                                            :checked="isSelected(child.id)"
                                            @change="toggleLocation(child.id)"
                                            class="h-5 w-5 rounded text-brand-600 shadow-sm focus:ring-brand-500"
                                        />
                                        <span class="ml-2 text-sm text-gray-600">{{ child.name }}</span>
                                        <span v-if="hasChildren(child)" class="ml-1 text-xs text-gray-500">
                                            ({{ child.children?.length }})
                                        </span>
                                    </label>
                                </div>

                                <!-- Second level children (grandchildren) -->
                                <div v-if="hasChildren(child) && isExpanded(child.id)" class="ml-5 border-l border-gray-200 pl-3">
                                    <template v-for="grandchild in child.children" :key="grandchild.id">
                                        <div class="flex items-center py-1 hover:bg-gray-50 rounded px-1">
                                            <button
                                                v-if="hasChildren(grandchild)"
                                                type="button"
                                                @click="toggleExpand(grandchild.id)"
                                                :aria-label="`${isExpanded(grandchild.id) ? 'Collapse' : 'Expand'} ${grandchild.name}`"
                                                :aria-expanded="isExpanded(grandchild.id)"
                                                class="mr-1 p-1 rounded text-gray-500 hover:text-gray-600 focus:outline-none focus-visible:ring-2 focus-visible:ring-brand-500"
                                            >
                                                <svg class="w-4 h-4 transition-transform" :class="{ 'rotate-90': isExpanded(grandchild.id) }" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 5l7 7-7 7" />
                                                </svg>
                                            </button>
                                            <span v-else class="w-6 mr-1"></span>
                                            <label class="flex items-center cursor-pointer flex-1">
                                                <input
                                                    type="checkbox"
                                                    :checked="isSelected(grandchild.id)"
                                                    @change="toggleLocation(grandchild.id)"
                                                    class="h-5 w-5 rounded text-brand-600 shadow-sm focus:ring-brand-500"
                                                />
                                                <span class="ml-2 text-sm text-gray-500">{{ grandchild.name }}</span>
                                                <span v-if="hasChildren(grandchild)" class="ml-1 text-xs text-gray-500">
                                                    ({{ grandchild.children?.length }})
                                                </span>
                                            </label>
                                        </div>

                                        <!-- Third level (great-grandchildren) -->
                                        <div v-if="hasChildren(grandchild) && isExpanded(grandchild.id)" class="ml-5 border-l border-gray-200 pl-3">
                                            <template v-for="ggc in grandchild.children" :key="ggc.id">
                                                <div class="flex items-center py-1 hover:bg-gray-50 rounded px-1">
                                                    <button
                                                        v-if="hasChildren(ggc)"
                                                        type="button"
                                                        @click="toggleExpand(ggc.id)"
                                                        :aria-label="`${isExpanded(ggc.id) ? 'Collapse' : 'Expand'} ${ggc.name}`"
                                                        :aria-expanded="isExpanded(ggc.id)"
                                                        class="mr-1 p-1 rounded text-gray-500 hover:text-gray-600 focus:outline-none focus-visible:ring-2 focus-visible:ring-brand-500"
                                                    >
                                                        <svg class="w-4 h-4 transition-transform" :class="{ 'rotate-90': isExpanded(ggc.id) }" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 5l7 7-7 7" />
                                                        </svg>
                                                    </button>
                                                    <span v-else class="w-6 mr-1"></span>
                                                    <label class="flex items-center cursor-pointer flex-1">
                                                        <input
                                                            type="checkbox"
                                                            :checked="isSelected(ggc.id)"
                                                            @change="toggleLocation(ggc.id)"
                                                            class="h-5 w-5 rounded text-brand-600 shadow-sm focus:ring-brand-500"
                                                        />
                                                        <span class="ml-2 text-sm text-gray-500">{{ ggc.name }}</span>
                                                        <span v-if="hasChildren(ggc)" class="ml-1 text-xs text-gray-500">
                                                            ({{ ggc.children?.length }})
                                                        </span>
                                                    </label>
                                                </div>

                                                <!-- Fourth level (great-great-grandchildren) - leaf nodes -->
                                                <div v-if="hasChildren(ggc) && isExpanded(ggc.id)" class="ml-5 border-l border-gray-200 pl-3">
                                                    <div v-for="gggc in ggc.children" :key="gggc.id" class="flex items-center py-1 hover:bg-gray-50 rounded px-1">
                                                        <span class="w-6 mr-1"></span>
                                                        <label class="flex items-center cursor-pointer flex-1">
                                                            <input
                                                                type="checkbox"
                                                                :checked="isSelected(gggc.id)"
                                                                @change="toggleLocation(gggc.id)"
                                                                class="h-5 w-5 rounded text-brand-600 shadow-sm focus:ring-brand-500"
                                                            />
                                                            <span class="ml-2 text-sm text-gray-500">{{ gggc.name }}</span>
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

            <!-- Selected locations summary -->
            <div v-if="props.selectedIds.length > 0" class="mt-2 flex flex-wrap gap-1">
                <span
                    v-for="locId in props.selectedIds"
                    :key="locId"
                    class="inline-flex items-center px-2 py-0.5 rounded text-xs font-medium bg-brand-100 text-brand-800"
                >
                    {{ flattenedLocations.find(l => l.id === locId)?.path || 'Unknown' }}
                    <button
                        type="button"
                        @click="toggleLocation(locId)"
                        class="ml-1 text-link hover:text-brand-900"
                    >
                        ×
                    </button>
                </span>
            </div>

            <InputError :message="props.hierarchyError" class="mt-2" />
        </div>

        <!-- Freeform Text Input -->
        <div v-if="showFreeform">
            <label v-if="props.mode === 'both'" class="text-sm text-gray-600 block mb-1">
                {{ props.mode === 'both' ? 'Or enter a custom location:' : '' }}
            </label>
            <TextInput
                :model-value="props.freeformValue"
                @update:model-value="updateFreeform"
                type="text"
                class="block w-full"
                placeholder="e.g., Shelf 3, Row B"
            />
            <InputError :message="props.freeformError" class="mt-2" />
        </div>

        <!-- No storage locations configured message -->
        <div v-if="props.mode === 'hierarchy' && props.storageLocations.length === 0" class="text-sm text-gray-500 italic">
            No storage locations have been configured for this location yet.
        </div>
    </div>
</template>

