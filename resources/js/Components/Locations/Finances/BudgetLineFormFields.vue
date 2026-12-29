<script setup lang="ts">
import { computed, ref } from 'vue';
import InputError from '@/Components/InputError.vue';
import InputLabel from '@/Components/InputLabel.vue';
import TextInput from '@/Components/TextInput.vue';
import { budgetLineTotal, type BudgetLineFields } from '@/Utils/budgetUtils';
import { formatCurrency } from '@/Utils/currencyUtils';

const props = defineProps<{
    /** Keeps ids apart when the add form and an edit form are both open. */
    idPrefix: string;
    categories: { id: number; name: string }[];
    accounts: { id: number; name: string }[];
    season: { start: string; end: string };
    errors: Partial<Record<keyof BudgetLineFields, string>>;
}>();

const fields = defineModel<BudgetLineFields>({ required: true });

const total = computed(() => budgetLineTotal(fields.value.quantity, fields.value.unit_cost));
const selectClass = 'mt-1 w-full min-h-[42px] rounded-md border-gray-500 shadow-sm focus:border-brand-500 focus:ring-brand-500';
const id = (name: string) => `${props.idPrefix}-${name}`;

const description = ref<InstanceType<typeof TextInput> | null>(null);
defineExpose({ focus: () => description.value?.focus() });
</script>

<template>
    <div class="grid grid-cols-2 gap-3 sm:grid-cols-6">
        <div class="col-span-2 sm:col-span-4">
            <InputLabel :for="id('description')" value="Description" />
            <TextInput :id="id('description')" ref="description" v-model="fields.description" maxlength="255" required class="mt-1 w-full" />
            <InputError :message="errors.description" class="mt-1" />
        </div>
        <div class="col-span-2">
            <InputLabel :for="id('type')" value="Type" />
            <select :id="id('type')" v-model="fields.type" :class="selectClass">
                <option value="expense">Expense</option>
                <option value="income">Income</option>
            </select>
            <InputError :message="errors.type" class="mt-1" />
        </div>

        <div class="sm:col-span-1">
            <InputLabel :for="id('quantity')" value="Quantity" />
            <TextInput :id="id('quantity')" v-model="fields.quantity" type="number" min="1" max="100000" step="1" required class="mt-1 w-full" />
            <InputError :message="errors.quantity" class="mt-1" />
        </div>
        <div class="sm:col-span-2">
            <InputLabel :for="id('unit-cost')" :value="fields.type === 'income' ? 'Amount each ($)' : 'Unit cost ($)'" />
            <TextInput :id="id('unit-cost')" v-model="fields.unit_cost" type="number" min="0" max="9999999.9999" step="0.0001" required placeholder="0.00" class="mt-1 w-full" />
            <InputError :message="errors.unit_cost" class="mt-1" />
        </div>
        <div class="col-span-2 sm:col-span-3">
            <InputLabel :for="id('category')" value="Category" />
            <select :id="id('category')" v-model="fields.finance_category_id" required :class="selectClass">
                <option :value="null" disabled>Choose a category</option>
                <option v-for="category in categories" :key="category.id" :value="category.id">{{ category.name }}</option>
            </select>
            <InputError :message="errors.finance_category_id" class="mt-1" />
        </div>

        <div class="col-span-2">
            <InputLabel :for="id('account')" value="Account (optional)" />
            <select :id="id('account')" v-model="fields.finance_account_id" :class="selectClass">
                <option :value="null">Not decided</option>
                <option v-for="account in accounts" :key="account.id" :value="account.id">{{ account.name }}</option>
            </select>
            <InputError :message="errors.finance_account_id" class="mt-1" />
        </div>
        <div class="col-span-2">
            <InputLabel :for="id('date')" value="Expected date (optional)" />
            <TextInput
                :id="id('date')"
                :model-value="fields.expected_on ?? ''"
                type="date"
                :min="season.start"
                :max="season.end"
                class="mt-1 w-full"
                @update:model-value="fields.expected_on = ($event as string) || null"
            />
            <InputError :message="errors.expected_on" class="mt-1" />
        </div>
        <div v-if="fields.type === 'expense'" class="col-span-2">
            <InputLabel :for="id('kind')" value="Durable or consumable" />
            <select :id="id('kind')" v-model="fields.consumable" :class="selectClass">
                <option :value="true">Consumable or service</option>
                <option :value="false">Durable (reusable)</option>
            </select>
            <InputError :message="errors.consumable" class="mt-1" />
        </div>
    </div>

    <p class="mt-3 text-sm text-gray-600">
        Line total: <span class="font-medium tabular-nums text-gray-900" :data-testid="`${idPrefix}-total`">{{ formatCurrency(total, '—') }}</span>
    </p>
</template>
