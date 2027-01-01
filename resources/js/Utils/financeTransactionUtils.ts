import { formatCurrency, unitPriceInput } from './currencyUtils';

export type TransactionType = 'income' | 'expense' | 'move';

/** What the transaction form holds. Number inputs can be empty while typing. */
export interface TransactionFields {
    type: TransactionType;
    description: string;
    finance_account_id: number | null;
    to_account_id: number | null;
    finance_category_id: number | null;
    quantity: number | string;
    unit_cost: number | string;
    occurred_on: string;
    consumable: boolean;
    /** A trust balance change that already happened, for a move out of the REFINERY account. */
    trust_transaction_id: number | null;
}

export interface FinanceTransaction extends Omit<TransactionFields, 'trust_transaction_id'> {
    id: number;
    amount: number;
    automatic: boolean;
    /** What TIMS recorded it from, when the viewer can open it. */
    source: { label: string; url: string } | null;
    refinery_status: 'pending' | 'approved' | 'rejected' | null;
    editable: boolean;
    deletable: boolean;
}

/**
 * The amount with the sign it has for the account. A returned transfer is a negative expense or
 * income, so it shows the other way round: "+$5.00" for an expense given back.
 */
export function signedAmount({ type, amount }: Pick<FinanceTransaction, 'type' | 'amount'>): string {
    if (type === 'move' || amount === 0) return formatCurrency(Math.abs(amount));
    return ((type === 'income') === amount > 0 ? '+' : '−') + formatCurrency(Math.abs(amount));
}

/** A date as YYYY-MM-DD in the user's own time zone (toISOString() would give the UTC day). */
export function localDate(date: Date = new Date()): string {
    const pad = (n: number) => String(n).padStart(2, '0');
    return `${date.getFullYear()}-${pad(date.getMonth() + 1)}-${pad(date.getDate())}`;
}

export function emptyTransaction(today: string = localDate()): TransactionFields {
    return {
        type: 'expense',
        description: '',
        finance_account_id: null,
        to_account_id: null,
        finance_category_id: null,
        quantity: 1,
        unit_cost: '',
        occurred_on: today,
        consumable: true,
        trust_transaction_id: null,
    };
}

/** After adding one: teams enter many past transactions in a row, so only what differs is cleared. */
export function nextTransaction(added: TransactionFields): TransactionFields {
    return { ...added, description: '', quantity: 1, unit_cost: '', trust_transaction_id: null };
}

/** A saved transaction as form values, to edit it or start a copy from it. */
export function transactionFields(transaction: FinanceTransaction): TransactionFields {
    return {
        type: transaction.type,
        description: transaction.description,
        finance_account_id: transaction.finance_account_id,
        to_account_id: transaction.to_account_id,
        finance_category_id: transaction.finance_category_id,
        quantity: transaction.quantity,
        unit_cost: unitPriceInput(transaction.unit_cost),
        occurred_on: transaction.occurred_on,
        consumable: transaction.consumable,
        trust_transaction_id: null,
    };
}
