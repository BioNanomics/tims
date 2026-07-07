import { computed, type Ref } from 'vue';
import type { SearchableOption } from '@/Components/SearchableSelect.vue';
import type { TransferCreateItem } from '@/types';

/**
 * Maps location inventory rows to SearchableSelect options (vendor numbers, qty, etc.).
 */
export function useSearchableTransferItems(availableItems: Ref<TransferCreateItem[]>) {
    return computed<SearchableOption[]>(() => {
        return availableItems.value
            .filter(item => {
                const availableQty = item.available_quantity ?? item.quantity_on_hand;
                return availableQty > 0;
            })
            .map(item => {
                const vendorItemNumbers: string[] = [];
                item.vendors?.forEach(v => {
                    if (v.pivot?.item_number) vendorItemNumbers.push(v.pivot.item_number);
                    if (v.pivot?.vendor_sku) vendorItemNumbers.push(v.pivot.vendor_sku);
                });

                return {
                    id: item.id,
                    name: item.name,
                    sku: item.sku,
                    vendor_item_numbers: vendorItemNumbers,
                    quantity_on_hand: item.quantity_on_hand,
                    available_quantity: item.available_quantity,
                    price: item.price,
                    notes: item.notes,
                    consumable: item.consumable,
                    vendors: item.vendors,
                };
            });
    });
}
