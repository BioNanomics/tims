import { describe, it, expect } from 'vitest';
import { budgetLineFields, budgetLineTotal, emptyBudgetLine, missingBudgetDetails, nextBudgetLine, type BudgetLine } from './budgetUtils';

const line: BudgetLine = {
    id: 7,
    type: 'expense',
    description: 'Driver station laptop',
    finance_category_id: 3,
    finance_account_id: 2,
    quantity: 2,
    unit_cost: '450.0000',
    expected_on: '2026-11-03',
    consumable: false,
    total: 900,
};

describe('budgetLineTotal', () => {
    it('multiplies and rounds to the cent', () => {
        expect(budgetLineTotal(2, '450.00')).toBe(900);
        expect(budgetLineTotal(3, 0.055)).toBe(0.17);
        expect(budgetLineTotal(1, 1.005)).toBe(1.01);
        expect(budgetLineTotal(5, 0)).toBe(0);
    });

    it('is empty until both are filled in', () => {
        expect(budgetLineTotal('', 5)).toBeNull();
        expect(budgetLineTotal(1, '')).toBeNull();
    });
});

describe('missingBudgetDetails', () => {
    it('names what a line is missing', () => {
        expect(missingBudgetDetails(line)).toBeNull();
        expect(missingBudgetDetails({ ...line, expected_on: null })).toBe('No date');
        expect(missingBudgetDetails({ ...line, finance_account_id: null })).toBe('No account');
        expect(missingBudgetDetails({ ...line, expected_on: null, finance_account_id: null })).toBe('No date or account');
    });
});

describe('nextBudgetLine', () => {
    it('keeps the category, account, date, type and durability, and clears the rest', () => {
        expect(nextBudgetLine(budgetLineFields(line))).toEqual({
            type: 'expense',
            description: '',
            finance_category_id: 3,
            finance_account_id: 2,
            quantity: 1,
            unit_cost: '',
            expected_on: '2026-11-03',
            consumable: false,
        });
    });
});

describe('budgetLineFields', () => {
    it('copies a line without its id or total', () => {
        const fields = budgetLineFields(line);
        expect(fields).toMatchObject({ description: 'Driver station laptop', quantity: 2, unit_cost: '450.00' });
        expect(Object.keys(fields).sort()).toEqual(Object.keys(emptyBudgetLine()).sort());
    });
});
