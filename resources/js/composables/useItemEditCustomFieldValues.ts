import { decimalToFraction } from '@/Utils/fractionUtils';

/** Subset of CustomFieldInput’s definition; kept here so this .ts file does not import types from .vue SFCs. */
type CustomFieldDefLike = {
    name: string;
    type: 'text' | 'number' | 'select' | 'multiselect' | 'date' | 'boolean';
};

type CategoryWithFieldDefs = {
    custom_fields: CustomFieldDefLike[] | null;
};

/**
 * Normalize boolean custom field values from the server (matches backend logic).
 */
export function parseBooleanValue(value: unknown): boolean {
    if (typeof value === 'boolean') {
        return value;
    }
    if (value === null || value === undefined) {
        return false;
    }
    if (typeof value === 'string') {
        const lower = value.toLowerCase().trim();
        const falseValues = ['false', '0', 'no', 'n', ''];
        return !falseValues.includes(lower);
    }
    if (typeof value === 'number') {
        return value !== 0;
    }
    return !!value;
}

/**
 * Map persisted custom_field_values into form state (multiselect strings, number fractions, booleans).
 */
export function transformItemCustomFieldValuesForForm(
    categories: CategoryWithFieldDefs[],
    rawValues: Record<string, unknown> | null | undefined,
): Record<string, any> {
    const values = rawValues || {};
    const transformed: Record<string, any> = {};

    const allCustomFields = new Map<string, CustomFieldDefLike>();
    categories.forEach(cat => {
        if (cat.custom_fields && Array.isArray(cat.custom_fields)) {
            cat.custom_fields.forEach(field => {
                allCustomFields.set(field.name, field);
            });
        }
    });

    Object.entries(values).forEach(([key, value]) => {
        const fieldDef = allCustomFields.get(key);
        if (fieldDef?.type === 'multiselect' && typeof value === 'string') {
            transformed[key] = value.split(',').map(v => v.trim()).filter(v => v !== '');
        } else if (fieldDef?.type === 'number' && typeof value === 'number') {
            transformed[key] = decimalToFraction(value);
        } else if (fieldDef?.type === 'boolean') {
            transformed[key] = parseBooleanValue(value);
        } else {
            transformed[key] = value;
        }
    });

    return transformed;
}
