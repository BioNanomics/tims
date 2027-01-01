<script setup lang="ts">
import { computed, nextTick, reactive, ref } from 'vue';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import { Head, Link, router, useForm } from '@inertiajs/vue3';
import BackButton from '@/Components/BackButton.vue';
import FinanceTabNav from '@/Components/Locations/Finances/FinanceTabNav.vue';
import InputError from '@/Components/InputError.vue';
import InputLabel from '@/Components/InputLabel.vue';
import PrimaryButton from '@/Components/PrimaryButton.vue';
import SecondaryButton from '@/Components/SecondaryButton.vue';
import TransactionFormFields from '@/Components/Locations/Finances/TransactionFormFields.vue';
import { formatCurrency, formatUnitPrice } from '@/Utils/currencyUtils';
import { formatDate } from '@/Utils/dateUtils';
import {
    emptyTransaction,
    nextTransaction,
    signedAmount,
    transactionFields,
    type FinanceTransaction,
    type TransactionFields,
} from '@/Utils/financeTransactionUtils';

const props = defineProps<{
    location: { id: number; name: string };
    season: { start_year: number; label: string; start: string; end: string };
    accounts: { id: number; name: string; type: 'refinery' | 'manual'; balance: number }[];
    categories: { id: number; name: string }[];
    transactions: {
        data: FinanceTransaction[];
        total: number;
        current_page: number;
        last_page: number;
        prev_page_url: string | null;
        next_page_url: string | null;
    };
    filters: { account: number | null; category: number | null; source: 'manual' | 'automatic' | null };
    refineryDebits: { id: number; amount: number; date: string; description: string }[];
    can: { manageFinances: boolean; requestRefineryMove: boolean };
}>();

type FieldErrors = Partial<Record<keyof TransactionFields, string>>;

// A plain date is read as UTC, which shows the day before in the US.
const day = (iso: string) => formatDate(`${iso}T00:00:00`);
const nameOf = (list: { id: number; name: string }[], id: number | null) => list.find((entry) => entry.id === id)?.name;

const hasOwnAccount = computed(() => props.accounts.some((account) => account.type === 'manual'));

const details = (transaction: FinanceTransaction) => {
    const from = nameOf(props.accounts, transaction.finance_account_id) ?? 'No account';
    if (transaction.type === 'move') {
        return [day(transaction.occurred_on), `${from} → ${nameOf(props.accounts, transaction.to_account_id) ?? 'No account'}`].join(' · ');
    }
    return [
        day(transaction.occurred_on),
        from,
        nameOf(props.categories, transaction.finance_category_id),
        `${transaction.quantity} × ${formatUnitPrice(Math.abs(Number(transaction.unit_cost)))}`,
        transaction.type === 'expense' ? (transaction.consumable ? 'Consumable' : 'Durable') : null,
    ]
        .filter(Boolean)
        .join(' · ');
};

// Filters
const filters = reactive({ ...props.filters });
const filtered = computed(() => Object.values(props.filters).some((value) => value !== null));
const applyFilters = () => {
    editingId.value = null;
    const query = Object.fromEntries(Object.entries(filters).filter(([, value]) => value !== null));
    router.get(route('locations.finances.transactions.index', props.location.id), query, { preserveState: true, preserveScroll: true, replace: true });
};
const clearFilters = () => {
    Object.assign(filters, { account: null, category: null, source: null });
    applyFilters();
};

// Adding
const addForm = useForm({ transaction: emptyTransaction() });
const addFields = ref<InstanceType<typeof TransactionFormFields> | null>(null);
const copiedFrom = ref<string | null>(null);

const addTransaction = () => {
    const added = { ...addForm.transaction };
    const focused = document.activeElement as HTMLElement | null;
    let saved = false;
    addForm
        .transform((data) => data.transaction as unknown as { transaction: TransactionFields })
        .post(route('locations.finances.transactions.store', props.location.id), {
            preserveScroll: true,
            onSuccess: () => {
                addForm.transaction = nextTransaction(added);
                copiedFrom.value = null;
                saved = true;
            },
            // Only now are the fields enabled again. If it wasn't saved, go back to where they were.
            onFinish: () => nextTick(() => (saved ? addFields.value?.focus() : focused?.focus())),
        });
};
const duplicate = (transaction: FinanceTransaction) => {
    addForm.clearErrors();
    addForm.transaction = transactionFields(transaction);
    copiedFrom.value = transaction.description;
    nextTick(() => addFields.value?.focus());
};

// Editing. An automatic transaction only lets its category and durable/consumable change.
const editingId = ref<number | null>(null);
const editForm = useForm({ transaction: emptyTransaction() });

// While a transaction is being saved, nothing else can be entered: the response resets the add
// form or closes the editor, and starting another request would cut the first one off.
const saving = computed(() => addForm.processing || editForm.processing);

const startEdit = (transaction: FinanceTransaction) => {
    editForm.clearErrors();
    editForm.transaction = transactionFields(transaction);
    editingId.value = transaction.id;
};
const saveTransaction = (transaction: FinanceTransaction) => {
    editForm
        .transform((data) => data.transaction as unknown as { transaction: TransactionFields })
        .patch(route('locations.finances.transactions.update', [props.location.id, transaction.id]), {
            preserveScroll: true,
            onSuccess: () => {
                if (editingId.value === transaction.id) editingId.value = null;
            },
        });
};
const canEdit = (transaction: FinanceTransaction) => transaction.editable || (transaction.automatic && transaction.type !== 'move');
const removeTransaction = (transaction: FinanceTransaction) => {
    if (confirm(`Remove "${transaction.description}"?`)) {
        router.delete(route('locations.finances.transactions.destroy', [props.location.id, transaction.id]), { preserveScroll: true });
    }
};

const selectClass = 'mt-1 w-full min-h-[42px] rounded-md border-gray-500 shadow-sm focus:border-brand-500 focus:ring-brand-500';
const actionClass = 'min-h-[44px] text-sm hover:underline disabled:opacity-50';
const refineryStatus = {
    pending: { label: 'Waiting for The REFINERY', class: 'bg-yellow-100 text-yellow-800' },
    approved: { label: 'Approved', class: 'bg-green-100 text-green-800' },
    rejected: { label: 'Rejected, not counted', class: 'bg-red-100 text-red-800' },
};
</script>

<template>
    <Head :title="`Transactions - ${location.name}`" />

    <AuthenticatedLayout>
        <template #header>
            <div class="flex items-center gap-4">
                <BackButton :href="route('locations.show', location.id)" aria-label="Back to team" />
                <div>
                    <h2 class="text-xl font-semibold leading-tight text-gray-800">Transactions - {{ location.name }}</h2>
                    <p class="text-sm text-gray-500">Season {{ season.label }} · {{ day(season.start) }} to {{ day(season.end) }}</p>
                </div>
            </div>
        </template>

        <div class="py-12">
            <div class="mx-auto max-w-5xl space-y-6 sm:px-6 lg:px-8">
                <FinanceTabNav :location-id="location.id" active="transactions" />

                <!-- Balances -->
                <section v-if="accounts.length" class="bg-surface p-4 shadow-sm sm:rounded-lg sm:p-6">
                    <h3 class="text-lg font-medium text-gray-900">Balances</h3>
                    <dl class="mt-3 grid gap-x-6 gap-y-3 sm:grid-cols-3">
                        <div v-for="account in accounts" :key="account.id" class="flex items-baseline justify-between gap-3 sm:block">
                            <dt class="break-words text-sm text-gray-500">{{ account.name }}</dt>
                            <dd
                                class="text-lg font-semibold tabular-nums"
                                :class="account.balance < 0 ? 'text-red-600' : 'text-gray-900'"
                                :data-testid="`balance-${account.id}`"
                            >{{ formatCurrency(account.balance) }}</dd>
                        </div>
                    </dl>
                </section>

                <!-- Add a transaction -->
                <section v-if="can.manageFinances" class="bg-surface p-4 shadow-sm sm:rounded-lg sm:p-6">
                    <h3 class="text-lg font-medium text-gray-900">Add a transaction</h3>
                    <p v-if="!hasOwnAccount" class="mt-1 text-sm text-gray-500">
                        Transactions go on your team's own accounts, such as School or FIRST.
                        <Link :href="route('locations.finances.index', location.id)" class="text-link hover:underline">Add an account</Link> first.
                    </p>
                    <template v-else>
                        <p class="mb-4 mt-1 text-sm text-gray-500">
                            <template v-if="copiedFrom">Copied from "{{ copiedFrom }}". Change what's different, then add it.</template>
                            <template v-else>The type, account, category and date stay filled in for the next one.</template>
                        </p>
                        <form data-testid="add-transaction" @submit.prevent="addTransaction">
                            <fieldset :disabled="saving" class="min-w-0">
                                <TransactionFormFields
                                    ref="addFields"
                                    v-model="addForm.transaction"
                                    id-prefix="add"
                                    :categories="categories"
                                    :accounts="accounts"
                                    :season="season"
                                    :errors="addForm.errors as FieldErrors"
                                    :refinery-debits="refineryDebits"
                                    :can-request-refinery-move="can.requestRefineryMove"
                                />
                                <PrimaryButton class="mt-4" :disabled="saving">Add</PrimaryButton>
                            </fieldset>
                        </form>
                    </template>
                </section>

                <!-- List -->
                <section class="bg-surface p-4 shadow-sm sm:rounded-lg sm:p-6">
                    <h3 class="text-lg font-medium text-gray-900">All transactions</h3>
                    <fieldset :disabled="saving" class="mt-3 grid min-w-0 gap-3 sm:grid-cols-3" data-testid="filters">
                        <div>
                            <InputLabel for="filter-account" value="Show account" />
                            <select id="filter-account" v-model="filters.account" :class="selectClass" @change="applyFilters">
                                <option :value="null">All accounts</option>
                                <option v-for="account in accounts" :key="account.id" :value="account.id">{{ account.name }}</option>
                            </select>
                        </div>
                        <div>
                            <InputLabel for="filter-category" value="Show category" />
                            <select id="filter-category" v-model="filters.category" :class="selectClass" @change="applyFilters">
                                <option :value="null">All categories</option>
                                <option v-for="category in categories" :key="category.id" :value="category.id">{{ category.name }}</option>
                            </select>
                        </div>
                        <div>
                            <InputLabel for="filter-source" value="Entered" />
                            <select id="filter-source" v-model="filters.source" :class="selectClass" @change="applyFilters">
                                <option :value="null">By hand or automatically</option>
                                <option value="manual">By hand</option>
                                <option value="automatic">Automatically by TIMS</option>
                            </select>
                        </div>
                    </fieldset>
                    <p v-if="filtered" class="mt-3 text-sm text-gray-500">
                        {{ transactions.total }} matching.
                        <button type="button" :disabled="saving" class="text-link hover:underline disabled:opacity-50" @click="clearFilters">Clear filters</button>
                    </p>

                    <p v-if="transactions.data.length === 0" class="mt-4 text-sm italic text-gray-500">
                        {{ filtered ? 'No transactions match these filters.' : 'No transactions this season yet.' }}
                    </p>
                    <ul v-else class="mt-3 divide-y divide-gray-200" data-testid="transactions">
                        <li v-for="transaction in transactions.data" :key="transaction.id" class="py-3">
                            <form v-if="editingId === transaction.id" @submit.prevent="saveTransaction(transaction)">
                                <fieldset :disabled="saving" class="min-w-0">
                                    <TransactionFormFields
                                        v-if="transaction.editable"
                                        v-model="editForm.transaction"
                                        :id-prefix="`edit-${transaction.id}`"
                                        :categories="categories"
                                        :accounts="accounts"
                                        :season="season"
                                        :errors="editForm.errors as FieldErrors"
                                        editing
                                    />
                                    <div v-else class="grid gap-3 sm:grid-cols-2">
                                        <p class="text-sm text-gray-500 sm:col-span-2">
                                            TIMS recorded "{{ transaction.description }}", so only these can be changed.
                                        </p>
                                        <div>
                                            <InputLabel :for="`sort-category-${transaction.id}`" value="Category" />
                                            <select :id="`sort-category-${transaction.id}`" v-model="editForm.transaction.finance_category_id" required :class="selectClass">
                                                <option v-for="category in categories" :key="category.id" :value="category.id">{{ category.name }}</option>
                                            </select>
                                            <InputError :message="(editForm.errors as FieldErrors).finance_category_id" class="mt-1" />
                                        </div>
                                        <div v-if="transaction.type === 'expense'">
                                            <InputLabel :for="`sort-kind-${transaction.id}`" value="Durable or consumable" />
                                            <select :id="`sort-kind-${transaction.id}`" v-model="editForm.transaction.consumable" :class="selectClass">
                                                <option :value="true">Consumable or service</option>
                                                <option :value="false">Durable (reusable)</option>
                                            </select>
                                        </div>
                                    </div>
                                    <div class="mt-4 flex gap-2">
                                        <PrimaryButton :disabled="saving">Save</PrimaryButton>
                                        <SecondaryButton type="button" :disabled="saving" @click="editingId = null">Cancel</SecondaryButton>
                                    </div>
                                </fieldset>
                            </form>
                            <div v-else class="flex flex-wrap items-center justify-between gap-x-4 gap-y-1">
                                <div class="min-w-0 flex-1 basis-60">
                                    <p class="break-words font-medium text-gray-900">
                                        {{ transaction.description }}
                                        <span v-if="transaction.type === 'move'" class="ml-1 rounded bg-blue-100 px-2 py-0.5 text-xs font-medium text-blue-800">Move</span>
                                        <span v-if="transaction.automatic" class="ml-1 rounded bg-gray-100 px-2 py-0.5 text-xs font-medium text-gray-700">Automatic</span>
                                        <span
                                            v-if="transaction.refinery_status"
                                            class="ml-1 rounded px-2 py-0.5 text-xs font-medium"
                                            :class="refineryStatus[transaction.refinery_status].class"
                                        >{{ refineryStatus[transaction.refinery_status].label }}</span>
                                    </p>
                                    <p class="break-words text-sm text-gray-500">
                                        {{ details(transaction) }}
                                        <template v-if="transaction.source">
                                            · <Link :href="transaction.source.url" class="text-link hover:underline">{{ transaction.source.label }}</Link>
                                        </template>
                                    </p>
                                </div>
                                <div class="flex flex-wrap items-center gap-x-4">
                                    <span
                                        class="font-semibold tabular-nums"
                                        :class="signedAmount(transaction).startsWith('+') ? 'text-green-700' : 'text-gray-900'"
                                    >{{ signedAmount(transaction) }}</span>
                                    <template v-if="can.manageFinances">
                                        <button v-if="canEdit(transaction)" type="button" :disabled="saving" :class="[actionClass, 'text-brand-600']" :aria-label="`Edit ${transaction.description}`" @click="startEdit(transaction)">Edit</button>
                                        <button v-if="!transaction.automatic" type="button" :disabled="saving" :class="[actionClass, 'text-brand-600']" :aria-label="`Duplicate ${transaction.description}`" @click="duplicate(transaction)">Duplicate</button>
                                        <button v-if="transaction.deletable" type="button" :disabled="saving" :class="[actionClass, 'text-red-600']" :aria-label="`Remove ${transaction.description}`" @click="removeTransaction(transaction)">Remove</button>
                                    </template>
                                </div>
                            </div>
                        </li>
                    </ul>

                    <nav v-if="transactions.last_page > 1" class="mt-4 flex items-center justify-between text-sm" aria-label="Pages">
                        <Link v-if="transactions.prev_page_url" :href="transactions.prev_page_url" class="flex min-h-[44px] items-center text-link hover:underline">Newer</Link>
                        <span v-else />
                        <span class="text-gray-500">Page {{ transactions.current_page }} of {{ transactions.last_page }}</span>
                        <Link v-if="transactions.next_page_url" :href="transactions.next_page_url" class="flex min-h-[44px] items-center text-link hover:underline">Older</Link>
                        <span v-else />
                    </nav>
                </section>
            </div>
        </div>
    </AuthenticatedLayout>
</template>
