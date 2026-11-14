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

interface StorageLocation {
    id: number;
    name: string;
    path: string;
    depth: number;
    sort_order: number;
    parent_id: number | null;
    type?: 'bin' | 'robot';
    children?: StorageLocation[];
}

interface Location {
    id: number;
    name: string;
    storage_location_mode: 'freeform' | 'hierarchy' | 'both';
}

const props = defineProps<{
    location: Location;
    storageLocations: StorageLocation[];
}>();

const showAddForm = ref(false);
const editingId = ref<number | null>(null);
const selectedParentId = ref<number | null>(null);
const isSaving = ref(false);

// Create a reactive copy of storageLocations for drag-and-drop
const localStorageLocations = ref<StorageLocation[]>(JSON.parse(JSON.stringify(props.storageLocations)));

// Watch for prop changes (e.g., after Inertia form submission) and sync local copy
watch(() => props.storageLocations, (newLocations) => {
    localStorageLocations.value = JSON.parse(JSON.stringify(newLocations));
}, { deep: true });

const addForm = useForm({
    name: '',
    parent_id: null as number | null,
    type: 'bin' as 'bin' | 'robot',
});

const editForm = useForm({
    name: '',
    parent_id: null as number | null,
    type: 'bin' as 'bin' | 'robot',
});

const modeForm = useForm({
    storage_location_mode: props.location.storage_location_mode,
});

const flattenLocations = (locations: StorageLocation[], result: StorageLocation[] = []): StorageLocation[] => {
    for (const loc of locations) {
        result.push(loc);
        if (loc.children && loc.children.length > 0) {
            flattenLocations(loc.children, result);
        }
    }
    return result;
};

const allLocations = computed(() => flattenLocations(localStorageLocations.value));

const startAdd = (parentId: number | null = null) => {
    selectedParentId.value = parentId;
    addForm.reset();
    addForm.parent_id = parentId;
    showAddForm.value = true;
    editingId.value = null;
};

const cancelAdd = () => {
    showAddForm.value = false;
    addForm.reset();
};

const submitAdd = () => {
    addForm.post(route('locations.storage-locations.store', props.location.id), {
        preserveScroll: true,
        onSuccess: () => {
            showAddForm.value = false;
            addForm.reset();
        },
    });
};

const startEdit = (loc: StorageLocation) => {
    editingId.value = loc.id;
    editForm.name = loc.name;
    editForm.parent_id = loc.parent_id;
    editForm.type = loc.type ?? 'bin';
    showAddForm.value = false;
};

const cancelEdit = () => {
    editingId.value = null;
    editForm.reset();
};

const submitEdit = (locId: number) => {
    editForm.patch(route('locations.storage-locations.update', [props.location.id, locId]), {
        preserveScroll: true,
        onSuccess: () => {
            editingId.value = null;
            editForm.reset();
        },
    });
};

const deleteLocation = (locId: number) => {
    if (confirm('Are you sure you want to delete this storage location?')) {
        router.delete(route('locations.storage-locations.destroy', [props.location.id, locId]), {
            preserveScroll: true,
        });
    }
};

const updateMode = () => {
    modeForm.patch(route('locations.storage-location-mode.update', props.location.id), {
        preserveScroll: true,
    });
};

// Handle drag end for root level locations
const onDragEnd = async () => {
    isSaving.value = true;
    const items = localStorageLocations.value.map((loc, index) => ({
        id: loc.id,
        sort_order: index,
    }));

    try {
        await axios.post(route('locations.storage-locations.reorder', props.location.id), { items });
    } catch (error) {
        console.error('Failed to save order:', error);
        // Reload page to reset order on error
        router.reload();
    } finally {
        isSaving.value = false;
    }
};

// Handle drag end for child locations
const onChildDragEnd = async (parentId: number) => {
    const parent = allLocations.value.find(l => l.id === parentId);
    if (!parent || !parent.children) return;

    isSaving.value = true;
    const items = parent.children.map((loc, index) => ({
        id: loc.id,
        sort_order: index,
    }));

    try {
        await axios.post(route('locations.storage-locations.reorder', props.location.id), { items });
    } catch (error) {
        console.error('Failed to save order:', error);
        router.reload();
    } finally {
        isSaving.value = false;
    }
};
</script>

<template>
    <Head :title="`Storage Locations - ${location.name}`" />

    <AuthenticatedLayout>
        <template #header>
            <div class="flex items-center justify-between">
                <div>
                    <h2 class="font-semibold text-xl text-gray-800 leading-tight">
                        Storage Locations
                    </h2>
                    <p class="text-sm text-gray-600 mt-1">
                        <Link :href="route('locations.show', location.id)" class="hover:underline">{{ location.name }}</Link>
                    </p>
                </div>
                <!-- Desktop button (hidden on mobile) -->
                <PrimaryButton @click="startAdd(null)" type="button" class="hidden md:block min-h-[44px]">
                    Add Root Location
                </PrimaryButton>
            </div>
        </template>

        <div class="py-12">
            <div class="max-w-7xl mx-auto sm:px-6 lg:px-8 space-y-6">
                <!-- Mobile Action Button (visible only on mobile) -->
                <div class="md:hidden px-4">
                    <PrimaryButton @click="startAdd(null)" type="button" class="w-full justify-center min-h-[44px]">
                        Add Root Location
                    </PrimaryButton>
                </div>

                <!-- Mode Selection -->
                <div class="bg-surface overflow-hidden shadow-sm sm:rounded-lg p-4 sm:p-6">
                    <h3 class="text-lg font-medium text-gray-900 mb-4">Storage Location Mode</h3>
                    <p class="text-sm text-gray-600 mb-4">
                        Choose how users can specify storage locations for items in this location.
                    </p>
                    <div class="flex flex-col sm:flex-row items-stretch sm:items-center gap-3">
                        <select
                            v-model="modeForm.storage_location_mode"
                            aria-label="Storage location mode"
                            class="border-gray-500 focus:border-brand-500 focus:ring-brand-500 rounded-md shadow-sm min-h-[44px] flex-1"
                        >
                            <option value="freeform">Freeform Text Only</option>
                            <option value="hierarchy">Hierarchical Selection Only</option>
                            <option value="both">Both (Freeform + Hierarchy)</option>
                        </select>
                        <PrimaryButton @click="updateMode" :disabled="modeForm.processing" type="button" class="w-full sm:w-auto justify-center min-h-[44px]">
                            Save Mode
                        </PrimaryButton>
                    </div>
                    <p class="text-xs text-gray-500 mt-3">
                        <strong>Freeform:</strong> Users type any text (e.g., "Shelf 3, Row B") |
                        <strong>Hierarchy:</strong> Users select from predefined locations below |
                        <strong>Both:</strong> Users can do either
                    </p>
                </div>

                <!-- Add Form -->
                <div v-if="showAddForm" class="bg-surface overflow-hidden shadow-sm sm:rounded-lg p-4 sm:p-6">
                    <h3 class="text-lg font-medium text-gray-900 mb-4">
                        Add New Storage Location
                        <span v-if="selectedParentId" class="text-sm font-normal text-gray-500">
                            (under {{ allLocations.find(l => l.id === selectedParentId)?.path }})
                        </span>
                    </h3>
                    <form @submit.prevent="submitAdd" class="space-y-4">
                        <div>
                            <InputLabel for="add-name" value="Name" />
                            <TextInput id="add-name" v-model="addForm.name" type="text" class="mt-1 block w-full max-w-md min-h-[44px]" required />
                            <InputError :message="addForm.errors.name" class="mt-2" />
                        </div>
                        <div>
                            <InputLabel for="add-parent" value="Parent Location (Optional)" />
                            <select
                                id="add-parent"
                                v-model="addForm.parent_id"
                                class="mt-1 block w-full max-w-md border-gray-500 focus:border-brand-500 focus:ring-brand-500 rounded-md shadow-sm min-h-[44px]"
                            >
                                <option :value="null">-- None (Root Level) --</option>
                                <option v-for="loc in allLocations" :key="loc.id" :value="loc.id">
                                    {{ loc.path }}
                                </option>
                            </select>
                            <InputError :message="addForm.errors.parent_id" class="mt-2" />
                        </div>
                        <label class="flex items-center gap-2 cursor-pointer">
                            <input type="checkbox" :checked="addForm.type === 'robot'" @change="addForm.type = addForm.type === 'robot' ? 'bin' : 'robot'" class="rounded border-gray-300 text-indigo-600 shadow-sm focus:ring-indigo-500" />
                            <span class="text-sm text-gray-700">🤖 This is a robot</span>
                        </label>
                        <div class="flex flex-col sm:flex-row gap-3">
                            <PrimaryButton type="submit" :disabled="addForm.processing" class="w-full sm:w-auto justify-center min-h-[44px]">Add</PrimaryButton>
                            <SecondaryButton @click="cancelAdd" class="w-full sm:w-auto justify-center min-h-[44px]">Cancel</SecondaryButton>
                        </div>
                    </form>
                </div>

                <!-- Storage Locations Tree -->
                <div class="bg-surface overflow-hidden shadow-sm sm:rounded-lg p-4 sm:p-6">
                    <div class="flex items-center justify-between mb-4">
                        <h3 class="text-lg font-medium text-gray-900">Storage Location Hierarchy</h3>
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
                        Drag and drop to reorder locations within the same level.
                    </p>

                    <div v-if="localStorageLocations.length === 0" class="text-gray-500 italic">
                        No storage locations defined yet. Click "Add Root Location" to create one.
                    </div>

                    <!-- Root Level Draggable -->
                    <draggable
                        v-else
                        v-model="localStorageLocations"
                        item-key="id"
                        handle=".drag-handle"
                        ghost-class="opacity-50"
                        @end="onDragEnd"
                        class="space-y-2"
                    >
                        <template #item="{ element: loc }">
                            <div>
                                <!-- Location Item -->
                                <div
                                    class="p-3 bg-gray-50 rounded-lg border border-transparent hover:border-gray-200"
                                >
                                    <div class="md:flex md:items-center md:justify-between">
                                        <div class="flex items-center flex-1">
                                            <span class="drag-handle cursor-grab mr-2 text-gray-500 hover:text-gray-600 min-h-[44px] min-w-[44px] flex items-center justify-center flex-shrink-0">
                                                <svg class="h-5 w-5" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M4 8h16M4 16h16" />
                                                </svg>
                                            </span>
                                            <div v-if="editingId !== loc.id" class="flex-1">
                                                <span v-if="loc.type === 'robot'" class="mr-1">🤖</span>
                                                <span class="font-medium">{{ loc.name }}</span>
                                            </div>
                                            <form v-else @submit.prevent="submitEdit(loc.id)" class="flex flex-col sm:flex-row sm:flex-wrap items-stretch sm:items-center gap-2 flex-1">
                                                <TextInput v-model="editForm.name" type="text" class="w-full sm:w-48 min-h-[44px]" required />
                                                <label class="flex items-center gap-1 text-sm text-gray-700">
                                                    <input type="checkbox" :checked="editForm.type === 'robot'" @change="editForm.type = editForm.type === 'robot' ? 'bin' : 'robot'" class="rounded border-gray-300 text-indigo-600 shadow-sm focus:ring-indigo-500" />
                                                    🤖 Robot
                                                </label>
                                                <PrimaryButton type="submit" :disabled="editForm.processing" class="w-full sm:w-auto justify-center min-h-[44px]">Save</PrimaryButton>
                                                <SecondaryButton @click="cancelEdit" class="w-full sm:w-auto justify-center min-h-[44px]">Cancel</SecondaryButton>
                                                <InputError :message="editForm.errors.type" class="basis-full" />
                                            </form>
                                        </div>
                                        <!-- Desktop buttons (hidden on mobile) -->
                                        <div v-if="editingId !== loc.id" class="hidden md:flex items-center gap-2">
                                            <button
                                                @click="startAdd(loc.id)"
                                                class="text-sm text-link hover:text-brand-800"
                                                title="Add child location"
                                            >
                                                + Add Child
                                            </button>
                                            <button
                                                @click="startEdit(loc)"
                                                class="text-sm text-gray-600 hover:text-gray-800"
                                            >
                                                Edit
                                            </button>
                                            <button
                                                @click="deleteLocation(loc.id)"
                                                class="text-sm text-red-fg hover:text-red-800"
                                            >
                                                Delete
                                            </button>
                                        </div>
                                    </div>
                                    <!-- Mobile buttons (visible only on mobile) -->
                                    <div v-if="editingId !== loc.id" class="md:hidden mt-3 grid grid-cols-3 gap-2">
                                        <button
                                            @click="startAdd(loc.id)"
                                            class="text-sm text-link hover:text-brand-800 border border-brand-600 rounded-md px-3 py-2 min-h-[44px] flex items-center justify-center"
                                            title="Add child location"
                                        >
                                            + Add Child
                                        </button>
                                        <button
                                            @click="startEdit(loc)"
                                            class="text-sm text-gray-600 hover:text-gray-800 border border-gray-600 rounded-md px-3 py-2 min-h-[44px] flex items-center justify-center"
                                        >
                                            Edit
                                        </button>
                                        <button
                                            @click="deleteLocation(loc.id)"
                                            class="text-sm text-red-fg hover:text-red-800 border border-red-600 rounded-md px-3 py-2 min-h-[44px] flex items-center justify-center"
                                        >
                                            Delete
                                        </button>
                                    </div>
                                </div>

                                <!-- Children (nested draggable) -->
                                <div v-if="loc.children && loc.children.length > 0" class="ml-4 sm:ml-6 mt-2">
                                    <draggable
                                        v-model="loc.children"
                                        item-key="id"
                                        handle=".drag-handle"
                                        ghost-class="opacity-50"
                                        @end="onChildDragEnd(loc.id)"
                                        class="space-y-2"
                                    >
                                        <template #item="{ element: child }">
                                            <div>
                                                <div
                                                    class="p-3 bg-gray-100 rounded-lg border border-transparent hover:border-gray-200"
                                                >
                                                    <div class="md:flex md:items-center md:justify-between">
                                                        <div class="flex items-center flex-1">
                                                            <span class="drag-handle cursor-grab mr-2 text-gray-500 hover:text-gray-600 min-h-[44px] min-w-[44px] flex items-center justify-center flex-shrink-0">
                                                                <svg class="h-5 w-5" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                                                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M4 8h16M4 16h16" />
                                                                </svg>
                                                            </span>
                                                            <div v-if="editingId !== child.id" class="flex-1">
                                                                <span v-if="child.type === 'robot'" class="mr-1">🤖</span>
                                                                <span class="font-medium">{{ child.name }}</span>
                                                                <span class="text-sm text-gray-500 ml-2 hidden sm:inline">({{ child.path }})</span>
                                                            </div>
                                                            <form v-else @submit.prevent="submitEdit(child.id)" class="flex flex-col sm:flex-row sm:flex-wrap items-stretch sm:items-center gap-2 flex-1">
                                                                <TextInput v-model="editForm.name" type="text" class="w-full sm:w-48 min-h-[44px]" required />
                                                                <label class="flex items-center gap-1 text-sm text-gray-700">
                                                                    <input type="checkbox" :checked="editForm.type === 'robot'" @change="editForm.type = editForm.type === 'robot' ? 'bin' : 'robot'" class="rounded border-gray-300 text-indigo-600 shadow-sm focus:ring-indigo-500" />
                                                                    🤖 Robot
                                                                </label>
                                                                <PrimaryButton type="submit" :disabled="editForm.processing" class="w-full sm:w-auto justify-center min-h-[44px]">Save</PrimaryButton>
                                                                <SecondaryButton @click="cancelEdit" class="w-full sm:w-auto justify-center min-h-[44px]">Cancel</SecondaryButton>
                                                                <InputError :message="editForm.errors.type" class="basis-full" />
                                                            </form>
                                                        </div>
                                                        <!-- Desktop buttons (hidden on mobile) -->
                                                        <div v-if="editingId !== child.id" class="hidden md:flex items-center gap-2">
                                                            <button
                                                                @click="startAdd(child.id)"
                                                                class="text-sm text-link hover:text-brand-800"
                                                                title="Add child location"
                                                            >
                                                                + Add Child
                                                            </button>
                                                            <button
                                                                @click="startEdit(child)"
                                                                class="text-sm text-gray-600 hover:text-gray-800"
                                                            >
                                                                Edit
                                                            </button>
                                                            <button
                                                                @click="deleteLocation(child.id)"
                                                                class="text-sm text-red-fg hover:text-red-800"
                                                            >
                                                                Delete
                                                            </button>
                                                        </div>
                                                    </div>
                                                    <!-- Mobile buttons (visible only on mobile) -->
                                                    <div v-if="editingId !== child.id" class="md:hidden mt-3 grid grid-cols-3 gap-2">
                                                        <button
                                                            @click="startAdd(child.id)"
                                                            class="text-sm text-link hover:text-brand-800 border border-brand-600 rounded-md px-3 py-2 min-h-[44px] flex items-center justify-center"
                                                            title="Add child location"
                                                        >
                                                            + Add Child
                                                        </button>
                                                        <button
                                                            @click="startEdit(child)"
                                                            class="text-sm text-gray-600 hover:text-gray-800 border border-gray-600 rounded-md px-3 py-2 min-h-[44px] flex items-center justify-center"
                                                        >
                                                            Edit
                                                        </button>
                                                        <button
                                                            @click="deleteLocation(child.id)"
                                                            class="text-sm text-red-fg hover:text-red-800 border border-red-600 rounded-md px-3 py-2 min-h-[44px] flex items-center justify-center"
                                                        >
                                                            Delete
                                                        </button>
                                                    </div>
                                                </div>

                                                <!-- Grandchildren (3rd level) -->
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
                                                            <div
                                                                class="p-3 bg-gray-50 rounded-lg border border-transparent hover:border-gray-200"
                                                            >
                                                                <div class="md:flex md:items-center md:justify-between">
                                                                    <div class="flex items-center flex-1">
                                                                        <span class="drag-handle cursor-grab mr-2 text-gray-500 hover:text-gray-600 min-h-[44px] min-w-[44px] flex items-center justify-center flex-shrink-0">
                                                                            <svg class="h-5 w-5" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                                                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M4 8h16M4 16h16" />
                                                                            </svg>
                                                                        </span>
                                                                        <div v-if="editingId !== grandchild.id" class="flex-1">
                                                                            <span v-if="grandchild.type === 'robot'" class="mr-1">🤖</span>
                                                                            <span class="font-medium">{{ grandchild.name }}</span>
                                                                            <span class="text-sm text-gray-500 ml-2 hidden sm:inline">({{ grandchild.path }})</span>
                                                                        </div>
                                                                        <form v-else @submit.prevent="submitEdit(grandchild.id)" class="flex flex-col sm:flex-row sm:flex-wrap items-stretch sm:items-center gap-2 flex-1">
                                                                            <TextInput v-model="editForm.name" type="text" class="w-full sm:w-48 min-h-[44px]" required />
                                                                            <label class="flex items-center gap-1 text-sm text-gray-700">
                                                                                <input type="checkbox" :checked="editForm.type === 'robot'" @change="editForm.type = editForm.type === 'robot' ? 'bin' : 'robot'" class="rounded border-gray-300 text-indigo-600 shadow-sm focus:ring-indigo-500" />
                                                                                🤖 Robot
                                                                            </label>
                                                                            <PrimaryButton type="submit" :disabled="editForm.processing" class="w-full sm:w-auto justify-center min-h-[44px]">Save</PrimaryButton>
                                                                            <SecondaryButton @click="cancelEdit" class="w-full sm:w-auto justify-center min-h-[44px]">Cancel</SecondaryButton>
                                                                            <InputError :message="editForm.errors.type" class="basis-full" />
                                                                        </form>
                                                                    </div>
                                                                    <!-- Desktop buttons (hidden on mobile) -->
                                                                    <div v-if="editingId !== grandchild.id" class="hidden md:flex items-center gap-2">
                                                                        <button
                                                                            @click="startEdit(grandchild)"
                                                                            class="text-sm text-gray-600 hover:text-gray-800"
                                                                        >
                                                                            Edit
                                                                        </button>
                                                                        <button
                                                                            @click="deleteLocation(grandchild.id)"
                                                                            class="text-sm text-red-fg hover:text-red-800"
                                                                        >
                                                                            Delete
                                                                        </button>
                                                                    </div>
                                                                </div>
                                                                <!-- Mobile buttons (visible only on mobile) -->
                                                                <div v-if="editingId !== grandchild.id" class="md:hidden mt-3 grid grid-cols-2 gap-2">
                                                                    <button
                                                                        @click="startEdit(grandchild)"
                                                                        class="text-sm text-gray-600 hover:text-gray-800 border border-gray-600 rounded-md px-3 py-2 min-h-[44px] flex items-center justify-center"
                                                                    >
                                                                        Edit
                                                                    </button>
                                                                    <button
                                                                        @click="deleteLocation(grandchild.id)"
                                                                        class="text-sm text-red-fg hover:text-red-800 border border-red-600 rounded-md px-3 py-2 min-h-[44px] flex items-center justify-center"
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
    </AuthenticatedLayout>
</template>

