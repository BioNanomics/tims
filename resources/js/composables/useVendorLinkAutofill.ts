import { ref, type Ref } from 'vue';
import { parseVendorUrl } from '@/Utils/vendorUrlParser';
import type { ProductData, ScraperResult } from '@/composables/useProductScraper';

type VendorLike = {
    id: number;
    name: string;
    website?: string | null;
    url_product_pattern?: string | null;
};

type VendorAssociationLike = {
    vendor_id: number | '';
    item_number: string;
    vendor_sku: string;
    product_link: string;
};

interface UseVendorLinkAutofillOptions<TVendor extends VendorLike, TVendorAssoc extends VendorAssociationLike> {
    vendors: Ref<TVendor[]>;
    locationId: number;
    debounceMs?: number;
    getVendorAssociation: (index: number) => TVendorAssoc | undefined;
    getProductLink: (index: number) => string | undefined;
    scrapeProduct: (url: string, locationId?: number) => Promise<ScraperResult | null>;
    onScrapedProductData: (data: ProductData) => void;
}

export function useVendorLinkAutofill<
    TVendor extends VendorLike,
    TVendorAssoc extends VendorAssociationLike,
>(options: UseVendorLinkAutofillOptions<TVendor, TVendorAssoc>) {
    const lastProcessedProductLinkByIndex = ref<Record<number, string>>({});
    const linkAutofillDebounceTimers = ref<Record<number, ReturnType<typeof setTimeout>>>({});
    const debounceMs = options.debounceMs ?? 220;

    const autofillFromProductLink = async (index: number, link: string) => {
        const trimmedLink = link.trim();
        if (!trimmedLink.startsWith('http://') && !trimmedLink.startsWith('https://')) {
            return;
        }

        const previousProcessedLink = lastProcessedProductLinkByIndex.value[index];
        const shouldOverwriteAutoFilledValues = !!previousProcessedLink && previousProcessedLink !== trimmedLink;
        lastProcessedProductLinkByIndex.value[index] = trimmedLink;

        const result = parseVendorUrl(trimmedLink, options.vendors.value);
        const vendorAssoc = options.getVendorAssociation(index);
        if (!vendorAssoc) {
            return;
        }

        if (shouldOverwriteAutoFilledValues) {
            // New link: reset vendor-row fields only; keep item-level fields.
            vendorAssoc.vendor_id = '';
            vendorAssoc.item_number = '';
            vendorAssoc.vendor_sku = '';
        }

        if (result.vendor && (shouldOverwriteAutoFilledValues || !vendorAssoc.vendor_id)) {
            vendorAssoc.vendor_id = result.vendor.id;
        }

        if (result.productNumber && (shouldOverwriteAutoFilledValues || !vendorAssoc.item_number)) {
            vendorAssoc.item_number = result.productNumber;
        }

        const productData = await options.scrapeProduct(trimmedLink, options.locationId);
        if (!(productData?.success && productData.data)) {
            return;
        }

        if (productData.data.sku && !result.productNumber && !vendorAssoc.item_number) {
            vendorAssoc.item_number = productData.data.sku;
        }

        options.onScrapedProductData(productData.data);
    };

    const handleProductLinkInput = (index: number) => {
        const existing = linkAutofillDebounceTimers.value[index];
        if (existing) {
            clearTimeout(existing);
        }

        linkAutofillDebounceTimers.value[index] = setTimeout(() => {
            const link = options.getProductLink(index)?.trim();
            if (!link) {
                return;
            }
            void autofillFromProductLink(index, link);
        }, debounceMs);
    };

    return {
        handleProductLinkInput,
    };
}
