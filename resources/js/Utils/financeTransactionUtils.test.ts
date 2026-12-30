import { describe, it, expect } from 'vitest';
import { emptyTransaction, localDate, nextTransaction, transactionFields, type FinanceTransaction } from './financeTransactionUtils';

const saved: FinanceTransaction = {
    id: 4,
    type: 'expense',
    description: 'Registration',
    finance_account_id: 2,
    to_account_id: null,
    finance_category_id: 3,
    quantity: 2,
    unit_cost: '450.0000',
    amount: 900,
    occurred_on: '2026-10-02',
    consumable: true,
    automatic: false,
    refinery_status: null,
    editable: true,
    deletable: true,
};

describe('localDate', () => {
    it('is the local calendar day, even late in the evening', () => {
        expect(localDate(new Date(2026, 8, 5, 23, 59))).toBe('2026-09-05');
    });
});

describe('nextTransaction', () => {
    it('keeps the type, account, category and date, and clears the rest', () => {
        const next = nextTransaction({ ...transactionFields(saved), trust_transaction_id: 9 });
        expect(next).toEqual({ ...transactionFields(saved), description: '', quantity: 1, unit_cost: '', trust_transaction_id: null });
        expect(next).toMatchObject({ type: 'expense', finance_account_id: 2, finance_category_id: 3, occurred_on: '2026-10-02' });
    });
});

describe('transactionFields', () => {
    it('copies only what the form holds', () => {
        const fields = transactionFields(saved);
        expect(Object.keys(fields).sort()).toEqual(Object.keys(emptyTransaction()).sort());
        expect(fields.unit_cost).toBe('450.00');
    });
});
