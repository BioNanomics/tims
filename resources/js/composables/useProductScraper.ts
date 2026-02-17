/**
 * Product Scraper Composable
 * 
 * Provides functionality to scrape product information from vendor URLs.
 * Integrates with the backend API to fetch product data (name, price, description).
 */

import { ref } from 'vue';
import axios from 'axios';

export interface ProductVariant {
    id: number | null;
    title: string | null;
    price: number | null;
    sku: string | null;
    weight: number | null;
    weight_unit: string | null;
    option1: string | null;
    option2: string | null;
    option3: string | null;
}

export interface ProductOption {
    name: string | null;
    values: string[];
}

export interface ProductData {
    name: string | null;
    price: number | null;
    description: string | null;
    sku: string | null;
    tags?: string[];
    product_type?: string | null;
    vendor?: string | null;
    variants?: ProductVariant[];
    options?: ProductOption[];
    selected_variant_title?: string | null;
}

export interface ScraperResult {
    success: boolean;
    data: ProductData | null;
    platform: string | null;
    error: string | null;
}

/**
 * Composable for scraping product information from URLs
 */
export function useProductScraper() {
    const loading = ref(false);
    const error = ref<string | null>(null);

    /**
     * Scrape product information from a URL
     *
     * @param url The product URL to scrape
     * @param locationId The location ID to get vendors from
     * @returns Promise<ScraperResult | null>
     */
    const scrapeProduct = async (url: string, locationId?: number): Promise<ScraperResult | null> => {
        loading.value = true;
        error.value = null;

        try {
            const response = await axios.post<ScraperResult>('/api/scrape-product', {
                url,
                location_id: locationId
            });
            return response.data;
        } catch (err: any) {
            // Extract error message from response if available
            if (err.response?.data?.error) {
                error.value = err.response.data.error;
            } else if (err.response?.status === 429) {
                error.value = 'Too many requests. Please wait a moment and try again.';
            } else {
                error.value = 'Failed to fetch product information. Please try again.';
            }
            return null;
        } finally {
            loading.value = false;
        }
    };

    return {
        scrapeProduct,
        loading,
        error,
    };
}

