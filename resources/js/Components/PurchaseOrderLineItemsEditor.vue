<script setup lang="ts">
import SecondaryButton from '@/Components/SecondaryButton.vue';
import InputLabel from '@/Components/InputLabel.vue';
import TextInput from '@/Components/TextInput.vue';
import InputError from '@/Components/InputError.vue';
import DangerButton from '@/Components/DangerButton.vue';
import ItemAutocomplete, { type ItemSuggestion } from '@/Components/ItemAutocomplete.vue';

type LineItem = {
    id?: number;
    item_id: number | null;
    item_name: string;
    quantity_ordered: number;
    quantity_received?: number;
    /** Units per vendor pack, saved on the line; above 1 the quantity is entered in packs. */
    pack_size?: number;
    packs_ordered?: number | string;
    unit_cost: string | number;
    notes: string;
};

type PoFormWithItems = {
    items: LineItem[];
    errors: Record<string, unknown>;
};

const props = defineProps<{
    mode: 'create' | 'edit';
    /** Required when mode is create (ItemAutocomplete). */
    locationId?: number;
    form: PoFormWithItems;
    onAddItem: () => void;
    onRemoveItem: (index: number) => void;
    onItemSelect?: (index: number, item: ItemSuggestion | null) => void;
}>();

function itemError(index: number, field: string): string | undefined {
    const key = `items.${index}.${field}`;
    const v = (props.form.errors as Record<string, unknown>)[key];
    return typeof v === 'string' ? v : undefined;
}

function itemsError(): string | undefined {
    const v = props.form.errors.items;
    return typeof v === 'string' ? v : undefined;
}

function canRemoveCreate(): boolean {
    return props.form.items.length > 1;
}

function canRemoveEdit(item: LineItem): boolean {
    return (item.quantity_received ?? 0) === 0 && props.form.items.length > 1;
}

function isPacked(item: LineItem): boolean {
    return (item.pack_size ?? 1) > 1;
}

/** Packs entered for a line sold in packs; the quantity ordered follows in units. */
function setPacks(item: LineItem, value: string | number): void {
    item.packs_ordered = value;
    const packs = Math.max(0, Math.floor(Number(value) || 0));
    item.quantity_ordered = packs * (item.pack_size ?? 1);
}

/** Fewest packs an edited line can go down to: enough to cover what's already received. */
function minPacks(item: LineItem): number {
    if (props.mode !== 'edit') {
        return 1;
    }
    return Math.max(1, Math.ceil((item.quantity_received ?? 0) / (item.pack_size ?? 1)));
}

function itemNameDisabled(item: LineItem): boolean {
    if (props.mode === 'create') {
        return item.item_id !== null;
    }
    return (item.quantity_received ?? 0) > 0 || item.item_id !== null;
}
</script>

<template>
    <div>
        <div class="flex justify-between items-center mb-4">
            <InputLabel value="Order Items *" />
            <SecondaryButton type="button" @click="onAddItem" class="min-h-[44px]">Add Item</SecondaryButton>
        </div>

        <!-- Desktop -->
        <div class="hidden md:block overflow-x-auto" :class="{ 'overflow-y-visible': mode === 'create' }">
            <table class="min-w-full divide-y divide-gray-200">
                <thead class="bg-gray-50">
                    <tr>
                        <th
                            class="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase"
                            :style="mode === 'create' ? { width: '35%' } : undefined"
                        >
                            Item Name *
                        </th>
                        <th
                            class="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase"
                            :style="mode === 'create' ? { width: '12%' } : undefined"
                        >
                            Quantity *
                        </th>
                        <th
                            v-if="mode === 'edit'"
                            class="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase"
                        >
                            Received
                        </th>
                        <th
                            class="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase"
                            :style="mode === 'create' ? { width: '12%' } : undefined"
                        >
                            Unit Cost
                        </th>
                        <th
                            class="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase"
                            :style="mode === 'create' ? { width: '30%' } : undefined"
                        >
                            Notes
                        </th>
                        <th
                            class="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase"
                            :style="mode === 'create' ? { width: '11%' } : undefined"
                        >
                            Actions
                        </th>
                    </tr>
                </thead>
                <tbody class="bg-surface divide-y divide-gray-200">
                    <tr v-for="(item, index) in form.items" :key="index">
                        <td class="px-6 py-4">
                            <ItemAutocomplete
                                v-if="mode === 'create' && locationId != null"
                                v-model="item.item_name"
                                :location-id="locationId"
                                :disabled="itemNameDisabled(item)"
                                placeholder="Type to search or enter item name..."
                                @select="selected => onItemSelect?.(index, selected)"
                                class="w-full"
                            />
                            <TextInput
                                v-else
                                v-model="item.item_name"
                                :aria-label="`Item name, row ${index + 1}`"
                                type="text"
                                class="w-full min-h-[44px]"
                                :disabled="itemNameDisabled(item)"
                                required
                            />
                            <InputError :message="itemError(index, 'item_name')" class="mt-1" />
                        </td>
                        <td class="px-6 py-4">
                            <template v-if="isPacked(item)">
                                <TextInput
                                    :model-value="item.packs_ordered ?? null"
                                    @update:model-value="(value: string | number | null) => setPacks(item, value ?? 0)"
                                    :aria-label="`Packs, row ${index + 1}`"
                                    type="number"
                                    :min="minPacks(item)"
                                    class="w-24 min-h-[44px]"
                                    required
                                />
                                <p class="mt-1 text-xs text-gray-500">
                                    packs of {{ item.pack_size }} = {{ item.quantity_ordered }} units
                                </p>
                            </template>
                            <TextInput
                                v-else
                                v-model="item.quantity_ordered"
                                :aria-label="`Quantity, row ${index + 1}`"
                                type="number"
                                :min="mode === 'edit' ? (item.quantity_received ?? 0) : 1"
                                class="w-24 min-h-[44px]"
                                required
                            />
                            <InputError :message="itemError(index, 'quantity_ordered')" class="mt-1" />
                        </td>
                        <td v-if="mode === 'edit'" class="px-6 py-4">
                            <span class="text-sm text-gray-600">{{ item.quantity_received }}</span>
                        </td>
                        <td class="px-6 py-4">
                            <TextInput
                                v-model="item.unit_cost"
                                :aria-label="`Unit cost, row ${index + 1}`"
                                type="number"
                                step="0.0001"
                                min="0"
                                class="w-24 min-h-[44px]"
                            />
                            <InputError :message="itemError(index, 'unit_cost')" class="mt-1" />
                        </td>
                        <td class="px-6 py-4">
                            <TextInput v-model="item.notes" :aria-label="`Notes, row ${index + 1}`" type="text" class="w-full min-h-[44px]" />
                        </td>
                        <td class="px-6 py-4">
                            <template v-if="mode === 'create'">
                                <DangerButton
                                    v-if="canRemoveCreate()"
                                    type="button"
                                    @click="onRemoveItem(index)"
                                    class="text-sm min-h-[44px]"
                                >
                                    Remove
                                </DangerButton>
                            </template>
                            <template v-else>
                                <DangerButton
                                    v-if="canRemoveEdit(item)"
                                    type="button"
                                    @click="onRemoveItem(index)"
                                    class="text-sm min-h-[44px]"
                                >
                                    Remove
                                </DangerButton>
                                <span v-else-if="(item.quantity_received ?? 0) > 0" class="text-xs text-gray-500">
                                    Cannot remove (received)
                                </span>
                            </template>
                        </td>
                    </tr>
                </tbody>
            </table>
        </div>

        <!-- Mobile -->
        <div class="md:hidden space-y-4">
            <div
                v-for="(item, index) in form.items"
                :key="index"
                class="bg-gray-50 border border-gray-200 rounded-lg p-4"
            >
                <div class="space-y-4">
                    <div>
                        <InputLabel :for="`item_name_${index}`" value="Item Name *" />
                        <ItemAutocomplete
                            v-if="mode === 'create' && locationId != null"
                            :id="`item_name_${index}`"
                            v-model="item.item_name"
                            :location-id="locationId"
                            :disabled="itemNameDisabled(item)"
                            placeholder="Type to search or enter item name..."
                            @select="selected => onItemSelect?.(index, selected)"
                            class="w-full mt-1"
                        />
                        <TextInput
                            v-else
                            :id="`item_name_${index}`"
                            v-model="item.item_name"
                            type="text"
                            class="w-full mt-1 min-h-[44px]"
                            :disabled="itemNameDisabled(item)"
                            required
                        />
                        <InputError :message="itemError(index, 'item_name')" class="mt-1" />
                    </div>

                    <div v-if="mode === 'create'" class="grid grid-cols-2 gap-4">
                        <div>
                            <InputLabel :for="`quantity_${index}`" value="Quantity *" />
                            <template v-if="isPacked(item)">
                                <TextInput
                                    :id="`quantity_${index}`"
                                    :model-value="item.packs_ordered ?? null"
                                    @update:model-value="(value: string | number | null) => setPacks(item, value ?? 0)"
                                    :aria-label="`Packs, row ${index + 1}`"
                                    type="number"
                                    :min="minPacks(item)"
                                    class="w-full mt-1 min-h-[44px]"
                                    required
                                />
                                <p class="mt-1 text-xs text-gray-500">
                                    packs of {{ item.pack_size }} = {{ item.quantity_ordered }} units
                                </p>
                            </template>
                            <TextInput
                                v-else
                                :id="`quantity_${index}`"
                                v-model="item.quantity_ordered"
                                type="number"
                                min="1"
                                class="w-full mt-1 min-h-[44px]"
                                required
                            />
                            <InputError :message="itemError(index, 'quantity_ordered')" class="mt-1" />
                        </div>
                        <div>
                            <InputLabel :for="`unit_cost_${index}`" value="Unit Cost" />
                            <TextInput
                                :id="`unit_cost_${index}`"
                                v-model="item.unit_cost"
                                type="number"
                                step="0.0001"
                                min="0"
                                class="w-full mt-1 min-h-[44px]"
                            />
                            <InputError :message="itemError(index, 'unit_cost')" class="mt-1" />
                        </div>
                    </div>

                    <div v-else class="grid grid-cols-3 gap-3">
                        <div>
                            <InputLabel :for="`quantity_${index}`" value="Quantity *" />
                            <template v-if="isPacked(item)">
                                <TextInput
                                    :id="`quantity_${index}`"
                                    :model-value="item.packs_ordered ?? null"
                                    @update:model-value="(value: string | number | null) => setPacks(item, value ?? 0)"
                                    :aria-label="`Packs, row ${index + 1}`"
                                    type="number"
                                    :min="minPacks(item)"
                                    class="w-full mt-1 min-h-[44px]"
                                    required
                                />
                                <p class="mt-1 text-xs text-gray-500">
                                    packs of {{ item.pack_size }} = {{ item.quantity_ordered }} units
                                </p>
                            </template>
                            <TextInput
                                v-else
                                :id="`quantity_${index}`"
                                v-model="item.quantity_ordered"
                                type="number"
                                :min="item.quantity_received ?? 0"
                                class="w-full mt-1 min-h-[44px]"
                                required
                            />
                            <InputError :message="itemError(index, 'quantity_ordered')" class="mt-1" />
                        </div>
                        <div>
                            <InputLabel value="Received" />
                            <div class="mt-1 min-h-[44px] flex items-center">
                                <span class="text-sm text-gray-600">{{ item.quantity_received }}</span>
                            </div>
                        </div>
                        <div>
                            <InputLabel :for="`unit_cost_${index}`" value="Unit Cost" />
                            <TextInput
                                :id="`unit_cost_${index}`"
                                v-model="item.unit_cost"
                                type="number"
                                step="0.0001"
                                min="0"
                                class="w-full mt-1 min-h-[44px]"
                            />
                            <InputError :message="itemError(index, 'unit_cost')" class="mt-1" />
                        </div>
                    </div>

                    <div>
                        <InputLabel :for="`notes_${index}`" value="Notes" />
                        <TextInput
                            :id="`notes_${index}`"
                            v-model="item.notes"
                            type="text"
                            class="w-full mt-1 min-h-[44px]"
                        />
                    </div>

                    <template v-if="mode === 'create'">
                        <DangerButton
                            v-if="canRemoveCreate()"
                            type="button"
                            @click="onRemoveItem(index)"
                            class="w-full justify-center min-h-[44px]"
                        >
                            Remove Item
                        </DangerButton>
                    </template>
                    <template v-else>
                        <DangerButton
                            v-if="canRemoveEdit(item)"
                            type="button"
                            @click="onRemoveItem(index)"
                            class="w-full justify-center min-h-[44px]"
                        >
                            Remove Item
                        </DangerButton>
                        <div
                            v-else-if="(item.quantity_received ?? 0) > 0"
                            class="text-xs text-gray-500 text-center p-2 bg-gray-100 rounded"
                        >
                            Cannot remove (items have been received)
                        </div>
                    </template>
                </div>
            </div>
        </div>

        <InputError :message="itemsError()" class="mt-2" />
    </div>
</template>
