<?php

namespace App\Services;

use App\Models\Location;
use App\Models\Vendor;
use App\Support\Http2;
use App\Support\PackOrder;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class VendorCartLinkService
{
    private const REQUEST_TIMEOUT = 5;

    private const USER_AGENT = 'Mozilla/5.0 (compatible; TIMS/1.0)';

    /**
     * Build a "send to cart" link (Shopify) or set of links (BigCommerce) for every
     * shopping list item a location has queued for a given vendor, detecting the
     * vendor's storefront platform live.
     *
     * Vendors sell by the pack, so every cart quantity is a number of packs: the line's
     * units needed rounded up to whole packs of the item's pack size for this vendor
     * (item_vendor.pack_size, 1 = sold individually). `order_lines` lists each line that
     * was sent with its packs and units, so the page can show what's being ordered.
     *
     * @return array{platform: string, cart_url: string|null, cart_lines: array<int, array{id: int, item_name: string, quantity: int, url: string, pack_size: int, units_needed: int, units_ordered: int}>, order_lines: array<int, array{id: int, item_name: string, quantity: int, pack_size: int, units_needed: int, units_ordered: int}>, view_cart_url: string|null, missing_items: array<int, array{item_name: string, reason: string}>, resolved_count: int, resolved_item_ids: int[]}
     */
    public function buildForLocationVendor(Location $location, Vendor $vendor): array
    {
        $lines = $location->shoppingListItems()
            ->where('vendor_id', $vendor->id)
            ->with('item.vendors')
            ->latest()
            ->get()
            ->map(function ($listItem) use ($vendor) {
                $pivot = $listItem->item?->vendors->firstWhere('id', $vendor->id)?->pivot;
                $productLink = $pivot?->product_link;

                return [
                    'list_item' => $listItem,
                    // Stored, user-editable data fetched server-side — never dispatch a
                    // request to a link pointed at internal infrastructure.
                    'product_link' => $productLink && $this->isSafeUrl($productLink) ? $productLink : null,
                    // Vendor SKU, item SKU, and item number are three separate,
                    // similarly-purposed fields spread across the item and item/vendor
                    // forms with no enforced convention — in practice, whichever one
                    // actually holds the vendor's real SKU varies by who entered it.
                    // Check all three rather than assume.
                    'vendor_sku' => $pivot?->vendor_sku,
                    'item_sku' => $listItem->item?->sku,
                    'item_number' => $pivot?->item_number,
                    'pack_order' => PackOrder::for((int) $listItem->quantity, (int) ($pivot?->pack_size ?? 1)),
                ];
            })
            ->all();

        if (empty($lines)) {
            return ['platform' => 'unsupported', 'cart_url' => null, 'cart_lines' => [], 'order_lines' => [], 'view_cart_url' => null, 'missing_items' => [], 'resolved_count' => 0, 'resolved_item_ids' => []];
        }

        $baseUrl = $this->resolveBaseUrl($vendor, $lines);

        if (!$baseUrl) {
            return $this->allMissing($lines, 'This vendor has no website on file, so items can\'t be added automatically.');
        }

        $platform = $this->detectPlatform($baseUrl);

        if ($platform === 'shopify') {
            return $this->buildShopifyCart($baseUrl, $lines);
        }

        if ($platform === 'bigcommerce') {
            return $this->buildBigCommerceCart($baseUrl, $lines);
        }

        return $this->allMissing($lines, "{$vendor->name}'s website isn't a supported storefront (Shopify or BigCommerce), so items can't be added automatically.");
    }

    /**
     * @param array<int, array{list_item: mixed, product_link: string|null, vendor_sku: string|null, item_sku: string|null, item_number: string|null, pack_order: PackOrder}> $lines
     */
    private function resolveBaseUrl(Vendor $vendor, array $lines): ?string
    {
        $candidate = ($vendor->website && $this->isSafeUrl($vendor->website)) ? $vendor->website : null;

        if (!$candidate) {
            foreach ($lines as $line) {
                // Already validated safe when $lines was built.
                if ($line['product_link']) {
                    $candidate = $line['product_link'];
                    break;
                }
            }
        }

        if (!$candidate) {
            return null;
        }

        $parts = parse_url($candidate);
        if (!isset($parts['host'])) {
            return null;
        }

        $scheme = $parts['scheme'] ?? 'https';

        return "{$scheme}://{$parts['host']}";
    }

    /**
     * Reject requests aimed at a literal private/loopback/link-local IP address
     * (e.g. a cloud metadata endpoint). `vendor.website` and each item's
     * `product_link` are stored, user-editable values this service fetches
     * server-side, so a maliciously-set literal internal IP must never be
     * dispatched. This does not defend against DNS rebinding (a normal-looking
     * hostname resolving to a private IP at request time) — closing that fully
     * would need request-time IP interception, a larger change than this guard.
     */
    private function isSafeUrl(string $url): bool
    {
        $host = parse_url($url, PHP_URL_HOST);
        if (!$host) {
            return false;
        }

        if (!filter_var($host, FILTER_VALIDATE_IP)) {
            // A normal hostname, not a literal IP — let it through.
            return true;
        }

        return filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) !== false;
    }

    private function detectPlatform(string $baseUrl): string
    {
        try {
            $response = $this->probeShopify($baseUrl, '1.1');
            if ($response->status() === 429 && Http2::supported()) {
                $response = $this->probeShopify($baseUrl, '2.0');
            }

            if ($response->successful() && is_array($response->json('products'))) {
                return 'shopify';
            }
        } catch (\Throwable $e) {
            Log::warning('Vendor cart platform detection: Shopify probe failed', [
                'base_url' => $baseUrl,
                'error' => $e->getMessage(),
            ]);
        }

        try {
            $response = Http::timeout(self::REQUEST_TIMEOUT)
                ->withHeaders(['User-Agent' => self::USER_AGENT])
                ->get($baseUrl);

            if ($response->successful() && preg_match('/var\s+BCData\s*=|cdn1[01]\.bigcommerce\.com/i', $response->body())) {
                return 'bigcommerce';
            }
        } catch (\Throwable $e) {
            Log::warning('Vendor cart platform detection: BigCommerce probe failed', [
                'base_url' => $baseUrl,
                'error' => $e->getMessage(),
            ]);
        }

        return 'unsupported';
    }

    /**
     * Shopify answers some HTTP/1.1 requests with 429 however few are sent, depending on the
     * machine asking, so callers retry a 429 once over HTTP/2, as ProductScraperService does.
     */
    private function probeShopify(string $baseUrl, string $httpVersion): Response
    {
        return Http::timeout(self::REQUEST_TIMEOUT)
            ->withHeaders(['User-Agent' => self::USER_AGENT])
            ->withOptions(['version' => $httpVersion])
            ->get("{$baseUrl}/products.json");
    }

    /**
     * Fetch each line's product data in parallel, keyed like $lines. A request that could not
     * connect comes back as an exception instead of a Response.
     *
     * @param array<int, array{product_link: string}> $lines
     * @return array<int, mixed>
     */
    private function fetchShopifyProducts(array $lines, string $httpVersion): array
    {
        if (empty($lines)) {
            return [];
        }

        try {
            return Http::pool(function ($pool) use ($lines, $httpVersion) {
                foreach ($lines as $index => $line) {
                    $pool->as((string) $index)
                        ->timeout(self::REQUEST_TIMEOUT)
                        ->withHeaders(['User-Agent' => self::USER_AGENT])
                        ->withOptions(['version' => $httpVersion])
                        ->get($this->shopifyProductAjaxUrl($line['product_link']));
                }
            });
        } catch (\Throwable $e) {
            Log::warning('Vendor cart Shopify variant lookup pool failed', ['error' => $e->getMessage()]);

            return [];
        }
    }

    /**
     * @param array<int, array{list_item: mixed, product_link: string|null, vendor_sku: string|null, item_sku: string|null, item_number: string|null, pack_order: PackOrder}> $lines
     */
    private function buildShopifyCart(string $baseUrl, array $lines): array
    {
        // Every line with a product link gets a live fetch of its product.json — not
        // just to resolve which variant to order, but because that same response is
        // the only place we can see whether the variant is actually purchasable right
        // now. Without checking `available`, an out-of-stock item still gets a cart
        // link that silently bounces the user back to the product page.
        $needsLookup = [];

        foreach ($lines as $index => $line) {
            if ($line['product_link']) {
                $needsLookup[$index] = $line;
            }
        }

        $responses = $this->fetchShopifyProducts($needsLookup, '1.1');

        $rateLimited = array_filter(
            $needsLookup,
            fn ($index) => ($responses[$index] ?? null) instanceof Response && $responses[$index]->status() === 429,
            ARRAY_FILTER_USE_KEY,
        );

        if ($rateLimited && Http2::supported()) {
            $responses = array_replace($responses, $this->fetchShopifyProducts($rateLimited, '2.0'));
        }

        $cartParts = [];
        $orderLines = [];
        $missing = [];
        $resolvedItemIds = [];

        foreach ($lines as $index => $line) {
            $quantity = $line['pack_order']->packs;

            if (!$line['product_link']) {
                $missing[] = [
                    'item_name' => $line['list_item']->item_name,
                    'reason' => 'No product link on file for this vendor.',
                ];
                continue;
            }

            $response = $responses[(string) $index] ?? null;

            if (!$response instanceof Response || !$response->successful()) {
                // Distinct from "no matching SKU" below — this is a fetch failure, not
                // a data problem, so the fix (if any) is different: retry, don't edit
                // the SKU.
                $missing[] = [
                    'item_name' => $line['list_item']->item_name,
                    'reason' => "Couldn't reach the vendor's site to verify this item right now.",
                ];
                continue;
            }

            $variants = $response->json('variants');

            $variant = is_array($variants)
                ? $this->findShopifyVariant($variants, $this->skuCandidates($line), $this->variantIdFromUrl($line['product_link']))
                : null;

            if (!$variant) {
                $missing[] = [
                    'item_name' => $line['list_item']->item_name,
                    'reason' => "Couldn't determine which product option to order (no matching SKU or item number on file).",
                ];
                continue;
            }

            if (($variant['available'] ?? true) === false) {
                $missing[] = [
                    'item_name' => $line['list_item']->item_name,
                    'reason' => 'Currently out of stock at this vendor.',
                ];
                continue;
            }

            $cartParts[] = "{$variant['id']}:{$quantity}";
            $orderLines[] = $this->orderLine($line);
            $resolvedItemIds[] = $line['list_item']->id;
        }

        return [
            'platform' => 'shopify',
            'cart_url' => $cartParts ? "{$baseUrl}/cart/" . implode(',', $cartParts) : null,
            'cart_lines' => [],
            'order_lines' => $orderLines,
            'view_cart_url' => null,
            'missing_items' => $missing,
            'resolved_count' => count($cartParts),
            'resolved_item_ids' => $resolvedItemIds,
        ];
    }

    /**
     * @param array<int, array{list_item: mixed, product_link: string|null, vendor_sku: string|null, item_sku: string|null, item_number: string|null, pack_order: PackOrder}> $lines
     */
    private function buildBigCommerceCart(string $baseUrl, array $lines): array
    {
        $cartLines = [];
        $missing = [];
        $needsStockCheck = [];

        foreach ($lines as $index => $line) {
            if (empty($this->skuCandidates($line))) {
                $missing[] = [
                    'item_name' => $line['list_item']->item_name,
                    'reason' => 'No SKU or item number on file for this vendor.',
                ];
                continue;
            }

            if ($line['product_link']) {
                // A product page is on file, so its embedded BCData can confirm whether
                // this is actually purchasable before we hand out a cart link for it.
                $needsStockCheck[$index] = $line;
            } else {
                // No product page to verify stock against — include it optimistically,
                // same as before this check existed.
                $cartLines[$index] = $this->buildBigCommerceCartLine($baseUrl, $line);
            }
        }

        if (!empty($needsStockCheck)) {
            try {
                $responses = Http::pool(function ($pool) use ($needsStockCheck) {
                    foreach ($needsStockCheck as $index => $line) {
                        $pool->as((string) $index)
                            ->timeout(self::REQUEST_TIMEOUT)
                            ->withHeaders(['User-Agent' => self::USER_AGENT])
                            ->get($line['product_link']);
                    }
                });
            } catch (\Throwable $e) {
                Log::warning('Vendor cart BigCommerce stock check pool failed', ['error' => $e->getMessage()]);
                $responses = [];
            }

            foreach ($needsStockCheck as $index => $line) {
                $page = $this->bigCommerceProductPage($responses[(string) $index] ?? null);

                if ($page['in_stock'] === false) {
                    $missing[] = [
                        'item_name' => $line['list_item']->item_name,
                        'reason' => 'Currently out of stock at this vendor.',
                    ];
                    continue;
                }

                $sku = null;

                if ($page['sku'] !== null) {
                    // BigCommerce opens an empty cart, with no error, for a SKU it doesn't
                    // know, so only send one the product page confirms.
                    $sku = $this->matchingSku($this->skuCandidates($line), $page['sku']);

                    if ($sku === null) {
                        // List every number tried: the first may be the team's own SKU,
                        // not the one that needs correcting.
                        $tried = implode(', ', $this->skuCandidates($line));
                        $missing[] = [
                            'item_name' => $line['list_item']->item_name,
                            'reason' => "No SKU or item number on file ({$tried}) matches the vendor's product page ({$page['sku']}). Correct the vendor's SKU or item number and check the pack size, or fix the product link.",
                        ];
                        continue;
                    }
                }

                // Anything the page didn't tell us (fetch failed / field missing) is
                // treated optimistically: only a confirmed problem excludes an item.
                $cartLines[$index] = $this->buildBigCommerceCartLine($baseUrl, $line, $sku);
            }
        }

        // Restore original shopping-list order rather than "no-check items first".
        ksort($cartLines);
        $cartLines = array_values($cartLines);

        return [
            'platform' => 'bigcommerce',
            'cart_url' => null,
            'cart_lines' => $cartLines,
            'order_lines' => array_map(
                fn (array $cartLine) => array_diff_key($cartLine, ['url' => true]),
                $cartLines,
            ),
            'view_cart_url' => $cartLines ? "{$baseUrl}/cart.php" : null,
            'missing_items' => $missing,
            'resolved_count' => count($cartLines),
            'resolved_item_ids' => array_column($cartLines, 'id'),
        ];
    }

    /**
     * @param array{list_item: mixed, product_link: string|null, vendor_sku: string|null, item_sku: string|null, item_number: string|null, pack_order: PackOrder} $line
     * @param string|null $sku The SKU confirmed by the product page, or null to use the first one on file.
     * @return array{id: int, item_name: string, quantity: int, url: string, pack_size: int, units_needed: int, units_ordered: int}
     */
    private function buildBigCommerceCartLine(string $baseUrl, array $line, ?string $sku = null): array
    {
        $orderLine = $this->orderLine($line);
        $sku ??= $this->skuCandidates($line)[0];

        return [
            ...$orderLine,
            'url' => "{$baseUrl}/cart.php?action=add&sku=" . urlencode($sku) . "&qty={$orderLine['quantity']}",
        ];
    }

    /**
     * What one shopping list line orders: `quantity` is the number of packs sent to the
     * vendor's cart, alongside the units it covers and the units actually needed.
     *
     * @param array{list_item: mixed, pack_order: PackOrder} $line
     * @return array{id: int, item_name: string, quantity: int, pack_size: int, units_needed: int, units_ordered: int}
     */
    private function orderLine(array $line): array
    {
        $order = $line['pack_order'];

        return [
            'id' => $line['list_item']->id,
            'item_name' => $line['list_item']->item_name,
            'quantity' => $order->packs,
            'pack_size' => $order->packSize,
            'units_needed' => $order->unitsNeeded,
            'units_ordered' => $order->unitsOrdered,
        ];
    }

    /**
     * Read the stock flag and SKU out of a BigCommerce product page's embedded BCData —
     * the same object ProductScraperService::scrapeBigCommerce() parses for a
     * different feature. Each value is null (unknown) whenever the signal isn't
     * available, so a fetch failure or unfamiliar theme never excludes an item we
     * simply couldn't verify.
     *
     * The SKU is also unknown on a page with options (sizes, colors): each option has
     * its own valid SKU, and the page only shows the base product's.
     *
     * @return array{in_stock: bool|null, sku: string|null}
     */
    private function bigCommerceProductPage(mixed $response): array
    {
        $unknown = ['in_stock' => null, 'sku' => null];

        if (!$response instanceof Response || !$response->successful()) {
            return $unknown;
        }

        $body = $response->body();

        if (!preg_match('/var\s+BCData\s*=\s*(\{.*?\});/s', $body, $matches)) {
            return $unknown;
        }

        $attrs = json_decode($matches[1], true)['product_attributes'] ?? null;

        if (!is_array($attrs)) {
            return $unknown;
        }

        $sku = is_string($attrs['sku'] ?? null) ? trim($attrs['sku']) : '';
        $hasOptions = preg_match('/name="attribute\[\d+\]/', $body) === 1;

        return [
            'in_stock' => array_key_exists('instock', $attrs) ? (bool) $attrs['instock'] : null,
            'sku' => $sku !== '' && !$hasOptions ? $sku : null,
        ];
    }

    /**
     * The vendor's own spelling of the SKU when any of ours matches it, or null.
     *
     * @param string[] $skuCandidates
     */
    private function matchingSku(array $skuCandidates, string $vendorSku): ?string
    {
        foreach ($skuCandidates as $sku) {
            if (strcasecmp(trim($sku), $vendorSku) === 0) {
                return $vendorSku;
            }
        }

        return null;
    }

    /**
     * The `.json` product endpoint doesn't reliably include each variant's
     * `available` flag (it's absent entirely on some stores/theme configurations),
     * so stock checking needs the `.js` endpoint instead — Shopify's own storefront
     * AJAX API, which always carries it. Its response is also unwrapped (the
     * product fields sit at the top level, not nested under a "product" key).
     */
    private function shopifyProductAjaxUrl(string $productLink): string
    {
        return preg_replace('/\?.*$/', '', $productLink) . '.js';
    }

    private function variantIdFromUrl(string $url): ?int
    {
        $query = parse_url($url, PHP_URL_QUERY);
        if (!$query) {
            return null;
        }

        parse_str($query, $params);

        return isset($params['variant']) ? (int) $params['variant'] : null;
    }

    /**
     * Find the exact variant a line refers to within its fetched product data, so
     * the caller can check both its id and its live `available` (in-stock) status.
     * A variant id already present in the stored product link is trusted first
     * (whoever entered it presumably chose that specific option); the item's known
     * SKU candidates (see skuCandidates()) are tried next to disambiguate; a
     * single-variant product needs no disambiguation at all.
     *
     * @param array<int, array<string, mixed>> $variants
     * @param string[] $skuCandidates
     * @return array<string, mixed>|null
     */
    private function findShopifyVariant(array $variants, array $skuCandidates, ?int $urlVariantId): ?array
    {
        if (empty($variants)) {
            return null;
        }

        if ($urlVariantId) {
            foreach ($variants as $variant) {
                if (isset($variant['id']) && (int) $variant['id'] === $urlVariantId) {
                    return $variant;
                }
            }
        }

        if (!empty($skuCandidates)) {
            foreach ($skuCandidates as $sku) {
                foreach ($variants as $variant) {
                    if (isset($variant['sku']) && strcasecmp(trim((string) $variant['sku']), trim($sku)) === 0) {
                        return $variant;
                    }
                }
            }

            // A candidate SKU is on file but didn't match any scraped variant —
            // don't guess which one was meant.
            return null;
        }

        // Nothing on file to disambiguate; only safe to auto-pick when there's
        // exactly one variant.
        return count($variants) === 1 ? $variants[0] : null;
    }

    /**
     * Vendor SKU (item/vendor pivot), item SKU (the item's own record), and item
     * number (item/vendor pivot) are three separate, similarly-purposed fields
     * spread across the item and item/vendor forms, with no enforced convention
     * for which one holds the vendor's real SKU — it varies by who entered it.
     * Returns whichever are actually set, in that preference order, except that
     * barcodes (UPC/EAN/GTIN, 12-14 digits) go last: they often get saved in a SKU
     * field, but storefronts don't accept them as SKUs. The trade-off: a vendor whose
     * real SKUs are 12-14 digits loses to the item's own SKU when no product page
     * confirms which is right.
     *
     * @param array{vendor_sku: string|null, item_sku: string|null, item_number: string|null, pack_order: PackOrder} $line
     * @return string[]
     */
    private function skuCandidates(array $line): array
    {
        $skus = array_values(array_unique(array_filter([
            $line['vendor_sku'],
            $line['item_sku'],
            $line['item_number'],
        ])));

        $isBarcode = fn (string $sku) => preg_match('/^\d{12,14}$/', trim($sku)) === 1;

        // usort is stable, so everything else keeps its order.
        usort($skus, fn (string $a, string $b) => $isBarcode($a) <=> $isBarcode($b));

        return $skus;
    }

    /**
     * @param array<int, array{list_item: mixed, product_link: string|null, vendor_sku: string|null, item_sku: string|null, item_number: string|null, pack_order: PackOrder}> $lines
     */
    private function allMissing(array $lines, string $reason): array
    {
        return [
            'platform' => 'unsupported',
            'cart_url' => null,
            'cart_lines' => [],
            'order_lines' => [],
            'view_cart_url' => null,
            'missing_items' => array_map(fn ($line) => [
                'item_name' => $line['list_item']->item_name,
                'reason' => $reason,
            ], $lines),
            'resolved_count' => 0,
            'resolved_item_ids' => [],
        ];
    }
}
