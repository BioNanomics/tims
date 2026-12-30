<script setup lang="ts">
import { ref, computed, watch } from 'vue';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import { Head, Link, useForm, router } from '@inertiajs/vue3';
import BackButton from '@/Components/BackButton.vue';
import FinanceTabNav from '@/Components/Locations/Finances/FinanceTabNav.vue';
import PrimaryButton from '@/Components/PrimaryButton.vue';
import SecondaryButton from '@/Components/SecondaryButton.vue';
import InputLabel from '@/Components/InputLabel.vue';
import TextInput from '@/Components/TextInput.vue';
import InputError from '@/Components/InputError.vue';
import { formatCurrency } from '@/Utils/currencyUtils';
import { changedMappingRows, syncMappingRows, type MappingRow } from '@/Utils/mappingRows';

interface Account {
    id: number;
    type: 'refinery' | 'manual';
    name: string;
    opening_balance: number | null;
    balance: number;
    trust_relationship_id: number | null;
}

interface FinanceCategory {
    id: number;
    name: string;
    is_fallback: boolean;
}

interface ItemCategory {
    id: number;
    name: string;
    depth: number;
    parent_id: number | null;
}

const props = defineProps<{
    location: { id: number; name: string };
    season: { start_year: number; label: string; start: string; end: string };
    accounts: Account[];
    financeCategories: FinanceCategory[];
    itemCategories: ItemCategory[];
    mappings: Record<string, number>;
    isRefinery: boolean;
    refineryConfigured: boolean;
    can: { manageFinances: boolean; viewTrustRelationships: boolean };
}>();

const formatDate = (iso: string) =>
    new Date(iso + 'T00:00:00').toLocaleDateString('en-US', { month: 'short', day: 'numeric', year: 'numeric' });

const seasonStart = computed(() => formatDate(props.season.start));
const seasonEnd = computed(() => formatDate(props.season.end));
const hasRefineryAccount = computed(() => props.accounts.some((a) => a.type === 'refinery'));

// Accounts
const newAccount = useForm({ name: '', opening_balance: '' as string | number });
const addAccount = () => {
    newAccount.post(route('locations.finances.accounts.store', props.location.id), {
        preserveScroll: true,
        onSuccess: () => newAccount.reset(),
    });
};

const editingAccountId = ref<number | null>(null);
const accountForm = useForm({ name: '', opening_balance: '' as string | number });
const startEditAccount = (account: Account) => {
    editingAccountId.value = account.id;
    accountForm.clearErrors();
    accountForm.name = account.name;
    accountForm.opening_balance = account.opening_balance ?? 0;
};
const saveAccount = (account: Account) => {
    accountForm.patch(route('locations.finances.accounts.update', [props.location.id, account.id]), {
        preserveScroll: true,
        onSuccess: () => (editingAccountId.value = null),
    });
};
const removeAccount = (account: Account) => {
    if (confirm(`Remove the "${account.name}" account? Budget lines that use it stay, with no account.`)) {
        router.delete(route('locations.finances.accounts.destroy', [props.location.id, account.id]), { preserveScroll: true });
    }
};

// Finance categories
const newCategory = useForm({ name: '' });
const addCategory = () => {
    newCategory.post(route('locations.finances.categories.store', props.location.id), {
        preserveScroll: true,
        onSuccess: () => newCategory.reset(),
    });
};

const editingCategoryId = ref<number | null>(null);
const categoryForm = useForm({ name: '' });
const startEditCategory = (category: FinanceCategory) => {
    editingCategoryId.value = category.id;
    categoryForm.clearErrors();
    categoryForm.name = category.name;
};
const saveCategory = (category: FinanceCategory) => {
    categoryForm.patch(route('locations.finances.categories.update', [props.location.id, category.id]), {
        preserveScroll: true,
        onSuccess: () => (editingCategoryId.value = null),
    });
};
const removeCategory = (category: FinanceCategory) => {
    if (confirm(`Remove "${category.name}"? Its budget lines and transactions move to ${fallbackName.value}. Item categories mapped to it will use their parent's choice, or ${fallbackName.value}.`)) {
        router.delete(route('locations.finances.categories.destroy', [props.location.id, category.id]), {
            preserveScroll: true,
        });
    }
};

// Item category → finance category mapping
const fallbackName = computed(() => props.financeCategories.find((c) => c.is_fallback)?.name ?? 'Other');
const financeCategoryName = (id: number | null | undefined) =>
    props.financeCategories.find((c) => c.id === id)?.name ?? null;

const savedMappings = (): MappingRow[] =>
    props.itemCategories.map((c) => ({ category_id: c.id, finance_category_id: props.mappings[c.id] ?? null }));

const mappingForm = useForm({ mappings: savedMappings() });

// Every action on this page refreshes the props, and someone else may have changed the categories
// or their mapping since. Unsaved choices are kept.
let lastSaved = savedMappings();
watch([() => props.itemCategories, () => props.mappings, () => props.financeCategories], () => {
    const latest = savedMappings();
    mappingForm.mappings = syncMappingRows(mappingForm.mappings, lastSaved, latest, props.financeCategories.map((c) => c.id));
    mappingForm.defaults({ mappings: latest });
    lastSaved = latest;
});

// Matched by id, never by position: the two lists can be in a different order.
const mappingRows = computed(() =>
    props.itemCategories.flatMap((category) => {
        const mapping = mappingForm.mappings.find((m) => m.category_id === category.id);
        return mapping ? [{ category, mapping }] : [];
    }),
);

const mappingError = computed(() => Object.values(mappingForm.errors)[0] as string | undefined);

// What an unmapped item category counts as: its nearest mapped parent, else the fallback.
const inheritedName = (category: ItemCategory): string => {
    let parentId = category.parent_id;
    const seen = new Set<number>();
    while (parentId !== null && !seen.has(parentId)) {
        seen.add(parentId);
        const row = mappingForm.mappings.find((m) => m.category_id === parentId);
        const name = financeCategoryName(row?.finance_category_id);
        if (name) return name;
        parentId = props.itemCategories.find((c) => c.id === parentId)?.parent_id ?? null;
    }
    return fallbackName.value;
};

const saveMappings = () => {
    // Only the edited rows: the others may have been changed by someone else since this page loaded.
    mappingForm
        .transform((data) => ({ mappings: changedMappingRows(data.mappings, lastSaved) }))
        .put(route('locations.finances.category-mappings.update', props.location.id), {
            preserveScroll: true,
            onSuccess: () => mappingForm.defaults(),
        });
};
</script>

<template>
    <Head :title="`Finances - ${location.name}`" />

    <AuthenticatedLayout>
        <template #header>
            <div class="flex items-center gap-4">
                <BackButton :href="route('locations.show', location.id)" aria-label="Back to team" />
                <div>
                    <h2 class="text-xl font-semibold leading-tight text-gray-800">Finances - {{ location.name }}</h2>
                    <p class="text-sm text-gray-500">Season {{ season.label }} · {{ seasonStart }} to {{ seasonEnd }}</p>
                </div>
            </div>
        </template>

        <div class="py-12">
            <div class="mx-auto max-w-5xl sm:px-6 lg:px-8 space-y-6">
                <FinanceTabNav :location-id="location.id" active="accounts" />

                <!-- Accounts -->
                <section class="overflow-hidden bg-surface shadow-sm sm:rounded-lg p-4 sm:p-6">
                    <h3 class="text-lg font-medium text-gray-900">Accounts</h3>
                    <p class="mt-1 text-sm text-gray-500">
                        Where your team's money is. Add your own accounts (FIRST, School, ...) with what each held on {{ seasonStart }}.
                    </p>

                    <div v-if="isRefinery" class="mt-4 rounded-md bg-gray-50 p-3 text-sm text-gray-600">
                        This is The REFINERY, so it has no REFINERY account of its own.
                    </div>
                    <div v-else-if="!hasRefineryAccount" class="mt-4 rounded-md bg-yellow-50 p-3 text-sm text-yellow-800" data-testid="no-refinery-account">
                        <template v-if="refineryConfigured">This team isn't connected to The REFINERY yet, so it has no REFINERY account.</template>
                        <template v-else>The REFINERY isn't set up on this site yet, so there's no REFINERY account.</template>
                    </div>

                    <ul class="mt-4 divide-y divide-gray-200">
                        <li v-for="account in accounts" :key="account.id" class="py-3" :data-testid="`account-${account.id}`">
                            <form v-if="editingAccountId === account.id" class="grid gap-3 sm:grid-cols-[1fr_12rem_auto] sm:items-start" @submit.prevent="saveAccount(account)">
                                <div>
                                    <InputLabel :for="`account-name-${account.id}`" value="Name" class="sr-only" />
                                    <TextInput :id="`account-name-${account.id}`" v-model="accountForm.name" class="w-full" />
                                    <InputError :message="accountForm.errors.name" class="mt-1" />
                                </div>
                                <div>
                                    <InputLabel :for="`account-opening-${account.id}`" :value="`Balance on ${seasonStart}`" class="sr-only" />
                                    <TextInput :id="`account-opening-${account.id}`" v-model="accountForm.opening_balance" type="number" step="0.01" class="w-full" />
                                    <InputError :message="accountForm.errors.opening_balance" class="mt-1" />
                                </div>
                                <div class="flex gap-2">
                                    <PrimaryButton :disabled="accountForm.processing">Save</PrimaryButton>
                                    <SecondaryButton type="button" @click="editingAccountId = null">Cancel</SecondaryButton>
                                </div>
                            </form>

                            <div v-else class="flex flex-wrap items-center justify-between gap-3">
                                <div>
                                    <p class="font-medium text-gray-900">
                                        {{ account.name }}
                                        <span v-if="account.type === 'refinery'" class="ml-2 rounded bg-brand-50 px-2 py-0.5 text-xs font-medium text-brand-700">Built in</span>
                                    </p>
                                    <p v-if="account.type === 'refinery'" class="text-sm text-gray-500">
                                        Your balance with The REFINERY.
                                        <Link
                                            v-if="account.trust_relationship_id && can.viewTrustRelationships"
                                            :href="route('locations.trust-relationships.show', [location.id, account.trust_relationship_id])"
                                            class="text-brand-600 hover:underline"
                                        >See its history</Link>
                                    </p>
                                    <p v-else class="text-sm text-gray-500">{{ formatCurrency(account.opening_balance) }} on {{ seasonStart }}</p>
                                </div>
                                <div class="flex items-center gap-4">
                                    <span
                                        class="text-lg font-semibold tabular-nums"
                                        :class="account.balance < 0 ? 'text-red-600' : 'text-gray-900'"
                                        :data-testid="`account-balance-${account.id}`"
                                    >{{ formatCurrency(account.balance) }}</span>
                                    <span v-if="account.type === 'refinery' && account.balance < 0" class="text-xs font-medium text-red-600">Overdrawn</span>
                                    <template v-if="can.manageFinances && account.type === 'manual'">
                                        <button type="button" class="text-sm text-brand-600 hover:underline" @click="startEditAccount(account)">Edit</button>
                                        <button type="button" class="text-sm text-red-600 hover:underline" @click="removeAccount(account)">Remove</button>
                                    </template>
                                </div>
                            </div>
                        </li>
                        <li v-if="accounts.length === 0" class="py-3 text-sm italic text-gray-500">No accounts yet.</li>
                    </ul>

                    <form v-if="can.manageFinances" class="mt-4 grid gap-3 border-t border-gray-200 pt-4 sm:grid-cols-[1fr_12rem_auto] sm:items-end" @submit.prevent="addAccount">
                        <div>
                            <InputLabel for="new-account-name" value="New account" />
                            <TextInput id="new-account-name" v-model="newAccount.name" placeholder="e.g. FIRST" class="mt-1 w-full" />
                            <InputError :message="newAccount.errors.name" class="mt-1" />
                        </div>
                        <div>
                            <InputLabel for="new-account-opening" :value="`Balance on ${seasonStart}`" />
                            <TextInput id="new-account-opening" v-model="newAccount.opening_balance" type="number" step="0.01" placeholder="0.00" class="mt-1 w-full" />
                            <InputError :message="newAccount.errors.opening_balance" class="mt-1" />
                        </div>
                        <PrimaryButton :disabled="newAccount.processing" class="justify-center min-h-[42px]">Add account</PrimaryButton>
                    </form>
                </section>

                <!-- Finance categories -->
                <section class="overflow-hidden bg-surface shadow-sm sm:rounded-lg p-4 sm:p-6">
                    <h3 class="text-lg font-medium text-gray-900">Finance categories</h3>
                    <p class="mt-1 text-sm text-gray-500">What your team's money is spent on or comes from. {{ fallbackName }} catches anything not mapped below.</p>

                    <ul class="mt-4 flex flex-wrap gap-2">
                        <li v-for="category in financeCategories" :key="category.id">
                            <form v-if="editingCategoryId === category.id" class="flex items-start gap-2" @submit.prevent="saveCategory(category)">
                                <div>
                                    <TextInput v-model="categoryForm.name" class="w-48" aria-label="Category name" />
                                    <InputError :message="categoryForm.errors.name" class="mt-1" />
                                </div>
                                <PrimaryButton :disabled="categoryForm.processing">Save</PrimaryButton>
                                <SecondaryButton type="button" @click="editingCategoryId = null">Cancel</SecondaryButton>
                            </form>
                            <span v-else class="inline-flex items-center gap-2 rounded-full border border-gray-200 px-3 py-1 text-sm text-gray-800">
                                {{ category.name }}
                                <template v-if="can.manageFinances">
                                    <button type="button" class="text-gray-400 hover:text-brand-600" :aria-label="`Rename ${category.name}`" @click="startEditCategory(category)">✎</button>
                                    <button v-if="!category.is_fallback" type="button" class="text-gray-400 hover:text-red-600" :aria-label="`Remove ${category.name}`" @click="removeCategory(category)">×</button>
                                </template>
                            </span>
                        </li>
                    </ul>

                    <form v-if="can.manageFinances" class="mt-4 flex flex-wrap items-start gap-2 border-t border-gray-200 pt-4" @submit.prevent="addCategory">
                        <div>
                            <TextInput v-model="newCategory.name" placeholder="New category" class="w-56" aria-label="New category" />
                            <InputError :message="newCategory.errors.name" class="mt-1" />
                        </div>
                        <PrimaryButton :disabled="newCategory.processing" class="min-h-[42px]">Add category</PrimaryButton>
                    </form>
                </section>

                <!-- Item category mapping -->
                <section class="overflow-hidden bg-surface shadow-sm sm:rounded-lg p-4 sm:p-6">
                    <h3 class="text-lg font-medium text-gray-900">Item categories</h3>
                    <p class="mt-1 text-sm text-gray-500">
                        Which finance category spending on each kind of item counts toward. An item category left unset uses its parent's choice, or {{ fallbackName }}.
                    </p>

                    <p v-if="itemCategories.length === 0" class="mt-4 text-sm italic text-gray-500">
                        This team has no item categories yet.
                    </p>

                    <form v-else class="mt-4" @submit.prevent="saveMappings">
                        <ul class="divide-y divide-gray-200">
                            <li v-for="{ category, mapping } in mappingRows" :key="category.id" class="flex flex-wrap items-center justify-between gap-2 py-2">
                                <span class="text-sm text-gray-800" :style="{ paddingLeft: `${category.depth * 1.25}rem` }">{{ category.name }}</span>
                                <select
                                    v-model="mapping.finance_category_id"
                                    :disabled="!can.manageFinances"
                                    :aria-label="`Finance category for ${category.name}`"
                                    class="rounded-md border-gray-300 text-sm shadow-sm focus:border-brand-500 focus:ring-brand-500 disabled:bg-gray-50"
                                >
                                    <option :value="null">Not set (counts as {{ inheritedName(category) }})</option>
                                    <option v-for="fc in financeCategories" :key="fc.id" :value="fc.id">{{ fc.name }}</option>
                                </select>
                            </li>
                        </ul>
                        <InputError v-if="mappingError" :message="`The mapping wasn't saved: ${mappingError} Reload the page and try again.`" class="mt-4" />
                        <div v-if="can.manageFinances" class="mt-4 flex items-center gap-3">
                            <PrimaryButton :disabled="mappingForm.processing || !mappingForm.isDirty">Save mapping</PrimaryButton>
                            <span v-if="mappingForm.isDirty" class="text-sm text-gray-500">Unsaved changes</span>
                        </div>
                    </form>
                </section>
            </div>
        </div>
    </AuthenticatedLayout>
</template>
