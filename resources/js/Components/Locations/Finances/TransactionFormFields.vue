<script setup lang="ts">
import { computed, ref, watch } from 'vue';
import InputError from '@/Components/InputError.vue';
import InputLabel from '@/Components/InputLabel.vue';
import TextInput from '@/Components/TextInput.vue';
import { budgetLineTotal } from '@/Utils/budgetUtils';
import { formatCurrency } from '@/Utils/currencyUtils';
import { formatDate } from '@/Utils/dateUtils';
import { localDate, type TransactionFields } from '@/Utils/financeTransactionUtils';

const props = defineProps<{
    /** Keeps ids apart when the add form and an edit form are both open. */
    idPrefix: string;
    categories: { id: number; name: string }[];
    accounts: { id: number; name: string; type: 'refinery' | 'manual' }[];
    season: { start: string; end: string };
    errors: Partial<Record<keyof TransactionFields, string>>;
    /** Trust balance changes a move out of the REFINERY account can be linked to. */
    refineryDebits?: { id: number; amount: number; date: string; description: string }[];
    canRequestRefineryMove?: boolean;
    /** An edit can't become a move out of the REFINERY account. */
    editing?: boolean;
}>();

const fields = defineModel<TransactionFields>({ required: true });

const isMove = computed(() => fields.value.type === 'move');
const ownAccounts = computed(() => props.accounts.filter((account) => account.type === 'manual'));
const fromAccounts = computed(() => (isMove.value && !props.editing ? props.accounts : ownAccounts.value));
const toAccounts = computed(() => ownAccounts.value.filter((account) => account.id !== fields.value.finance_account_id));
const fromRefinery = computed(() => isMove.value && props.accounts.find((account) => account.id === fields.value.finance_account_id)?.type === 'refinery');
const linked = computed(() => props.refineryDebits?.find((debit) => debit.id === fields.value.trust_transaction_id));
const total = computed(() => budgetLineTotal(fields.value.quantity, fields.value.unit_cost));
const latest = computed(() => [localDate(), props.season.end].sort()[0]);

// Drop choices the form no longer offers, so they aren't sent unseen.
watch([fromAccounts, toAccounts, fromRefinery], () => {
    if (!fromAccounts.value.some((account) => account.id === fields.value.finance_account_id)) fields.value.finance_account_id = null;
    if (!toAccounts.value.some((account) => account.id === fields.value.to_account_id)) fields.value.to_account_id = null;
    if (!fromRefinery.value) fields.value.trust_transaction_id = null;
});
watch(isMove, (move) => {
    if (move) fields.value.quantity = 1;
});
// The amount and date of a linked move are those of the balance change.
watch(linked, (debit) => {
    if (!debit) return;
    fields.value.unit_cost = debit.amount.toFixed(2);
    fields.value.occurred_on = debit.date;
});

const selectClass = 'mt-1 w-full min-h-[42px] rounded-md border-gray-500 shadow-sm focus:border-brand-500 focus:ring-brand-500';
const id = (name: string) => `${props.idPrefix}-${name}`;

const description = ref<InstanceType<typeof TextInput> | null>(null);
defineExpose({ focus: () => description.value?.focus() });
</script>

<template>
    <div class="grid grid-cols-2 gap-3 sm:grid-cols-6">
        <div class="col-span-2">
            <InputLabel :for="id('type')" value="Type" />
            <select :id="id('type')" v-model="fields.type" :class="selectClass">
                <option value="expense">Expense</option>
                <option value="income">Income</option>
                <option value="move">Move between accounts</option>
            </select>
            <InputError :message="errors.type" class="mt-1" />
        </div>
        <div class="col-span-2 sm:col-span-4">
            <InputLabel :for="id('description')" value="Description" />
            <TextInput :id="id('description')" ref="description" v-model="fields.description" maxlength="255" required class="mt-1 w-full" />
            <InputError :message="errors.description" class="mt-1" />
        </div>

        <div class="col-span-2">
            <InputLabel :for="id('account')" :value="isMove ? 'From account' : 'Account'" />
            <select :id="id('account')" v-model="fields.finance_account_id" required :class="selectClass">
                <option :value="null" disabled>Choose an account</option>
                <option v-for="account in fromAccounts" :key="account.id" :value="account.id">{{ account.name }}</option>
            </select>
            <InputError :message="errors.finance_account_id" class="mt-1" />
        </div>
        <div v-if="isMove" class="col-span-2">
            <InputLabel :for="id('to-account')" value="To account" />
            <select :id="id('to-account')" v-model="fields.to_account_id" required :class="selectClass">
                <option :value="null" disabled>Choose an account</option>
                <option v-for="account in toAccounts" :key="account.id" :value="account.id">{{ account.name }}</option>
            </select>
            <InputError :message="errors.to_account_id" class="mt-1" />
        </div>
        <div v-else class="col-span-2">
            <InputLabel :for="id('category')" value="Category" />
            <select :id="id('category')" v-model="fields.finance_category_id" required :class="selectClass">
                <option :value="null" disabled>Choose a category</option>
                <option v-for="category in categories" :key="category.id" :value="category.id">{{ category.name }}</option>
            </select>
            <InputError :message="errors.finance_category_id" class="mt-1" />
        </div>
        <div class="col-span-2">
            <InputLabel :for="id('date')" value="Date" />
            <TextInput :id="id('date')" v-model="fields.occurred_on" type="date" required :min="season.start" :max="latest" :disabled="!!linked" class="mt-1 w-full disabled:bg-gray-100" />
            <InputError :message="errors.occurred_on" class="mt-1" />
        </div>

        <div v-if="fromRefinery" class="col-span-2 sm:col-span-6">
            <InputLabel :for="id('trust')" value="Has your trust balance already been lowered for this?" />
            <select :id="id('trust')" v-model="fields.trust_transaction_id" :class="selectClass">
                <option :value="null">No, ask The REFINERY to approve this move</option>
                <option v-for="debit in refineryDebits" :key="debit.id" :value="debit.id">
                    Yes: {{ formatCurrency(debit.amount) }} on {{ formatDate(`${debit.date}T00:00:00`) }}, {{ debit.description }}
                </option>
            </select>
            <p class="mt-1 text-sm" :class="!linked && !canRequestRefineryMove ? 'text-red-600' : 'text-gray-500'">
                <template v-if="linked">The trust balance stays as it is. Only the other account changes.</template>
                <template v-else-if="canRequestRefineryMove">Both balances change once The REFINERY approves.</template>
                <template v-else>Only a team admin can ask The REFINERY to approve a move.</template>
            </p>
            <InputError :message="errors.trust_transaction_id" class="mt-1" />
        </div>

        <div v-if="!isMove">
            <InputLabel :for="id('quantity')" value="Quantity" />
            <TextInput :id="id('quantity')" v-model="fields.quantity" type="number" min="1" max="100000" step="1" required class="mt-1 w-full" />
            <InputError :message="errors.quantity" class="mt-1" />
        </div>
        <div :class="isMove ? 'col-span-2' : 'sm:col-span-2'">
            <InputLabel :for="id('unit-cost')" :value="isMove ? 'Amount ($)' : fields.type === 'income' ? 'Amount each ($)' : 'Unit cost ($)'" />
            <TextInput
                :id="id('unit-cost')"
                v-model="fields.unit_cost"
                type="number"
                :min="isMove ? 0.01 : 0"
                max="9999999.99"
                :step="isMove ? 0.01 : 0.0001"
                required
                placeholder="0.00"
                :disabled="!!linked"
                class="mt-1 w-full disabled:bg-gray-100"
            />
            <InputError :message="errors.unit_cost" class="mt-1" />
        </div>
        <div v-if="fields.type === 'expense'" class="col-span-2 sm:col-span-3">
            <InputLabel :for="id('kind')" value="Durable or consumable" />
            <select :id="id('kind')" v-model="fields.consumable" :class="selectClass">
                <option :value="true">Consumable or service</option>
                <option :value="false">Durable (reusable)</option>
            </select>
            <InputError :message="errors.consumable" class="mt-1" />
        </div>
    </div>

    <p v-if="!isMove" class="mt-3 text-sm text-gray-600">
        Total: <span class="font-medium tabular-nums text-gray-900" :data-testid="`${idPrefix}-total`">{{ formatCurrency(total, '—') }}</span>
    </p>
</template>
