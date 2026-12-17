import { computed, ref, watch, type ComputedRef, type Ref } from 'vue';
import type { CustomFieldDefinition } from '@/Components/CustomFieldInput.vue';
import { useProductScraper, type ProductData } from '@/composables/useProductScraper';
import { useVendorLinkAutofill } from '@/composables/useVendorLinkAutofill';

type CustomFieldLike = {
    name: string;
    type: 'text' | 'number' | 'select' | 'multiselect' | 'date' | 'boolean';
    required: boolean;
    options: string[];
    sort_order?: number;
};

export type ItemFormCategoryLike = {
    id: number;
    name: string;
    custom_fields: CustomFieldLike[] | null;
};

export type ItemFormVendorLike = {
    id: number;
    name: string;
    is_global: boolean;
    website?: string | null;
};

export type ItemFormVendorAssociation = {
    vendor_id: number | '';
    item_number: string;
    vendor_sku: string;
    /** Units per vendor pack; 1 means sold individually. */
    pack_size: number | string;
    product_link: string;
    /** Inertia form may infer this as `string`; runtime validates allowed values. */
    preference: string;
};

export type ItemFormShape = {
    name: string;
    price: string | number | '';
    cost: string | number | '';
    category_ids: number[];
    custom_field_values: Record<string, unknown>;
    vendors: ItemFormVendorAssociation[];
};

/**
 * Merged custom field definitions from all selected categories (same logic as legacy Create/Edit pages).
 */
export function useMergedCustomFields(
    categories: Ref<ItemFormCategoryLike[]>,
    categoryIds: Ref<number[]>,
): ComputedRef<CustomFieldDefinition[]> {
    return computed(() => {
        const fieldsMap = new Map<string, CustomFieldDefinition>();
        let fieldIndex = 0;

        categories.value
            .filter(cat => categoryIds.value.includes(cat.id))
            .forEach(cat => {
                if (cat.custom_fields && Array.isArray(cat.custom_fields)) {
                    cat.custom_fields.forEach(field => {
                        const existing = fieldsMap.get(field.name);
                        const effectiveSortOrder = field.sort_order ?? fieldIndex * 10;
                        if (existing) {
                            fieldsMap.set(field.name, {
                                ...existing,
                                required: existing.required || field.required,
                                options: [...new Set([...(existing.options || []), ...(field.options || [])])],
                                sort_order: Math.min(existing.sort_order ?? 9999, effectiveSortOrder),
                                categoryName: existing.categoryName + ', ' + cat.name,
                            });
                        } else {
                            fieldsMap.set(field.name, {
                                ...field,
                                sort_order: effectiveSortOrder,
                                categoryName: cat.name,
                            });
                        }
                        fieldIndex++;
                    });
                }
            });

        return Array.from(fieldsMap.values()).sort((a, b) => {
            const orderA = a.sort_order ?? 9999;
            const orderB = b.sort_order ?? 9999;
            if (orderA !== orderB) return orderA - orderB;
            return a.name.localeCompare(b.name);
        });
    });
}

/**
 * Map scraped product data to custom field values (does not mutate form).
 */
export function mapScrapedDataToCustomFields(
    productData: ProductData,
    customFields: CustomFieldDefinition[],
    existingCustomFieldValues: Record<string, unknown>,
): Record<string, unknown> {
    const mappedValues: Record<string, unknown> = {};

    const searchableData: Record<string, unknown> = {
        ...productData,
    };

    if (productData.tags && Array.isArray(productData.tags)) {
        productData.tags.forEach(tag => {
            const tagLower = tag.toLowerCase();
            searchableData[tagLower] = tag;
        });
    }

    if (productData.options && Array.isArray(productData.options)) {
        productData.options.forEach(option => {
            if (option.name && option.values) {
                searchableData[option.name.toLowerCase()] = option.values;
            }
        });
    }

    if (productData.variants && productData.variants.length > 0) {
        const firstVariant = productData.variants[0];
        if (firstVariant.weight !== null) {
            searchableData['weight'] = firstVariant.weight;
            searchableData['weight_unit'] = firstVariant.weight_unit;
        }
    }

    for (const field of customFields) {
        if (existingCustomFieldValues[field.name]) continue;

        const fieldNameLower = field.name.toLowerCase();
        let value: unknown = null;

        switch (field.type) {
            case 'text':
                for (const [key, val] of Object.entries(searchableData)) {
                    if (key.includes(fieldNameLower) || fieldNameLower.includes(key)) {
                        if (typeof val === 'string') {
                            value = val;
                            break;
                        }
                    }
                }
                break;

            case 'number':
                for (const [key, val] of Object.entries(searchableData)) {
                    if (key.includes(fieldNameLower) || fieldNameLower.includes(key)) {
                        if (typeof val === 'number') {
                            value = val;
                            break;
                        } else if (typeof val === 'string') {
                            const match = val.match(/(\d+\.?\d*)/);
                            if (match) {
                                value = parseFloat(match[1]);
                                break;
                            }
                        }
                    }
                }
                break;

            case 'select':
                if (field.options && field.options.length > 0) {
                    for (const [key, val] of Object.entries(searchableData)) {
                        if (key.includes(fieldNameLower) || fieldNameLower.includes(key)) {
                            if (typeof val === 'string') {
                                const matchedOption = field.options.find(
                                    opt => opt.toLowerCase() === val.toLowerCase(),
                                );
                                if (matchedOption) {
                                    value = matchedOption;
                                    break;
                                }
                            } else if (Array.isArray(val)) {
                                const matchedOption = field.options.find(opt =>
                                    val.some(v => opt.toLowerCase() === (v as string).toLowerCase()),
                                );
                                if (matchedOption) {
                                    value = matchedOption;
                                    break;
                                }
                            }
                        }
                    }
                }
                break;

            case 'multiselect':
                if (field.options && field.options.length > 0) {
                    const matchedOptions: string[] = [];
                    for (const [key, val] of Object.entries(searchableData)) {
                        if (key.includes(fieldNameLower) || fieldNameLower.includes(key)) {
                            if (Array.isArray(val)) {
                                val.forEach(v => {
                                    const matchedOption = field.options!.find(
                                        opt => opt.toLowerCase() === (v as string).toLowerCase(),
                                    );
                                    if (matchedOption && !matchedOptions.includes(matchedOption)) {
                                        matchedOptions.push(matchedOption);
                                    }
                                });
                            }
                        }
                    }
                    if (matchedOptions.length > 0) {
                        value = matchedOptions;
                    }
                }
                break;

            case 'boolean':
                for (const [key, val] of Object.entries(searchableData)) {
                    if (key.includes(fieldNameLower) || fieldNameLower.includes(key)) {
                        if (typeof val === 'boolean') {
                            value = val;
                            break;
                        } else if (typeof val === 'string') {
                            const valLower = val.toLowerCase();
                            if (['yes', 'true', '1', 'on'].includes(valLower)) {
                                value = true;
                                break;
                            } else if (['no', 'false', '0', 'off'].includes(valLower)) {
                                value = false;
                                break;
                            }
                        }
                        if (
                            productData.tags &&
                            productData.tags.some(tag => tag.toLowerCase().includes(fieldNameLower))
                        ) {
                            value = true;
                            break;
                        }
                    }
                }
                break;
        }

        if (value !== null) {
            mappedValues[field.name] = value;
        }
    }

    return mappedValues;
}

type UseItemFormScrapeOptions = {
    form: ItemFormShape;
    categories: Ref<ItemFormCategoryLike[]>;
    localVendors: Ref<ItemFormVendorLike[]>;
    locationId: number;
};

/**
 * Product-link autofill, merged custom fields, and watchers for scrape → custom field mapping.
 */
export function useItemFormScrapeAndCustomFields(options: UseItemFormScrapeOptions) {
    const { form, categories, localVendors, locationId } = options;

    const categoryIds = computed(() => form.category_ids);
    const mergedCustomFields = useMergedCustomFields(categories, categoryIds);

    const lastScrapedData = ref<ProductData | null>(null);
    const { scrapeProduct, loading: scrapingProduct } = useProductScraper();

    const { handleProductLinkInput } = useVendorLinkAutofill({
        vendors: localVendors,
        locationId,
        getVendorAssociation: index => form.vendors[index],
        getProductLink: index => form.vendors[index]?.product_link,
        scrapeProduct,
        onScrapedProductData: data => {
            lastScrapedData.value = data;

            if (data.name && !form.name) {
                if (data.selected_variant_title) {
                    form.name = `${data.name} (${data.selected_variant_title})`;
                } else {
                    form.name = data.name;
                }
            }

            if (data.price !== null && !form.price) {
                form.price = data.price.toString();
            }
            if (data.price !== null && !form.cost) {
                form.cost = data.price.toString();
            }

            if (mergedCustomFields.value.length > 0) {
                const mappedValues = mapScrapedDataToCustomFields(
                    data,
                    mergedCustomFields.value,
                    form.custom_field_values,
                );
                Object.assign(form.custom_field_values, mappedValues);
            }
        },
    });

    watch(
        mergedCustomFields,
        fields => {
            fields.forEach(field => {
                if (field.type === 'boolean' && form.custom_field_values[field.name] === undefined) {
                    form.custom_field_values[field.name] = false;
                }
            });
        },
        { immediate: true, deep: true },
    );

    watch(
        () => form.category_ids,
        () => {
            if (lastScrapedData.value && mergedCustomFields.value.length > 0) {
                const mappedValues = mapScrapedDataToCustomFields(
                    lastScrapedData.value,
                    mergedCustomFields.value,
                    form.custom_field_values,
                );
                for (const [key, value] of Object.entries(mappedValues)) {
                    if (!form.custom_field_values[key]) {
                        form.custom_field_values[key] = value;
                    }
                }
            }
        },
        { deep: true },
    );

    return {
        mergedCustomFields,
        lastScrapedData,
        scrapingProduct,
        handleProductLinkInput,
    };
}
