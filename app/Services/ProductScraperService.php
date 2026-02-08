<?php

namespace App\Services;

use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class ProductScraperService
{
    /**
     * Scrape product information from a URL.
     *
     * @param string $url The product URL to scrape
     * @param array $vendors Array of vendor models to validate against
     * @return array{success: bool, data: array|null, platform: string|null, error: string|null}
     */
    public function scrapeProduct(string $url, array $vendors): array
    {
        // Validate URL format
        if (!filter_var($url, FILTER_VALIDATE_URL)) {
            return [
                'success' => false,
                'data' => null,
                'platform' => null,
                'error' => 'Invalid URL format',
            ];
        }

        // Validate URL against vendor whitelist
        if (!$this->isVendorWhitelisted($url, $vendors)) {
            return [
                'success' => false,
                'data' => null,
                'platform' => null,
                'error' => 'URL does not match any vendor in the database',
            ];
        }

        // Detect platform and scrape
        if ($this->isShopifyUrl($url)) {
            return $this->scrapeShopify($url);
        }

        return [
            'success' => false,
            'data' => null,
            'platform' => null,
            'error' => 'Unsupported vendor platform. Only Shopify is currently supported.',
        ];
    }

    /**
     * Check if URL matches any vendor's website in the database.
     *
     * @param string $url The URL to check
     * @param array $vendors Array of vendor models
     * @return bool
     */
    protected function isVendorWhitelisted(string $url, array $vendors): bool
    {
        $urlHost = parse_url($url, PHP_URL_HOST);
        if (!$urlHost) {
            return false;
        }

        // Normalize host (remove www.)
        $urlHost = preg_replace('/^www\./', '', strtolower($urlHost));

        foreach ($vendors as $vendor) {
            if (!$vendor->website) {
                continue;
            }

            $vendorHost = parse_url($vendor->website, PHP_URL_HOST);
            if (!$vendorHost) {
                continue;
            }

            // Normalize vendor host (remove www.)
            $vendorHost = preg_replace('/^www\./', '', strtolower($vendorHost));

            if ($urlHost === $vendorHost) {
                return true;
            }
        }

        return false;
    }

    /**
     * Check if URL is a Shopify product URL.
     *
     * @param string $url
     * @return bool
     */
    protected function isShopifyUrl(string $url): bool
    {
        return str_contains($url, '/products/');
    }

    /**
     * Scrape product data from Shopify.
     *
     * @param string $url
     * @return array{success: bool, data: array|null, platform: string|null, error: string|null}
     */
    protected function scrapeShopify(string $url): array
    {
        try {
            // Remove query parameters and append .json
            $jsonUrl = preg_replace('/\?.*$/', '', $url) . '.json';

            // Fetch product data with 5-second timeout
            $response = Http::timeout(5)
                ->withHeaders([
                    'User-Agent' => 'Mozilla/5.0 (compatible; TIMS/1.0)',
                ])
                ->get($jsonUrl);

            if (!$response->successful()) {
                Log::warning('Shopify scrape failed', [
                    'url' => $url,
                    'status' => $response->status(),
                ]);

                return [
                    'success' => false,
                    'data' => null,
                    'platform' => 'shopify',
                    'error' => 'Failed to fetch product data from vendor website',
                ];
            }

            $data = $response->json();

            if (!isset($data['product'])) {
                return [
                    'success' => false,
                    'data' => null,
                    'platform' => 'shopify',
                    'error' => 'Invalid product data received',
                ];
            }

            $product = $data['product'];

            return [
                'success' => true,
                'platform' => 'shopify',
                'error' => null,
                'data' => [
                    'name' => $product['title'] ?? null,
                    'price' => isset($product['variants'][0]['price'])
                        ? (float) $product['variants'][0]['price']
                        : null,
                    'description' => isset($product['body_html'])
                        ? strip_tags($product['body_html'])
                        : null,
                    'sku' => $product['variants'][0]['sku'] ?? null,
                ],
            ];
        } catch (\Illuminate\Http\Client\ConnectionException $e) {
            Log::warning('Shopify scrape timeout', [
                'url' => $url,
                'error' => $e->getMessage(),
            ]);

            return [
                'success' => false,
                'data' => null,
                'platform' => 'shopify',
                'error' => 'Request timed out. Please try again.',
            ];
        } catch (\Exception $e) {
            Log::error('Shopify scrape error', [
                'url' => $url,
                'error' => $e->getMessage(),
            ]);

            return [
                'success' => false,
                'data' => null,
                'platform' => 'shopify',
                'error' => 'An error occurred while fetching product data',
            ];
        }
    }
}

