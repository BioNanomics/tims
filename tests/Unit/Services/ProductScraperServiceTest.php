<?php

namespace Tests\Unit\Services;

use App\Models\Vendor;
use App\Services\ProductScraperService;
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
        $this->service = new ProductScraperService();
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

        $result = $this->service->scrapeProduct(
            'https://example.com/items/123',
            [$vendor]
        );

        $this->assertFalse($result['success']);
        $this->assertNull($result['data']);
        $this->assertStringContainsString('Unsupported vendor platform', $result['error']);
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
}
