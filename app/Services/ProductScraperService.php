<?php

namespace App\Services;

use App\Support\BlockedUrlException;
use App\Support\OutboundUrlGuard;
use App\Support\TooManyRedirectsException;
use GuzzleHttp\Psr7\Uri;
use GuzzleHttp\Psr7\UriResolver;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class ProductScraperService
{
    /**
     * Redirects followed per fetch. Each hop is checked by the guard again.
     */
    private const MAX_REDIRECTS = 5;

    private OutboundUrlGuard $urlGuard;

    public function __construct(?OutboundUrlGuard $urlGuard = null)
    {
        $this->urlGuard = $urlGuard ?? app(OutboundUrlGuard::class);
    }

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

        if ($this->isBigCommerceUrl($url)) {
            return $this->scrapeBigCommerce($url);
        }

        // Try Schema.org JSON-LD as fallback (WooCommerce, Magento, and other platforms)
        return $this->scrapeSchemaOrg($url);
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

        $urlHost = $this->normalizeHostForVendorMatch($urlHost);

        foreach ($vendors as $vendor) {
            if (!$vendor->website) {
                continue;
            }

            $vendorHost = parse_url($vendor->website, PHP_URL_HOST);
            if (!$vendorHost) {
                continue;
            }

            $vendorHost = $this->normalizeHostForVendorMatch($vendorHost);

            if ($urlHost === $vendorHost) {
                return true;
            }
        }

        return false;
    }

    /**
     * Strip leading www. and m. repeatedly so mobile hosts (e.g. m.mcmaster.com)
     * match vendor websites stored as www.example.com (aligned with JS vendorUrlParser).
     */
    protected function normalizeHostForVendorMatch(string $host): string
    {
        $host = strtolower($host);
        $previous = '';
        while ($previous !== $host) {
            $previous = $host;
            $host = preg_replace('/^(www\.|m\.)/', '', $host) ?? '';
        }

        return $host;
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
     * Check if URL is a BigCommerce product URL.
     * Only detects known BigCommerce stores explicitly (e.g., REV Robotics).
     * Updated to prevent false positives with WooCommerce/Magento URLs.
     *
     * @param string $url
     * @return bool
     */
    protected function isBigCommerceUrl(string $url): bool
    {
        $host = parse_url($url, PHP_URL_HOST);
        if (!$host) {
            return false;
        }

        // Only detect known BigCommerce stores explicitly
        // REV Robotics uses BigCommerce
        if (str_contains($host, 'revrobotics.com')) {
            return true;
        }

        // Return false for all other URLs to allow Schema.org fallback
        return false;
    }

    /**
     * Scrape product data from BigCommerce.
     * BigCommerce embeds product data in the HTML as JavaScript variables.
     *
     * @param string $url
     * @return array{success: bool, data: array|null, platform: string|null, error: string|null}
     */
    protected function scrapeBigCommerce(string $url): array
    {
        try {
            // Fetch HTML page with 5-second timeout
            $response = $this->fetch($url);

            if (!$response->successful()) {
                Log::warning('BigCommerce scrape failed', [
                    'url' => $url,
                    'status' => $response->status(),
                ]);

                return [
                    'success' => false,
                    'data' => null,
                    'platform' => 'bigcommerce',
                    'error' => 'Failed to fetch product data from vendor website',
                ];
            }

            $html = $response->body();

            // Extract BCData variable: var BCData = {...};
            // This contains detailed product attributes
            $bcDataPattern = '/var\s+BCData\s*=\s*(\{.*?\});/s';
            if (!preg_match($bcDataPattern, $html, $bcDataMatches)) {
                return [
                    'success' => false,
                    'data' => null,
                    'platform' => 'bigcommerce',
                    'error' => 'Could not find product data in page',
                ];
            }

            $bcDataJson = $bcDataMatches[1];
            $bcData = json_decode($bcDataJson, true);

            if (!$bcData || !isset($bcData['product_attributes'])) {
                return [
                    'success' => false,
                    'data' => null,
                    'platform' => 'bigcommerce',
                    'error' => 'Invalid product data format',
                ];
            }

            // Extract currentProduct variable: var currentProduct = JSON.parse("{...}");
            // This contains the product title
            $currentProductPattern = '/var\s+currentProduct\s*=\s*JSON\.parse\(["\'](\{.*?\})["\']\);/s';
            $title = null;
            if (preg_match($currentProductPattern, $html, $currentProductMatches)) {
                $currentProductJson = stripslashes($currentProductMatches[1]);
                $currentProduct = json_decode($currentProductJson, true);
                $title = $currentProduct['title'] ?? null;
            }

            $attrs = $bcData['product_attributes'];

            return [
                'success' => true,
                'platform' => 'bigcommerce',
                'error' => null,
                'data' => [
                    'name' => $title,
                    'price' => $attrs['price']['without_tax']['value'] ?? null,
                    'description' => null, // BigCommerce doesn't expose description in BCData
                    'sku' => $attrs['sku'] ?? null,
                    'tags' => [], // BigCommerce doesn't expose tags in BCData
                    'product_type' => null,
                    'vendor' => null,
                    'variants' => [],
                    'options' => [],
                ],
            ];
        } catch (BlockedUrlException $e) {
            // The link, or a redirect it led to, points to an internal address.
            return $this->blockedResult($e, $url, 'bigcommerce');
        } catch (TooManyRedirectsException $e) {
            return [
                'success' => false,
                'data' => null,
                'platform' => 'bigcommerce',
                'error' => 'The vendor website redirected too many times.',
            ];
        } catch (\Illuminate\Http\Client\ConnectionException $e) {
            Log::warning('BigCommerce scrape timeout', [
                'url' => $url,
                'error' => $e->getMessage(),
            ]);

            return [
                'success' => false,
                'data' => null,
                'platform' => 'bigcommerce',
                'error' => 'Request timed out. Please try again.',
            ];
        } catch (\Exception $e) {
            Log::error('BigCommerce scrape error', [
                'url' => $url,
                'error' => $e->getMessage(),
            ]);

            return [
                'success' => false,
                'data' => null,
                'platform' => 'bigcommerce',
                'error' => 'An error occurred while fetching product data',
            ];
        }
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
            // Extract variant ID from URL query parameter before removing it
            $variantId = null;
            $parsedUrl = parse_url($url);
            if (isset($parsedUrl['query'])) {
                parse_str($parsedUrl['query'], $queryParams);
                if (isset($queryParams['variant'])) {
                    $variantId = (int) $queryParams['variant'];
                }
            }

            // Remove query parameters and append .json
            $jsonUrl = preg_replace('/\?.*$/', '', $url) . '.json';

            // Fetch product data with 5-second timeout
            $response = $this->fetch($jsonUrl);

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

            // Extract variant data for custom field mapping
            $variants = [];
            if (isset($product['variants']) && is_array($product['variants'])) {
                foreach ($product['variants'] as $variant) {
                    $variants[] = [
                        'id' => $variant['id'] ?? null,
                        'title' => $variant['title'] ?? null,
                        'price' => isset($variant['price']) ? (float) $variant['price'] : null,
                        'sku' => $variant['sku'] ?? null,
                        'weight' => isset($variant['weight']) ? (float) $variant['weight'] : null,
                        'weight_unit' => $variant['weight_unit'] ?? null,
                        'option1' => $variant['option1'] ?? null,
                        'option2' => $variant['option2'] ?? null,
                        'option3' => $variant['option3'] ?? null,
                    ];
                }
            }

            // Extract product options (e.g., Color, Size)
            $options = [];
            if (isset($product['options']) && is_array($product['options'])) {
                foreach ($product['options'] as $option) {
                    $options[] = [
                        'name' => $option['name'] ?? null,
                        'values' => $option['values'] ?? [],
                    ];
                }
            }

            // Determine which variant to use for default price and SKU
            $defaultVariant = null;
            $selectedVariantTitle = null;
            if ($variantId && isset($product['variants']) && is_array($product['variants'])) {
                // Find the variant matching the URL parameter
                foreach ($product['variants'] as $variant) {
                    if (isset($variant['id']) && (int) $variant['id'] === $variantId) {
                        $defaultVariant = $variant;
                        $selectedVariantTitle = $variant['title'] ?? null;
                        break;
                    }
                }
            }

            // Fall back to first variant if no match or no variant parameter
            if (!$defaultVariant && isset($product['variants'][0])) {
                $defaultVariant = $product['variants'][0];
            }

            return [
                'success' => true,
                'platform' => 'shopify',
                'error' => null,
                'data' => [
                    'name' => $product['title'] ?? null,
                    'price' => isset($defaultVariant['price'])
                        ? (float) $defaultVariant['price']
                        : null,
                    'description' => isset($product['body_html'])
                        ? strip_tags($product['body_html'])
                        : null,
                    'sku' => $defaultVariant['sku'] ?? null,
                    'tags' => $product['tags'] ?? [],
                    'product_type' => $product['product_type'] ?? null,
                    'vendor' => $product['vendor'] ?? null,
                    'variants' => $variants,
                    'options' => $options,
                    'selected_variant_title' => $selectedVariantTitle,
                ],
            ];
        } catch (BlockedUrlException $e) {
            // The link, or a redirect it led to, points to an internal address.
            return $this->blockedResult($e, $url, 'shopify');
        } catch (TooManyRedirectsException $e) {
            return [
                'success' => false,
                'data' => null,
                'platform' => 'shopify',
                'error' => 'The vendor website redirected too many times.',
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

    /**
     * Scrape product data from Schema.org JSON-LD structured data.
     * This works for WooCommerce, Magento, and many other platforms that embed
     * Schema.org Product data in their HTML for SEO purposes.
     *
     * @param string $url
     * @return array{success: bool, data: array|null, platform: string|null, error: string|null}
     */
    protected function scrapeSchemaOrg(string $url): array
    {
        try {
            // Fetch HTML page with 5-second timeout
            $response = $this->fetch($url);

            if (!$response->successful()) {
                Log::warning('Schema.org scrape failed', [
                    'url' => $url,
                    'status' => $response->status(),
                ]);

                return [
                    'success' => false,
                    'data' => null,
                    'platform' => 'schema.org',
                    'error' => 'Failed to fetch product data from vendor website',
                ];
            }

            $html = $response->body();

            // Extract all <script type="application/ld+json"> tags
            $pattern = '/<script[^>]*type=["\']application\/ld\+json["\'][^>]*>(.*?)<\/script>/is';
            if (!preg_match_all($pattern, $html, $matches)) {
                return [
                    'success' => false,
                    'data' => null,
                    'platform' => 'schema.org',
                    'error' => 'Could not find Schema.org structured data in page',
                ];
            }

            // Find the Product schema
            $productData = null;
            foreach ($matches[1] as $jsonLd) {
                $data = json_decode(trim($jsonLd), true);
                if (!$data) {
                    continue;
                }

                // Handle both single objects and arrays of objects
                $items = isset($data['@graph']) ? $data['@graph'] : [$data];

                foreach ($items as $item) {
                    if (isset($item['@type']) && $item['@type'] === 'Product') {
                        $productData = $item;
                        break 2;
                    }
                }
            }

            if (!$productData) {
                return [
                    'success' => false,
                    'data' => null,
                    'platform' => 'schema.org',
                    'error' => 'Could not find Product schema in structured data',
                ];
            }

            // Extract product information from Schema.org format
            $name = $productData['name'] ?? null;
            $sku = $productData['sku'] ?? null;
            $description = $productData['description'] ?? null;

            // Extract price from offers
            $price = null;
            if (isset($productData['offers'])) {
                $offers = $productData['offers'];

                // Handle single offer object
                if (isset($offers['@type']) && $offers['@type'] === 'Offer') {
                    $price = isset($offers['price']) ? (float) $offers['price'] : null;
                }
                // Handle array of offers
                elseif (is_array($offers) && isset($offers[0]['price'])) {
                    $price = (float) $offers[0]['price'];
                }
            }

            // Validate required fields
            if (!$name || !$sku) {
                return [
                    'success' => false,
                    'data' => null,
                    'platform' => 'schema.org',
                    'error' => 'Missing required product information (name or SKU)',
                ];
            }

            return [
                'success' => true,
                'platform' => 'schema.org',
                'error' => null,
                'data' => [
                    'name' => $name,
                    'price' => $price,
                    'description' => $description,
                    'sku' => $sku,
                    'tags' => [], // Schema.org doesn't typically include tags
                    'product_type' => null,
                    'vendor' => null,
                    'variants' => [],
                    'options' => [],
                ],
            ];
        } catch (BlockedUrlException $e) {
            // The link, or a redirect it led to, points to an internal address.
            return $this->blockedResult($e, $url, 'schema.org');
        } catch (TooManyRedirectsException $e) {
            return [
                'success' => false,
                'data' => null,
                'platform' => 'schema.org',
                'error' => 'The vendor website redirected too many times.',
            ];
        } catch (\Illuminate\Http\Client\ConnectionException $e) {
            Log::warning('Schema.org scrape timeout', [
                'url' => $url,
                'error' => $e->getMessage(),
            ]);

            return [
                'success' => false,
                'data' => null,
                'platform' => 'schema.org',
                'error' => 'Request timed out. Please try again.',
            ];
        } catch (\Exception $e) {
            Log::error('Schema.org scrape error', [
                'url' => $url,
                'error' => $e->getMessage(),
            ]);

            return [
                'success' => false,
                'data' => null,
                'platform' => 'schema.org',
                'error' => 'An error occurred while fetching product data',
            ];
        }
    }

    /**
     * GET a URL without letting it reach an internal address.
     *
     * Every hop, the first included, is checked by OutboundUrlGuard, and the connection is
     * pinned to the address that was checked (CURLOPT_RESOLVE), so a second DNS answer cannot
     * swap in an internal one. Redirects are followed by hand: Guzzle's automatic redirects
     * would skip the check.
     *
     * @throws BlockedUrlException
     * @throws TooManyRedirectsException
     */
    protected function fetch(string $url): Response
    {
        // The pin is a curl option. Without ext-curl Guzzle falls back to its stream handler and
        // silently ignores it, which would reopen DNS rebinding, so refuse to fetch at all.
        if (!extension_loaded('curl')) {
            throw new \RuntimeException('The curl extension is required to fetch product pages safely.');
        }

        for ($hop = 0; $hop <= self::MAX_REDIRECTS; $hop++) {
            $target = $this->urlGuard->check($url);

            $response = $this->send($url, $target, '1.1');
            if ($response->status() === 429 && self::supportsHttp2()) {
                $response = $this->send($url, $target, '2.0');
            }

            $location = $response->header('Location');
            if (!$response->redirect() || $location === '') {
                return $response;
            }

            $url = (string) UriResolver::resolve(new Uri($url), new Uri($location));
        }

        throw new TooManyRedirectsException('Too many redirects.');
    }

    /**
     * One request, pinned to the address that was checked.
     *
     * Shopify's 429s depend on the HTTP version as well as on who is asking. In December 2026
     * tests of a few stores, HTTP/2 did better than HTTP/1.1 on some machines and worse on others,
     * and neither always worked. So fetch() starts with HTTP/1.1 and tries a 429 once over HTTP/2.
     *
     * @param array{host: string, port: int, ip: string} $target
     */
    private function send(string $url, array $target, string $httpVersion): Response
    {
        return Http::timeout(5)
            ->withHeaders([
                'User-Agent' => 'Mozilla/5.0 (compatible; TIMS/1.0)',
            ])
            ->withOptions([
                'allow_redirects' => false,
                'version' => $httpVersion,
                'curl' => [
                    CURLOPT_RESOLVE => [self::curlResolveEntry($target)],
                ],
            ])
            ->get($url);
    }

    /** Guzzle refuses HTTP/2 when libcurl is built without it. */
    private static function supportsHttp2(): bool
    {
        return (curl_version()['features'] & CURL_VERSION_HTTP2) !== 0;
    }

    /**
     * @param array{host: string, port: int, ip: string} $target
     */
    private static function curlResolveEntry(array $target): string
    {
        $ip = str_contains($target['ip'], ':') ? '[' . $target['ip'] . ']' : $target['ip'];

        return "{$target['host']}:{$target['port']}:{$ip}";
    }

    /**
     * @return array{success: false, data: null, platform: string|null, error: string, blocked: true}
     */
    private function blockedResult(BlockedUrlException $e, string $url, ?string $platform): array
    {
        Log::warning('Product scrape blocked: URL not allowed', [
            'url' => $url,
            'reason' => $e->getMessage(),
        ]);

        return [
            'success' => false,
            'data' => null,
            'platform' => $platform,
            'error' => 'This link can\'t be fetched: ' . $e->getMessage(),
            'blocked' => true,
        ];
    }
}
