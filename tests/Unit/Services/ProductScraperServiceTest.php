<?php

namespace Tests\Unit\Services;

use App\Models\Vendor;
use App\Services\ProductScraperService;
use App\Support\OutboundUrlGuard;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class ProductScraperServiceTest extends TestCase
{
    use RefreshDatabase;

    protected ProductScraperService $service;

    protected function setUp(): void
    {
        parent::setUp();
        // Fake DNS so tests never hit the network: localhost is loopback, every other
        // hostname resolves to a public address.
        $this->service = new ProductScraperService(new OutboundUrlGuard(
            fn (string $host) => $host === 'localhost' ? ['127.0.0.1'] : ['93.184.216.34']
        ));
    }

    public function test_successfully_scrapes_shopify_product(): void
    {
        // Mock Shopify JSON response
        Http::fake([
            'https://example.myshopify.com/products/test-product.json' => Http::response([
                'product' => [
                    'title' => 'Test Product',
                    'variants' => [
                        ['price' => '29.99']
                    ],
                    'body_html' => '<p>Test description</p>',
                ]
            ], 200),
        ]);

        $vendor = Vendor::factory()->create([
            'website' => 'https://example.myshopify.com',
        ]);

        $result = $this->service->scrapeProduct(
            'https://example.myshopify.com/products/test-product',
            [$vendor]
        );

        $this->assertTrue($result['success']);
        $this->assertEquals('Test Product', $result['data']['name']);
        $this->assertEquals(29.99, $result['data']['price']);
        $this->assertStringContainsString('Test description', $result['data']['description']);
        $this->assertEquals('shopify', $result['platform']);
        $this->assertNull($result['error']);

        // Should NOT include selected_variant_title when no variant parameter in URL
        $this->assertNull($result['data']['selected_variant_title']);
    }

    public function test_retries_a_429_over_http_2(): void
    {
        $this->skipWithoutHttp2();

        Http::fake([
            'https://example.myshopify.com/products/test.json' => Http::sequence()
                ->push('local_rate_limited', 429)
                ->push(['product' => ['title' => 'Test Product', 'variants' => [['price' => '29.99']]]], 200),
        ]);

        $result = $this->scrapeTestProduct();

        $this->assertTrue($result['success']);
        $this->assertSame(['1.1', '2.0'], $this->sentHttpVersions());
    }

    public function test_a_429_is_retried_only_once(): void
    {
        $this->skipWithoutHttp2();

        Http::fake([
            'https://example.myshopify.com/products/test.json' => Http::response('local_rate_limited', 429),
        ]);

        $result = $this->scrapeTestProduct();

        $this->assertFalse($result['success']);
        $this->assertSame('Failed to fetch product data from vendor website', $result['error']);
        $this->assertSame(['1.1', '2.0'], $this->sentHttpVersions());
    }

    public function test_other_responses_are_not_retried(): void
    {
        Http::fake([
            'https://example.myshopify.com/products/test.json' => Http::response('Not found', 404),
        ]);

        $this->assertFalse($this->scrapeTestProduct()['success']);
        $this->assertSame(['1.1'], $this->sentHttpVersions());
    }

    private function skipWithoutHttp2(): void
    {
        if ((curl_version()['features'] & CURL_VERSION_HTTP2) === 0) {
            $this->markTestSkipped('libcurl is built without HTTP/2 support.');
        }
    }

    private function scrapeTestProduct(): array
    {
        $vendor = Vendor::factory()->create(['website' => 'https://example.myshopify.com']);

        return $this->service->scrapeProduct('https://example.myshopify.com/products/test', [$vendor]);
    }

    /** @return array<int, string> */
    private function sentHttpVersions(): array
    {
        return Http::recorded()->map(fn ($pair) => $pair[0]->toPsrRequest()->getProtocolVersion())->values()->all();
    }

    public function test_vendor_whitelist_validation_passes_with_matching_vendor(): void
    {
        Http::fake([
            'https://example.myshopify.com/products/test.json' => Http::response([
                'product' => [
                    'title' => 'Test Product',
                    'variants' => [['price' => '29.99']],
                    'body_html' => '<p>Description</p>',
                ]
            ], 200),
        ]);

        $vendor = Vendor::factory()->create([
            'website' => 'https://example.myshopify.com',
        ]);

        $result = $this->service->scrapeProduct(
            'https://example.myshopify.com/products/test',
            [$vendor]
        );

        // If vendor is whitelisted, scraping should succeed
        $this->assertTrue($result['success']);
    }

    public function test_vendor_whitelist_validation_fails_with_non_matching_vendor(): void
    {
        $vendor = Vendor::factory()->create([
            'website' => 'https://different-store.com',
        ]);

        $result = $this->service->scrapeProduct(
            'https://example.myshopify.com/products/test',
            [$vendor]
        );

        // If vendor is not whitelisted, scraping should fail
        $this->assertFalse($result['success']);
        $this->assertStringContainsString('does not match any vendor', $result['error']);
    }

    public function test_vendor_whitelist_handles_www_prefix(): void
    {
        Http::fake([
            'https://example.com/products/test.json' => Http::response([
                'product' => [
                    'title' => 'Test Product',
                    'variants' => [['price' => '29.99']],
                    'body_html' => '<p>Description</p>',
                ]
            ], 200),
        ]);

        $vendor = Vendor::factory()->create([
            'website' => 'https://www.example.com',
        ]);

        $result = $this->service->scrapeProduct(
            'https://example.com/products/test',
            [$vendor]
        );

        // Should succeed because www prefix is normalized
        $this->assertTrue($result['success']);
    }

    public function test_vendor_whitelist_handles_m_prefix(): void
    {
        Http::fake([
            'https://m.example.com/products/test.json' => Http::response([
                'product' => [
                    'title' => 'Test Product',
                    'variants' => [['price' => '29.99']],
                    'body_html' => '<p>Description</p>',
                ],
            ], 200),
        ]);

        $vendor = Vendor::factory()->create([
            'website' => 'https://www.example.com',
        ]);

        $result = $this->service->scrapeProduct(
            'https://m.example.com/products/test',
            [$vendor]
        );

        $this->assertTrue($result['success']);
    }

    public function test_returns_error_when_vendor_not_whitelisted(): void
    {
        $vendor = Vendor::factory()->create([
            'website' => 'https://different-store.com',
        ]);

        $result = $this->service->scrapeProduct(
            'https://example.myshopify.com/products/test',
            [$vendor]
        );

        $this->assertFalse($result['success']);
        $this->assertNull($result['data']);
        $this->assertStringContainsString('does not match any vendor', $result['error']);
    }

    public function test_returns_error_for_non_shopify_url(): void
    {
        $vendor = Vendor::factory()->create([
            'website' => 'https://example.com',
        ]);

        // Mock HTTP response with no Schema.org JSON-LD data
        Http::fake([
            'example.com/*' => Http::response('<html><body>No structured data here</body></html>', 200),
        ]);

        $result = $this->service->scrapeProduct(
            'https://example.com/items/123',
            [$vendor]
        );

        $this->assertFalse($result['success']);
        $this->assertNull($result['data']);
        // Now expects Schema.org error since it's used as fallback
        $this->assertStringContainsString('Could not find Schema.org structured data', $result['error']);
    }

    public function test_handles_shopify_404_error(): void
    {
        Http::fake([
            'https://example.myshopify.com/products/nonexistent.json' => Http::response(null, 404),
        ]);

        $vendor = Vendor::factory()->create([
            'website' => 'https://example.myshopify.com',
        ]);

        $result = $this->service->scrapeProduct(
            'https://example.myshopify.com/products/nonexistent',
            [$vendor]
        );

        $this->assertFalse($result['success']);
        $this->assertNull($result['data']);
        $this->assertStringContainsString('Failed to fetch product data', $result['error']);
    }

    public function test_handles_shopify_500_error(): void
    {
        Http::fake([
            'https://example.myshopify.com/products/error.json' => Http::response(null, 500),
        ]);

        $vendor = Vendor::factory()->create([
            'website' => 'https://example.myshopify.com',
        ]);

        $result = $this->service->scrapeProduct(
            'https://example.myshopify.com/products/error',
            [$vendor]
        );

        $this->assertFalse($result['success']);
        $this->assertNull($result['data']);
        $this->assertStringContainsString('Failed to fetch product data', $result['error']);
    }

    public function test_handles_invalid_json_response(): void
    {
        Http::fake([
            'https://example.myshopify.com/products/invalid.json' => Http::response('invalid json', 200),
        ]);

        $vendor = Vendor::factory()->create([
            'website' => 'https://example.myshopify.com',
        ]);

        $result = $this->service->scrapeProduct(
            'https://example.myshopify.com/products/invalid',
            [$vendor]
        );

        $this->assertFalse($result['success']);
        $this->assertNull($result['data']);
        $this->assertNotNull($result['error']);
    }

    public function test_handles_missing_product_data_in_response(): void
    {
        Http::fake([
            'https://example.myshopify.com/products/empty.json' => Http::response([
                'product' => null
            ], 200),
        ]);

        $vendor = Vendor::factory()->create([
            'website' => 'https://example.myshopify.com',
        ]);

        $result = $this->service->scrapeProduct(
            'https://example.myshopify.com/products/empty',
            [$vendor]
        );

        $this->assertFalse($result['success']);
        $this->assertNull($result['data']);
        $this->assertStringContainsString('Invalid product data', $result['error']);
    }

    public function test_handles_product_without_price(): void
    {
        Http::fake([
            'https://example.myshopify.com/products/no-price.json' => Http::response([
                'product' => [
                    'title' => 'Product Without Price',
                    'variants' => [],
                    'body_html' => '<p>Description</p>',
                ]
            ], 200),
        ]);

        $vendor = Vendor::factory()->create([
            'website' => 'https://example.myshopify.com',
        ]);

        $result = $this->service->scrapeProduct(
            'https://example.myshopify.com/products/no-price',
            [$vendor]
        );

        $this->assertTrue($result['success']);
        $this->assertEquals('Product Without Price', $result['data']['name']);
        $this->assertNull($result['data']['price']);
        $this->assertNotNull($result['data']['description']);
    }

    public function test_handles_http_timeout(): void
    {
        Http::fake(function () {
            throw new \Illuminate\Http\Client\ConnectionException('Connection timeout');
        });

        $vendor = Vendor::factory()->create([
            'website' => 'https://example.myshopify.com',
        ]);

        $result = $this->service->scrapeProduct(
            'https://example.myshopify.com/products/timeout',
            [$vendor]
        );

        $this->assertFalse($result['success']);
        $this->assertNull($result['data']);
        $this->assertNotNull($result['error']);
    }

    public function test_extracts_tags_from_shopify_product(): void
    {
        Http::fake([
            'https://example.myshopify.com/products/test.json' => Http::response([
                'product' => [
                    'title' => 'Test Product',
                    'variants' => [['price' => '29.99', 'sku' => 'TEST-123']],
                    'body_html' => '<p>Description</p>',
                    'tags' => ['electronics', 'waterproof', 'portable'],
                ]
            ], 200),
        ]);

        $vendor = Vendor::factory()->create([
            'website' => 'https://example.myshopify.com',
        ]);

        $result = $this->service->scrapeProduct(
            'https://example.myshopify.com/products/test',
            [$vendor]
        );

        $this->assertTrue($result['success']);
        $this->assertArrayHasKey('tags', $result['data']);
        $this->assertIsArray($result['data']['tags']);
        $this->assertCount(3, $result['data']['tags']);
        $this->assertContains('electronics', $result['data']['tags']);
        $this->assertContains('waterproof', $result['data']['tags']);
        $this->assertContains('portable', $result['data']['tags']);
    }

    public function test_extracts_product_type_from_shopify_product(): void
    {
        Http::fake([
            'https://example.myshopify.com/products/test.json' => Http::response([
                'product' => [
                    'title' => 'Test Product',
                    'variants' => [['price' => '29.99']],
                    'body_html' => '<p>Description</p>',
                    'product_type' => 'Electronics',
                ]
            ], 200),
        ]);

        $vendor = Vendor::factory()->create([
            'website' => 'https://example.myshopify.com',
        ]);

        $result = $this->service->scrapeProduct(
            'https://example.myshopify.com/products/test',
            [$vendor]
        );

        $this->assertTrue($result['success']);
        $this->assertArrayHasKey('product_type', $result['data']);
        $this->assertEquals('Electronics', $result['data']['product_type']);
    }

    public function test_extracts_vendor_from_shopify_product(): void
    {
        Http::fake([
            'https://example.myshopify.com/products/test.json' => Http::response([
                'product' => [
                    'title' => 'Test Product',
                    'variants' => [['price' => '29.99']],
                    'body_html' => '<p>Description</p>',
                    'vendor' => 'ACME Corporation',
                ]
            ], 200),
        ]);

        $vendor = Vendor::factory()->create([
            'website' => 'https://example.myshopify.com',
        ]);

        $result = $this->service->scrapeProduct(
            'https://example.myshopify.com/products/test',
            [$vendor]
        );

        $this->assertTrue($result['success']);
        $this->assertArrayHasKey('vendor', $result['data']);
        $this->assertEquals('ACME Corporation', $result['data']['vendor']);
    }

    public function test_extracts_variants_with_weight_and_options(): void
    {
        Http::fake([
            'https://example.myshopify.com/products/test.json' => Http::response([
                'product' => [
                    'title' => 'Test Product',
                    'variants' => [
                        [
                            'id' => 11111,
                            'title' => 'Small / Red',
                            'price' => '19.99',
                            'sku' => 'TEST-SM-RED',
                            'weight' => 1.5,
                            'weight_unit' => 'lb',
                            'option1' => 'Small',
                            'option2' => 'Red',
                            'option3' => null,
                        ],
                        [
                            'id' => 22222,
                            'title' => 'Large / Blue',
                            'price' => '29.99',
                            'sku' => 'TEST-LG-BLUE',
                            'weight' => 2.5,
                            'weight_unit' => 'lb',
                            'option1' => 'Large',
                            'option2' => 'Blue',
                            'option3' => null,
                        ],
                    ],
                    'body_html' => '<p>Description</p>',
                ]
            ], 200),
        ]);

        $vendor = Vendor::factory()->create([
            'website' => 'https://example.myshopify.com',
        ]);

        $result = $this->service->scrapeProduct(
            'https://example.myshopify.com/products/test',
            [$vendor]
        );

        $this->assertTrue($result['success']);
        $this->assertArrayHasKey('variants', $result['data']);
        $this->assertIsArray($result['data']['variants']);
        $this->assertCount(2, $result['data']['variants']);

        // Check first variant
        $this->assertEquals(11111, $result['data']['variants'][0]['id']);
        $this->assertEquals('Small / Red', $result['data']['variants'][0]['title']);
        $this->assertEquals(19.99, $result['data']['variants'][0]['price']);
        $this->assertEquals('TEST-SM-RED', $result['data']['variants'][0]['sku']);
        $this->assertEquals(1.5, $result['data']['variants'][0]['weight']);
        $this->assertEquals('lb', $result['data']['variants'][0]['weight_unit']);
        $this->assertEquals('Small', $result['data']['variants'][0]['option1']);
        $this->assertEquals('Red', $result['data']['variants'][0]['option2']);
        $this->assertNull($result['data']['variants'][0]['option3']);

        // Check second variant
        $this->assertEquals(22222, $result['data']['variants'][1]['id']);
        $this->assertEquals('Large / Blue', $result['data']['variants'][1]['title']);
        $this->assertEquals(29.99, $result['data']['variants'][1]['price']);
        $this->assertEquals('TEST-LG-BLUE', $result['data']['variants'][1]['sku']);
        $this->assertEquals(2.5, $result['data']['variants'][1]['weight']);
        $this->assertEquals('lb', $result['data']['variants'][1]['weight_unit']);
        $this->assertEquals('Large', $result['data']['variants'][1]['option1']);
        $this->assertEquals('Blue', $result['data']['variants'][1]['option2']);
        $this->assertNull($result['data']['variants'][1]['option3']);
    }

    public function test_extracts_product_options(): void
    {
        Http::fake([
            'https://example.myshopify.com/products/test.json' => Http::response([
                'product' => [
                    'title' => 'Test Product',
                    'variants' => [['price' => '29.99']],
                    'body_html' => '<p>Description</p>',
                    'options' => [
                        [
                            'name' => 'Size',
                            'values' => ['Small', 'Medium', 'Large'],
                        ],
                        [
                            'name' => 'Color',
                            'values' => ['Red', 'Blue', 'Green'],
                        ],
                    ],
                ]
            ], 200),
        ]);

        $vendor = Vendor::factory()->create([
            'website' => 'https://example.myshopify.com',
        ]);

        $result = $this->service->scrapeProduct(
            'https://example.myshopify.com/products/test',
            [$vendor]
        );

        $this->assertTrue($result['success']);
        $this->assertArrayHasKey('options', $result['data']);
        $this->assertIsArray($result['data']['options']);
        $this->assertCount(2, $result['data']['options']);

        // Check first option
        $this->assertEquals('Size', $result['data']['options'][0]['name']);
        $this->assertIsArray($result['data']['options'][0]['values']);
        $this->assertCount(3, $result['data']['options'][0]['values']);
        $this->assertContains('Small', $result['data']['options'][0]['values']);
        $this->assertContains('Medium', $result['data']['options'][0]['values']);
        $this->assertContains('Large', $result['data']['options'][0]['values']);

        // Check second option
        $this->assertEquals('Color', $result['data']['options'][1]['name']);
        $this->assertIsArray($result['data']['options'][1]['values']);
        $this->assertCount(3, $result['data']['options'][1]['values']);
        $this->assertContains('Red', $result['data']['options'][1]['values']);
        $this->assertContains('Blue', $result['data']['options'][1]['values']);
        $this->assertContains('Green', $result['data']['options'][1]['values']);
    }

    public function test_uses_variant_from_url_parameter(): void
    {
        Http::fake([
            'https://example.myshopify.com/products/test.json' => Http::response([
                'product' => [
                    'title' => 'Test Product',
                    'variants' => [
                        [
                            'id' => 12345,
                            'title' => 'Small',
                            'price' => '19.99',
                            'sku' => 'TEST-SM',
                        ],
                        [
                            'id' => 67890,
                            'title' => 'Large',
                            'price' => '29.99',
                            'sku' => 'TEST-LG',
                        ],
                    ],
                    'body_html' => '<p>Description</p>',
                ]
            ], 200),
        ]);

        $vendor = Vendor::factory()->create([
            'website' => 'https://example.myshopify.com',
        ]);

        // Test with variant parameter pointing to the second variant
        $result = $this->service->scrapeProduct(
            'https://example.myshopify.com/products/test?variant=67890',
            [$vendor]
        );

        $this->assertTrue($result['success']);
        // Should use the Large variant (second one) as default
        $this->assertEquals(29.99, $result['data']['price']);
        $this->assertEquals('TEST-LG', $result['data']['sku']);

        // Should include the selected variant title for frontend use
        $this->assertEquals('Large', $result['data']['selected_variant_title']);

        // Variants array should still contain all variants with IDs
        $this->assertCount(2, $result['data']['variants']);
        $this->assertEquals(12345, $result['data']['variants'][0]['id']);
        $this->assertEquals(67890, $result['data']['variants'][1]['id']);
    }

    public function test_falls_back_to_first_variant_when_url_variant_not_found(): void
    {
        Http::fake([
            'https://example.myshopify.com/products/test.json' => Http::response([
                'product' => [
                    'title' => 'Test Product',
                    'variants' => [
                        [
                            'id' => 12345,
                            'title' => 'Small',
                            'price' => '19.99',
                            'sku' => 'TEST-SM',
                        ],
                        [
                            'id' => 67890,
                            'title' => 'Large',
                            'price' => '29.99',
                            'sku' => 'TEST-LG',
                        ],
                    ],
                    'body_html' => '<p>Description</p>',
                ]
            ], 200),
        ]);

        $vendor = Vendor::factory()->create([
            'website' => 'https://example.myshopify.com',
        ]);

        // Test with non-existent variant ID
        $result = $this->service->scrapeProduct(
            'https://example.myshopify.com/products/test?variant=99999',
            [$vendor]
        );

        $this->assertTrue($result['success']);
        // Should fall back to first variant
        $this->assertEquals(19.99, $result['data']['price']);
        $this->assertEquals('TEST-SM', $result['data']['sku']);

        // Should NOT include selected_variant_title when falling back
        $this->assertNull($result['data']['selected_variant_title']);
    }

    public function test_handles_missing_optional_fields_gracefully(): void
    {
        Http::fake([
            'https://example.myshopify.com/products/test.json' => Http::response([
                'product' => [
                    'title' => 'Minimal Product',
                    'variants' => [['price' => '29.99']],
                    'body_html' => '<p>Description</p>',
                    // No tags, product_type, vendor, options
                ]
            ], 200),
        ]);

        $vendor = Vendor::factory()->create([
            'website' => 'https://example.myshopify.com',
        ]);

        $result = $this->service->scrapeProduct(
            'https://example.myshopify.com/products/test',
            [$vendor]
        );

        $this->assertTrue($result['success']);
        $this->assertArrayHasKey('tags', $result['data']);
        $this->assertArrayHasKey('product_type', $result['data']);
        $this->assertArrayHasKey('vendor', $result['data']);
        $this->assertArrayHasKey('variants', $result['data']);
        $this->assertArrayHasKey('options', $result['data']);

        // These should be empty/null but present
        $this->assertEquals([], $result['data']['tags']);
        $this->assertNull($result['data']['product_type']);
        $this->assertNull($result['data']['vendor']);
        $this->assertIsArray($result['data']['variants']);
        $this->assertIsArray($result['data']['options']);
    }

    /** @test */
    public function test_scrapes_bigcommerce_product_successfully()
    {
        // Mock HTML response from REV Robotics (BigCommerce)
        $html = <<<'HTML'
<!DOCTYPE html>
<html>
<head><title>Blinkin LED Driver</title></head>
<body>
<script>
var BCData = {"product_attributes":{"sku":"REV-11-1105","upc":"635963686833","price":{"without_tax":{"formatted":"$49.68","value":49.68,"currency":"USD"}}}};
var currentProduct = JSON.parse("{\"sku\":\"REV-11-1105\",\"title\":\"Blinkin LED Driver\"}");
</script>
</body>
</html>
HTML;

        Http::fake([
            'revrobotics.com/*' => Http::response($html, 200),
        ]);

        $vendor = Vendor::factory()->create([
            'website' => 'https://www.revrobotics.com',
        ]);

        $service = new ProductScraperService();
        $result = $service->scrapeProduct('https://www.revrobotics.com/rev-11-1105/', [$vendor]);

        $this->assertTrue($result['success']);
        $this->assertEquals('bigcommerce', $result['platform']);
        $this->assertNull($result['error']);
        $this->assertEquals('Blinkin LED Driver', $result['data']['name']);
        $this->assertEquals(49.68, $result['data']['price']);
        $this->assertEquals('REV-11-1105', $result['data']['sku']);
        $this->assertNull($result['data']['description']); // BigCommerce doesn't expose description
        $this->assertIsArray($result['data']['tags']);
        $this->assertEmpty($result['data']['tags']);
    }

    /** @test */
    public function test_bigcommerce_scrape_handles_missing_bcdata()
    {
        // Mock HTML response without BCData variable
        $html = <<<'HTML'
<!DOCTYPE html>
<html>
<head><title>Product Page</title></head>
<body>
<h1>Product Name</h1>
</body>
</html>
HTML;

        Http::fake([
            'revrobotics.com/*' => Http::response($html, 200),
        ]);

        $vendor = Vendor::factory()->create([
            'website' => 'https://www.revrobotics.com',
        ]);

        $service = new ProductScraperService();
        $result = $service->scrapeProduct('https://www.revrobotics.com/rev-11-1105/', [$vendor]);

        $this->assertFalse($result['success']);
        $this->assertEquals('bigcommerce', $result['platform']);
        $this->assertEquals('Could not find product data in page', $result['error']);
        $this->assertNull($result['data']);
    }

    /** @test */
    public function test_bigcommerce_scrape_handles_malformed_json()
    {
        // Mock HTML response with malformed BCData JSON
        $html = <<<'HTML'
<!DOCTYPE html>
<html>
<head><title>Product Page</title></head>
<body>
<script>
var BCData = {invalid json here};
</script>
</body>
</html>
HTML;

        Http::fake([
            'revrobotics.com/*' => Http::response($html, 200),
        ]);

        $vendor = Vendor::factory()->create([
            'website' => 'https://www.revrobotics.com',
        ]);

        $service = new ProductScraperService();
        $result = $service->scrapeProduct('https://www.revrobotics.com/rev-11-1105/', [$vendor]);

        $this->assertFalse($result['success']);
        $this->assertEquals('bigcommerce', $result['platform']);
        $this->assertNotNull($result['error']);
    }

    /** @test */
    public function test_bigcommerce_scrape_handles_http_error()
    {
        Http::fake([
            'revrobotics.com/*' => Http::response('', 404),
        ]);

        $vendor = Vendor::factory()->create([
            'website' => 'https://www.revrobotics.com',
        ]);

        $service = new ProductScraperService();
        $result = $service->scrapeProduct('https://www.revrobotics.com/rev-11-1105/', [$vendor]);

        $this->assertFalse($result['success']);
        $this->assertEquals('bigcommerce', $result['platform']);
        $this->assertEquals('Failed to fetch product data from vendor website', $result['error']);
    }

    /** @test */
    public function test_bigcommerce_scrape_without_current_product_variable()
    {
        // Mock HTML response with BCData but without currentProduct variable
        $html = <<<'HTML'
<!DOCTYPE html>
<html>
<head><title>Product Page</title></head>
<body>
<script>
var BCData = {"product_attributes":{"sku":"REV-11-1105","price":{"without_tax":{"value":49.68}}}};
</script>
</body>
</html>
HTML;

        Http::fake([
            'revrobotics.com/*' => Http::response($html, 200),
        ]);

        $vendor = Vendor::factory()->create([
            'website' => 'https://www.revrobotics.com',
        ]);

        $service = new ProductScraperService();
        $result = $service->scrapeProduct('https://www.revrobotics.com/rev-11-1105/', [$vendor]);

        $this->assertTrue($result['success']);
        $this->assertEquals('bigcommerce', $result['platform']);
        $this->assertNull($result['data']['name']); // No title without currentProduct
        $this->assertEquals(49.68, $result['data']['price']);
        $this->assertEquals('REV-11-1105', $result['data']['sku']);
    }

    // Schema.org JSON-LD Tests (WooCommerce, Magento, etc.)

    public function test_bigcommerce_url_detection_only_matches_known_stores(): void
    {
        // Test that generic URLs are NOT detected as BigCommerce
        $reflection = new \ReflectionClass($this->service);
        $method = $reflection->getMethod('isBigCommerceUrl');
        $method->setAccessible(true);

        // These should NOT be detected as BigCommerce
        $this->assertFalse($method->invoke($this->service, 'https://example-woocommerce.com/product/test-product/'));
        $this->assertFalse($method->invoke($this->service, 'https://example.com/product/'));
        $this->assertFalse($method->invoke($this->service, 'https://example.com/some-product/'));

        // Only REV Robotics should be detected
        $this->assertTrue($method->invoke($this->service, 'https://www.revrobotics.com/rev-11-1105/'));
    }

    public function test_successfully_scrapes_schema_org_product(): void
    {
        $html = <<<'HTML'
<!DOCTYPE html>
<html>
<head>
    <script type="application/ld+json">
    {
        "@context": "https://schema.org",
        "@type": "Product",
        "name": "Test WooCommerce Product",
        "description": "This is a test product description",
        "sku": "WC-12345",
        "offers": {
            "@type": "Offer",
            "price": "49.99",
            "priceCurrency": "USD"
        }
    }
    </script>
</head>
<body>Product page</body>
</html>
HTML;

        Http::fake([
            'https://example-woocommerce.com/product/test-product/' => Http::response($html, 200),
        ]);

        $vendor = Vendor::factory()->create([
            'website' => 'https://example-woocommerce.com',
        ]);

        $result = $this->service->scrapeProduct(
            'https://example-woocommerce.com/product/test-product/',
            [$vendor]
        );

        $this->assertTrue($result['success']);
        $this->assertEquals('schema.org', $result['platform']);
        $this->assertEquals('Test WooCommerce Product', $result['data']['name']);
        $this->assertEquals(49.99, $result['data']['price']);
        $this->assertEquals('This is a test product description', $result['data']['description']);
        $this->assertEquals('WC-12345', $result['data']['sku']);
    }

    public function test_successfully_scrapes_schema_org_with_offers_array(): void
    {
        $html = <<<'HTML'
<!DOCTYPE html>
<html>
<head>
    <script type="application/ld+json">
    {
        "@context": "https://schema.org",
        "@type": "Product",
        "name": "Magento Product",
        "description": "Magento product description",
        "sku": "MAG-67890",
        "offers": [
            {
                "@type": "Offer",
                "price": "21.95",
                "priceCurrency": "USD"
            }
        ]
    }
    </script>
</head>
<body>Product page</body>
</html>
HTML;

        Http::fake([
            'https://example-magento.com/product.html' => Http::response($html, 200),
        ]);

        $vendor = Vendor::factory()->create([
            'website' => 'https://example-magento.com',
        ]);

        $result = $this->service->scrapeProduct(
            'https://example-magento.com/product.html',
            [$vendor]
        );

        $this->assertTrue($result['success']);
        $this->assertEquals('schema.org', $result['platform']);
        $this->assertEquals('Magento Product', $result['data']['name']);
        $this->assertEquals(21.95, $result['data']['price']);
        $this->assertEquals('MAG-67890', $result['data']['sku']);
    }

    public function test_schema_org_handles_graph_structure(): void
    {
        $html = <<<'HTML'
<!DOCTYPE html>
<html>
<head>
    <script type="application/ld+json">
    {
        "@context": "https://schema.org",
        "@graph": [
            {
                "@type": "WebSite",
                "name": "Example Store"
            },
            {
                "@type": "Product",
                "name": "Graph Product",
                "sku": "GRAPH-123",
                "offers": {
                    "@type": "Offer",
                    "price": "99.99"
                }
            }
        ]
    }
    </script>
</head>
<body>Product page</body>
</html>
HTML;

        Http::fake([
            'https://example.com/product/' => Http::response($html, 200),
        ]);

        $vendor = Vendor::factory()->create([
            'website' => 'https://example.com',
        ]);

        $result = $this->service->scrapeProduct(
            'https://example.com/product/',
            [$vendor]
        );

        $this->assertTrue($result['success']);
        $this->assertEquals('Graph Product', $result['data']['name']);
        $this->assertEquals('GRAPH-123', $result['data']['sku']);
    }

    public function test_schema_org_fails_when_no_json_ld_found(): void
    {
        $html = '<html><body>No structured data here</body></html>';

        Http::fake([
            'https://example.com/product/' => Http::response($html, 200),
        ]);

        $vendor = Vendor::factory()->create([
            'website' => 'https://example.com',
        ]);

        $result = $this->service->scrapeProduct(
            'https://example.com/product/',
            [$vendor]
        );

        $this->assertFalse($result['success']);
        $this->assertEquals('schema.org', $result['platform']);
        $this->assertStringContainsString('Could not find Schema.org structured data', $result['error']);
    }

    public function test_schema_org_fails_when_no_product_schema_found(): void
    {
        $html = <<<'HTML'
<!DOCTYPE html>
<html>
<head>
    <script type="application/ld+json">
    {
        "@context": "https://schema.org",
        "@type": "WebSite",
        "name": "Example Store"
    }
    </script>
</head>
<body>Product page</body>
</html>
HTML;

        Http::fake([
            'https://example.com/product/' => Http::response($html, 200),
        ]);

        $vendor = Vendor::factory()->create([
            'website' => 'https://example.com',
        ]);

        $result = $this->service->scrapeProduct(
            'https://example.com/product/',
            [$vendor]
        );

        $this->assertFalse($result['success']);
        $this->assertEquals('schema.org', $result['platform']);
        $this->assertStringContainsString('Could not find Product schema', $result['error']);
    }

    public function test_schema_org_fails_when_missing_required_fields(): void
    {
        $html = <<<'HTML'
<!DOCTYPE html>
<html>
<head>
    <script type="application/ld+json">
    {
        "@context": "https://schema.org",
        "@type": "Product",
        "name": "Product Without SKU"
    }
    </script>
</head>
<body>Product page</body>
</html>
HTML;

        Http::fake([
            'https://example.com/product/' => Http::response($html, 200),
        ]);

        $vendor = Vendor::factory()->create([
            'website' => 'https://example.com',
        ]);

        $result = $this->service->scrapeProduct(
            'https://example.com/product/',
            [$vendor]
        );

        $this->assertFalse($result['success']);
        $this->assertEquals('schema.org', $result['platform']);
        $this->assertStringContainsString('Missing required product information', $result['error']);
    }

    public function test_schema_org_handles_http_errors(): void
    {
        Http::fake([
            'https://example.com/product/' => Http::response('', 404),
        ]);

        $vendor = Vendor::factory()->create([
            'website' => 'https://example.com',
        ]);

        $result = $this->service->scrapeProduct(
            'https://example.com/product/',
            [$vendor]
        );

        $this->assertFalse($result['success']);
        $this->assertEquals('schema.org', $result['platform']);
        $this->assertStringContainsString('Failed to fetch product data', $result['error']);
    }

    public function test_schema_org_handles_timeout(): void
    {
        Http::fake(function () {
            throw new \Illuminate\Http\Client\ConnectionException('Connection timeout');
        });

        $vendor = Vendor::factory()->create([
            'website' => 'https://example.com',
        ]);

        $result = $this->service->scrapeProduct(
            'https://example.com/product/',
            [$vendor]
        );

        $this->assertFalse($result['success']);
        $this->assertEquals('schema.org', $result['platform']);
        $this->assertStringContainsString('timed out', $result['error']);
    }

    public static function internalVendorWebsites(): array
    {
        return [
            'localhost' => ['http://localhost', 'http://localhost/products/widget'],
            'loopback with port' => ['http://127.0.0.1:9000', 'http://127.0.0.1:9000/'],
            'cloud metadata service' => ['http://169.254.169.254', 'http://169.254.169.254/latest/meta-data/'],
            'private 10.x' => ['http://10.0.0.5', 'http://10.0.0.5/item'],
            'IPv6 loopback' => ['http://[::1]', 'http://[::1]/item'],
        ];
    }

    /**
     * Issue #235: a vendor whose website is an internal address must not let the
     * server fetch that address, even though the link matches the vendor.
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('internalVendorWebsites')]
    public function test_refuses_links_to_internal_addresses_without_sending_a_request(string $website, string $url): void
    {
        Http::fake();
        $vendor = Vendor::factory()->create(['website' => $website]);

        $result = $this->service->scrapeProduct($url, [$vendor]);

        $this->assertFalse($result['success']);
        $this->assertTrue($result['blocked']);
        $this->assertStringContainsString('private or internal address', $result['error']);
        Http::assertNothingSent();
    }

    public function test_refuses_hostname_that_resolves_to_internal_address(): void
    {
        Http::fake();
        $service = new ProductScraperService(new OutboundUrlGuard(fn () => ['10.0.0.7']));
        $vendor = Vendor::factory()->create(['website' => 'https://intranet.vendor.example']);

        $result = $service->scrapeProduct('https://intranet.vendor.example/item', [$vendor]);

        $this->assertTrue($result['blocked']);
        Http::assertNothingSent();
    }

    public function test_redirect_to_internal_address_is_not_followed(): void
    {
        Http::fake([
            'https://vendor.example/item/widget' => Http::response('', 302, ['Location' => 'http://127.0.0.1/admin']),
            '*' => Http::response('<script type="application/ld+json">{"@type":"Product","name":"Secret","sku":"S"}</script>'),
        ]);
        $vendor = Vendor::factory()->create(['website' => 'https://vendor.example']);

        $result = $this->service->scrapeProduct('https://vendor.example/item/widget', [$vendor]);

        $this->assertFalse($result['success']);
        $this->assertTrue($result['blocked']);
        Http::assertSentCount(1);
        Http::assertNotSent(fn ($request) => str_contains($request->url(), '127.0.0.1'));
    }

    public function test_relative_redirect_to_public_page_is_followed(): void
    {
        Http::fake([
            'https://vendor.example/item/widget' => Http::response('', 301, ['Location' => '/item/widget-v2']),
            'https://vendor.example/item/widget-v2' => Http::response(
                '<script type="application/ld+json">{"@type":"Product","name":"Widget","sku":"W-2","offers":{"price":"4.50"}}</script>'
            ),
        ]);
        $vendor = Vendor::factory()->create(['website' => 'https://vendor.example']);

        $result = $this->service->scrapeProduct('https://vendor.example/item/widget', [$vendor]);

        $this->assertTrue($result['success']);
        $this->assertSame('Widget', $result['data']['name']);
        Http::assertSentCount(2);
    }

    public function test_stops_after_too_many_redirects(): void
    {
        Http::fake([
            'https://vendor.example/*' => Http::response('', 302, ['Location' => '/item/loop']),
        ]);
        $vendor = Vendor::factory()->create(['website' => 'https://vendor.example']);

        $result = $this->service->scrapeProduct('https://vendor.example/item/loop', [$vendor]);

        // A redirect loop is a broken site, not an SSRF refusal.
        $this->assertFalse($result['success']);
        $this->assertArrayNotHasKey('blocked', $result);
        $this->assertSame('The vendor website redirected too many times.', $result['error']);
        Http::assertSentCount(6);
    }
}
