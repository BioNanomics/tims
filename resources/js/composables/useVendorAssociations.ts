import { type Ref } from 'vue';
import type { ItemFormVendorAssociation, ItemFormVendorLike } from '@/composables/useItemForm';

type FormWithVendors = {
    vendors: ItemFormVendorAssociation[];
};

/**
 * Add/remove vendor rows and resolve which vendors are still selectable per row.
 */
export function useVendorAssociations<T extends ItemFormVendorLike>(
    form: FormWithVendors,
    localVendors: Ref<T[]>,
) {
    const addVendor = () => {
        form.vendors.push({
            vendor_id: '',
            item_number: '',
            vendor_sku: '',
            pack_size: 1,
            product_link: '',
            preference: '',
        });
    };

    const removeVendor = (index: number) => {
        form.vendors.splice(index, 1);
    };

    const getAvailableVendors = (currentIndex: number) => {
        const selectedVendorIds = form.vendors
            .filter((_, index) => index !== currentIndex)
            .map(v => v.vendor_id)
            .filter(id => id !== '');
        return localVendors.value.filter(v => !selectedVendorIds.includes(v.id));
    };

    const handleVendorCreated = (vendor: T) => {
        localVendors.value.push(vendor);
    };

    return {
        addVendor,
        removeVendor,
        getAvailableVendors,
        handleVendorCreated,
    };
}
