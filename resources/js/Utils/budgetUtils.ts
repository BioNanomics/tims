import { roundToCents, unitPriceInput } from './currencyUtils';

export interface BudgetLine {
    id: number;
    type: 'income' | 'expense';
    description: string;
    finance_category_id: number;
    finance_account_id: number | null;
    quantity: number;
    unit_cost: string | number;
    expected_on: string | null;
    consumable: boolean;
    total: number;
}

/** What the budget line form holds. Number inputs can be empty while typing. */
export interface BudgetLineFields {
    type: 'income' | 'expense';
    description: string;
    finance_category_id: number | null;
    finance_account_id: number | null;
    quantity: number | string;
    unit_cost: number | string;
    expected_on: string | null;
    consumable: boolean;
}

export function emptyBudgetLine(): BudgetLineFields {
    return {
        type: 'expense',
        description: '',
        finance_category_id: null,
        finance_account_id: null,
        quantity: 1,
        unit_cost: '',
        expected_on: null,
        consumable: true,
    };
}

/** After adding a line: teams enter many alike in a row, so only what differs is cleared. */
export function nextBudgetLine(added: BudgetLineFields): BudgetLineFields {
    return { ...added, description: '', quantity: 1, unit_cost: '' };
}

/** A saved line as form values, to edit it or start a copy from it. */
export function budgetLineFields(line: BudgetLine): BudgetLineFields {
    const { id, total, ...fields } = line;
    return { ...fields, unit_cost: unitPriceInput(line.unit_cost) };
}

/** What a line still needs, for its flag. Null when it has both a date and an account. */
export function missingBudgetDetails(line: Pick<BudgetLine, 'expected_on' | 'finance_account_id'>): string | null {
    const missing = [line.expected_on ? null : 'date', line.finance_account_id ? null : 'account'].filter(Boolean);
    return missing.length ? `No ${missing.join(' or ')}` : null;
}

/** Quantity × unit cost to the cent, as the server works it out. Null until both are filled in. */
export function budgetLineTotal(quantity: number | string, unitCost: number | string): number | null {
    if (quantity === '' || unitCost === '') return null;
    const total = Number(quantity) * Number(unitCost);
    return Number.isFinite(total) ? roundToCents(total) : null;
}
