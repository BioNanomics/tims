<script setup lang="ts">
import { computed, nextTick, ref } from 'vue';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import { Head, router, useForm } from '@inertiajs/vue3';
import BackButton from '@/Components/BackButton.vue';
import BudgetLineFormFields from '@/Components/Locations/Finances/BudgetLineFormFields.vue';
import FinanceTabNav from '@/Components/Locations/Finances/FinanceTabNav.vue';
import PrimaryButton from '@/Components/PrimaryButton.vue';
import SecondaryButton from '@/Components/SecondaryButton.vue';
import { budgetLineFields, emptyBudgetLine, missingBudgetDetails, nextBudgetLine, type BudgetLine, type BudgetLineFields } from '@/Utils/budgetUtils';
import { formatCurrency, formatUnitPrice } from '@/Utils/currencyUtils';
import { formatDate } from '@/Utils/dateUtils';

interface Totals {
    income: number;
    expenses: number;
}

const props = defineProps<{
    location: { id: number; name: string };
    season: { start_year: number; label: string; start: string; end: string };
    categories: { id: number; name: string; totals: Totals | null }[];
    accounts: { id: number; name: string }[];
    lines: BudgetLine[];
    /** `starting` is every account's balance when the season began; `net` counts it. */
    totals: Totals & { starting: number; net: number };
    can: { manageFinances: boolean };
}>();

// A plain date is read as UTC, which shows the day before in the US.
const day = (iso: string) => formatDate(`${iso}T00:00:00`);

const groups = computed(() =>
    props.categories
        .map((category) => ({ ...category, lines: props.lines.filter((line) => line.finance_category_id === category.id) }))
        .filter((group) => group.lines.length > 0),
);
const accountName = (id: number | null) => props.accounts.find((account) => account.id === id)?.name;

const details = (line: BudgetLine) =>
    [
        `${line.quantity} × ${formatUnitPrice(line.unit_cost)}`,
        line.expected_on ? day(line.expected_on) : null,
        accountName(line.finance_account_id),
        line.type === 'expense' ? (line.consumable ? 'Consumable' : 'Durable') : null,
    ]
        .filter(Boolean)
        .join(' · ');

// Adding
const addForm = useForm({ line: emptyBudgetLine() });
const addFields = ref<InstanceType<typeof BudgetLineFormFields> | null>(null);
const copiedFrom = ref<string | null>(null);

const addLine = () => {
    const added = { ...addForm.line };
    const focused = document.activeElement as HTMLElement | null;
    let saved = false;
    addForm
        .transform((data) => data.line as unknown as { line: BudgetLineFields })
        .post(route('locations.finances.budget.store', props.location.id), {
            preserveScroll: true,
            onSuccess: () => {
                addForm.line = nextBudgetLine(added);
                copiedFrom.value = null;
                saved = true;
            },
            // Only now are the fields enabled again. If it wasn't saved, go back to where they were.
            onFinish: () => nextTick(() => (saved ? addFields.value?.focus() : focused?.focus())),
        });
};

const duplicate = (line: BudgetLine) => {
    addForm.clearErrors();
    addForm.line = budgetLineFields(line);
    copiedFrom.value = line.description;
    nextTick(() => addFields.value?.focus());
};

// Editing
const editingId = ref<number | null>(null);
const editForm = useForm({ line: emptyBudgetLine() });

// While a line is being saved, nothing else can be entered: the response resets the add form or
// closes the editor, and starting another save would cut the first one off.
const saving = computed(() => addForm.processing || editForm.processing);

const startEdit = (line: BudgetLine) => {
    editForm.clearErrors();
    editForm.line = budgetLineFields(line);
    editingId.value = line.id;
};
const saveLine = (line: BudgetLine) => {
    editForm
        .transform((data) => data.line as unknown as { line: BudgetLineFields })
        .patch(route('locations.finances.budget.update', [props.location.id, line.id]), {
            preserveScroll: true,
            onSuccess: () => {
                if (editingId.value === line.id) editingId.value = null;
            },
        });
};
const removeLine = (line: BudgetLine) => {
    if (confirm(`Remove "${line.description}" from the budget?`)) {
        router.delete(route('locations.finances.budget.destroy', [props.location.id, line.id]), { preserveScroll: true });
    }
};

type FieldErrors = Partial<Record<keyof BudgetLineFields, string>>;
</script>

<template>
    <Head :title="`Budget - ${location.name}`" />

    <AuthenticatedLayout>
        <template #header>
            <div class="flex items-center gap-4">
                <BackButton :href="route('locations.show', location.id)" aria-label="Back to team" />
                <div>
                    <h2 class="text-xl font-semibold leading-tight text-gray-800">Budget - {{ location.name }}</h2>
                    <p class="text-sm text-gray-500">Season {{ season.label }} · {{ day(season.start) }} to {{ day(season.end) }}</p>
                </div>
            </div>
        </template>

        <div class="py-12">
            <div class="mx-auto max-w-5xl space-y-6 sm:px-6 lg:px-8">
                <FinanceTabNav :location-id="location.id" active="budget" />

                <!-- Season totals -->
                <section class="bg-surface p-4 shadow-sm sm:rounded-lg sm:p-6">
                    <h3 class="text-lg font-medium text-gray-900">Season total</h3>
                    <dl class="mt-3 grid gap-3 sm:grid-cols-4">
                        <div class="flex items-baseline justify-between sm:block">
                            <dt class="text-sm text-gray-500">Starting balance</dt>
                            <dd
                                class="text-lg font-semibold tabular-nums"
                                :class="totals.starting < 0 ? 'text-red-600' : 'text-gray-900'"
                                data-testid="budget-starting"
                            >{{ formatCurrency(totals.starting) }}</dd>
                        </div>
                        <div class="flex items-baseline justify-between sm:block">
                            <dt class="text-sm text-gray-500">Planned income</dt>
                            <dd class="text-lg font-semibold tabular-nums text-gray-900" data-testid="budget-income">{{ formatCurrency(totals.income) }}</dd>
                        </div>
                        <div class="flex items-baseline justify-between sm:block">
                            <dt class="text-sm text-gray-500">Planned expenses</dt>
                            <dd class="text-lg font-semibold tabular-nums text-gray-900" data-testid="budget-expenses">{{ formatCurrency(totals.expenses) }}</dd>
                        </div>
                        <div class="flex items-baseline justify-between sm:block">
                            <dt class="text-sm text-gray-500">{{ totals.net < 0 ? 'Short by' : 'Left over' }}</dt>
                            <dd
                                class="text-lg font-semibold tabular-nums"
                                :class="totals.net < 0 ? 'text-red-600' : 'text-gray-900'"
                                data-testid="budget-net"
                            >{{ formatCurrency(Math.abs(totals.net)) }}</dd>
                        </div>
                    </dl>
                    <p class="mt-3 text-sm text-gray-500">The starting balance is what all your team's accounts held on {{ day(season.start) }}, including REFINERY. Left over is that plus planned income, minus planned expenses.</p>
                </section>

                <!-- Add a line -->
                <section v-if="can.manageFinances" class="bg-surface p-4 shadow-sm sm:rounded-lg sm:p-6">
                    <h3 class="text-lg font-medium text-gray-900">Add a line</h3>
                    <p class="mb-4 mt-1 text-sm text-gray-500">
                        <template v-if="copiedFrom">Copied from "{{ copiedFrom }}". Change what's different, then add it.</template>
                        <template v-else>The type, category, account and date stay filled in for the next line.</template>
                    </p>
                    <form data-testid="add-line" @submit.prevent="addLine">
                        <fieldset :disabled="saving" class="min-w-0">
                            <BudgetLineFormFields
                                ref="addFields"
                                v-model="addForm.line"
                                id-prefix="add"
                                :categories="categories"
                                :accounts="accounts"
                                :season="season"
                                :errors="addForm.errors as FieldErrors"
                            />
                            <PrimaryButton class="mt-4" :disabled="saving">Add line</PrimaryButton>
                        </fieldset>
                    </form>
                </section>

                <!-- Lines by category -->
                <p v-if="groups.length === 0" class="bg-surface p-4 text-sm italic text-gray-500 shadow-sm sm:rounded-lg sm:p-6">
                    No budget lines for this season yet.
                </p>
                <section
                    v-for="group in groups"
                    :key="group.id"
                    class="bg-surface p-4 shadow-sm sm:rounded-lg sm:p-6"
                    :data-testid="`budget-category-${group.id}`"
                    :aria-label="group.name"
                >
                    <div class="flex flex-wrap items-baseline justify-between gap-x-4 gap-y-1">
                        <h3 class="text-lg font-medium text-gray-900">{{ group.name }}</h3>
                        <p class="text-sm tabular-nums text-gray-700" data-testid="category-total">
                            <span v-if="group.totals?.income">Income <span class="font-semibold">{{ formatCurrency(group.totals.income) }}</span></span>
                            <span v-if="group.totals?.income && group.totals.expenses"> · </span>
                            <span v-if="group.totals?.expenses || !group.totals?.income">Expenses <span class="font-semibold">{{ formatCurrency(group.totals?.expenses ?? 0) }}</span></span>
                        </p>
                    </div>

                    <ul class="mt-3 divide-y divide-gray-200">
                        <li v-for="line in group.lines" :key="line.id" class="py-3" :data-testid="`budget-line-${line.id}`">
                            <form v-if="editingId === line.id" @submit.prevent="saveLine(line)">
                                <fieldset :disabled="saving" class="min-w-0">
                                    <BudgetLineFormFields
                                        v-model="editForm.line"
                                        :id-prefix="`edit-${line.id}`"
                                        :categories="categories"
                                        :accounts="accounts"
                                        :season="season"
                                        :errors="editForm.errors as FieldErrors"
                                    />
                                    <div class="mt-4 flex gap-2">
                                        <PrimaryButton :disabled="saving">Save</PrimaryButton>
                                        <SecondaryButton type="button" :disabled="saving" @click="editingId = null">Cancel</SecondaryButton>
                                    </div>
                                </fieldset>
                            </form>
                            <div v-else class="flex flex-wrap items-center justify-between gap-x-4 gap-y-1">
                                <div class="min-w-0 flex-1 basis-60">
                                    <p class="break-words font-medium text-gray-900">
                                        {{ line.description }}
                                        <span v-if="line.type === 'income'" class="ml-1 rounded bg-green-100 px-2 py-0.5 text-xs font-medium text-green-800">Income</span>
                                        <span v-if="missingBudgetDetails(line)" class="ml-1 whitespace-nowrap rounded bg-amber-100 px-2 py-0.5 text-xs font-medium text-amber-800">{{ missingBudgetDetails(line) }}</span>
                                    </p>
                                    <p class="text-sm text-gray-500">{{ details(line) }}</p>
                                </div>
                                <div class="flex flex-wrap items-center gap-x-4">
                                    <span class="font-semibold tabular-nums text-gray-900">{{ formatCurrency(line.total) }}</span>
                                    <template v-if="can.manageFinances">
                                        <button type="button" :disabled="saving" class="min-h-[44px] text-sm text-brand-600 hover:underline disabled:opacity-50" :aria-label="`Edit ${line.description}`" @click="startEdit(line)">Edit</button>
                                        <button type="button" :disabled="saving" class="min-h-[44px] text-sm text-brand-600 hover:underline disabled:opacity-50" :aria-label="`Duplicate ${line.description}`" @click="duplicate(line)">Duplicate</button>
                                        <button type="button" :disabled="saving" class="min-h-[44px] text-sm text-red-600 hover:underline disabled:opacity-50" :aria-label="`Remove ${line.description}`" @click="removeLine(line)">Remove</button>
                                    </template>
                                </div>
                            </div>
                        </li>
                    </ul>
                </section>
            </div>
        </div>
    </AuthenticatedLayout>
</template>
