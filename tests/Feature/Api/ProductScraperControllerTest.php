<?php

namespace Tests\Feature\Api;

use App\Models\Location;
use App\Models\User;
use App\Models\Vendor;
use App\Services\ProductScraperService;
use App\Support\OutboundUrlGuard;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class ProductScraperControllerTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        // Resolve every hostname to a public address so tests never hit real DNS.
        $this->app->instance(OutboundUrlGuard::class, new OutboundUrlGuard(fn () => ['93.184.216.34']));
    }

    public function test_unauthenticated_request_returns_401(): void
    {
        $response = $this->postJson('/api/scrape-product', [
            'url' => 'https://example.myshopify.com/products/test',
        ]);

        $response->assertStatus(401);
    }

    public function test_authenticated_user_can_scrape_product(): void
    {
        Http::fake([
            'https://example.myshopify.com/products/test.json' => Http::response([
                'product' => [
                    'title' => 'Test Product',
                    'variants' => [
                        ['price' => '29.99']
                    ],
                    'body_html' => '<p>Test description</p>',
                ]
            ], 200),
        ]);

        $user = User::factory()->create();
        $location = Location::factory()->create();
        $location->addUser($user, 'member');

        $vendor = Vendor::factory()->create([
            'website' => 'https://example.myshopify.com',
            'location_id' => $location->id,
        ]);

        $response = $this->actingAs($user)->postJson('/api/scrape-product', [
            'url' => 'https://example.myshopify.com/products/test',
        ]);

        $response->assertStatus(200);
        $response->assertJson([
            'success' => true,
            'data' => [
                'name' => 'Test Product',
                'price' => 29.99,
            ],
            'platform' => 'shopify',
        ]);
    }

    public function test_missing_url_parameter_returns_422(): void
    {
        $user = User::factory()->create();

        $response = $this->actingAs($user)->postJson('/api/scrape-product', []);

        $response->assertStatus(422);
        $response->assertJsonValidationErrors(['url']);
    }

    public function test_invalid_url_format_returns_422(): void
    {
        $user = User::factory()->create();

        $response = $this->actingAs($user)->postJson('/api/scrape-product', [
            'url' => 'not-a-valid-url',
        ]);

        $response->assertStatus(422);
        $response->assertJsonValidationErrors(['url']);
    }

    public function test_url_exceeding_max_length_returns_422(): void
    {
        $user = User::factory()->create();
        $longUrl = 'https://example.com/' . str_repeat('a', 2100);

        $response = $this->actingAs($user)->postJson('/api/scrape-product', [
            'url' => $longUrl,
        ]);

        $response->assertStatus(422);
        $response->assertJsonValidationErrors(['url']);
    }

    public function test_vendor_not_in_whitelist_returns_422(): void
    {
        $user = User::factory()->create();
        $location = Location::factory()->create();
        $location->addUser($user, 'member');

        // Create vendor with different website
        Vendor::factory()->create([
            'website' => 'https://different-store.com',
            'location_id' => $location->id,
        ]);

        $response = $this->actingAs($user)->postJson('/api/scrape-product', [
            'url' => 'https://example.myshopify.com/products/test',
        ]);

        $response->assertStatus(422);
        $response->assertJsonStructure(['error']);
    }

    public function test_user_can_scrape_from_global_vendor(): void
    {
        Http::fake([
            'https://global-vendor.com/products/test.json' => Http::response([
                'product' => [
                    'title' => 'Global Product',
                    'variants' => [
                        ['price' => '49.99']
                    ],
                    'body_html' => '<p>Description</p>',
                ]
            ], 200),
        ]);

        $user = User::factory()->create();
        $location = Location::factory()->create();
        $location->addUser($user, 'member');

        // Create global vendor
        Vendor::factory()->create([
            'website' => 'https://global-vendor.com',
            'is_global' => true,
            'location_id' => null,
        ]);

        $response = $this->actingAs($user)->postJson('/api/scrape-product', [
            'url' => 'https://global-vendor.com/products/test',
        ]);

        $response->assertStatus(200);
        $response->assertJson([
            'success' => true,
        ]);
    }

    public function test_rate_limiting_blocks_excessive_requests(): void
    {
        Http::fake([
            '*' => Http::response([
                'product' => [
                    'title' => 'Test Product',
                    'variants' => [['price' => '29.99']],
                    'body_html' => '<p>Description</p>',
                ]
            ], 200),
        ]);

        $user = User::factory()->create();
        $location = Location::factory()->create();
        $location->addUser($user, 'member');

        $vendor = Vendor::factory()->create([
            'website' => 'https://example.myshopify.com',
            'location_id' => $location->id,
        ]);

        // Make 10 requests (should all succeed)
        for ($i = 0; $i < 10; $i++) {
            $response = $this->actingAs($user)->postJson('/api/scrape-product', [
                'url' => "https://example.myshopify.com/products/test-{$i}",
            ]);
            $response->assertStatus(200);
        }

        // 11th request should be rate limited
        $response = $this->actingAs($user)->postJson('/api/scrape-product', [
            'url' => 'https://example.myshopify.com/products/test-11',
        ]);

        $response->assertStatus(429); // Too Many Requests
    }

    public function test_user_with_multiple_locations_can_access_all_vendors(): void
    {
        Http::fake([
            'https://vendor1.com/products/test.json' => Http::response([
                'product' => [
                    'title' => 'Product 1',
                    'variants' => [['price' => '19.99']],
                    'body_html' => '<p>Description</p>',
                ]
            ], 200),
        ]);

        $user = User::factory()->create();
        $location1 = Location::factory()->create();
        $location2 = Location::factory()->create();

        $location1->addUser($user, 'member');
        $location2->addUser($user, 'member');

        // Vendor in location1
        Vendor::factory()->create([
            'website' => 'https://vendor1.com',
            'location_id' => $location1->id,
        ]);

        // User should be able to scrape from vendor1 even when accessing from location2
        $response = $this->actingAs($user)->postJson('/api/scrape-product', [
            'url' => 'https://vendor1.com/products/test',
        ]);

        $response->assertStatus(200);
    }

    public function test_non_shopify_url_returns_500(): void
    {
        $user = User::factory()->create();
        $location = Location::factory()->create();
        $location->addUser($user, 'member');

        $vendor = Vendor::factory()->create([
            'website' => 'https://example.com',
            'location_id' => $location->id,
        ]);

        $response = $this->actingAs($user)->postJson('/api/scrape-product', [
            'url' => 'https://example.com/items/123',
        ]);

        $response->assertStatus(500);
        $response->assertJsonStructure(['error']);
        $response->assertJsonFragment(['success' => false]);
    }

    public function test_shopify_error_returns_500(): void
    {
        Http::fake([
            'https://example.myshopify.com/products/error.json' => Http::response(null, 500),
        ]);

        $user = User::factory()->create();
        $location = Location::factory()->create();
        $location->addUser($user, 'member');

        $vendor = Vendor::factory()->create([
            'website' => 'https://example.myshopify.com',
            'location_id' => $location->id,
        ]);

        $response = $this->actingAs($user)->postJson('/api/scrape-product', [
            'url' => 'https://example.myshopify.com/products/error',
        ]);

        $response->assertStatus(500);
        $response->assertJsonStructure(['error']);
        $response->assertJsonFragment(['success' => false]);
    }

    public function test_user_without_locations_cannot_scrape(): void
    {
        $user = User::factory()->create();

        $response = $this->actingAs($user)->postJson('/api/scrape-product', [
            'url' => 'https://example.myshopify.com/products/test',
        ]);

        $response->assertStatus(403);
        $response->assertJsonFragment(['success' => false]);
        $response->assertJsonStructure(['error']);
    }

    public function test_response_includes_all_expected_fields(): void
    {
        Http::fake([
            'https://example.myshopify.com/products/test.json' => Http::response([
                'product' => [
                    'title' => 'Complete Product',
                    'variants' => [
                        [
                            'id' => 123456,
                            'title' => 'Default',
                            'price' => '99.99',
                            'sku' => 'COMPLETE-001',
                            'weight' => 2.5,
                            'weight_unit' => 'lb',
                            'option1' => 'Default',
                            'option2' => null,
                            'option3' => null,
                        ]
                    ],
                    'body_html' => '<p>Full description</p>',
                    'tags' => ['electronics', 'featured'],
                    'product_type' => 'Gadgets',
                    'vendor' => 'Test Vendor',
                    'options' => [
                        [
                            'name' => 'Title',
                            'values' => ['Default'],
                        ],
                    ],
                ]
            ], 200),
        ]);

        $user = User::factory()->create();
        $location = Location::factory()->create();
        $location->addUser($user, 'member');

        $vendor = Vendor::factory()->create([
            'website' => 'https://example.myshopify.com',
            'location_id' => $location->id,
        ]);

        $response = $this->actingAs($user)->postJson('/api/scrape-product', [
            'url' => 'https://example.myshopify.com/products/test',
        ]);

        $response->assertStatus(200);
        $response->assertJsonStructure([
            'success',
            'data' => [
                'name',
                'price',
                'description',
                'sku',
                'tags',
                'product_type',
                'vendor',
                'variants' => [
                    '*' => [
                        'id',
                        'title',
                        'price',
                        'sku',
                        'weight',
                        'weight_unit',
                        'option1',
                        'option2',
                        'option3',
                    ],
                ],
                'options' => [
                    '*' => [
                        'name',
                        'values',
                    ],
                ],
            ],
            'platform',
            'error',
        ]);

        // Verify the actual values
        $response->assertJson([
            'success' => true,
            'data' => [
                'name' => 'Complete Product',
                'price' => 99.99,
                'sku' => 'COMPLETE-001',
                'tags' => ['electronics', 'featured'],
                'product_type' => 'Gadgets',
                'vendor' => 'Test Vendor',
            ],
            'platform' => 'shopify',
        ]);

        // Verify variants array
        $data = $response->json('data');
        $this->assertIsArray($data['variants']);
        $this->assertCount(1, $data['variants']);
        $this->assertEquals(123456, $data['variants'][0]['id']);
        $this->assertEquals('Default', $data['variants'][0]['title']);
        $this->assertEquals(99.99, $data['variants'][0]['price']);
        $this->assertEquals('COMPLETE-001', $data['variants'][0]['sku']);
        $this->assertEquals(2.5, $data['variants'][0]['weight']);
        $this->assertEquals('lb', $data['variants'][0]['weight_unit']);

        // Verify options array
        $this->assertIsArray($data['options']);
        $this->assertCount(1, $data['options']);
        $this->assertEquals('Title', $data['options'][0]['name']);
        $this->assertIsArray($data['options'][0]['values']);
        $this->assertContains('Default', $data['options'][0]['values']);
    }

    /**
     * Issue #235: anyone can create a location, add a local vendor whose website is an
     * internal address, and have the server fetch it.
     */
    public function test_vendor_with_internal_website_cannot_make_server_fetch_internal_address(): void
    {
        Http::fake();

        $user = User::factory()->create();
        $location = Location::factory()->create();
        $location->addUser($user, 'admin');

        Vendor::factory()->create([
            'website' => 'http://169.254.169.254',
            'location_id' => $location->id,
        ]);

        $response = $this->actingAs($user)->postJson('/api/scrape-product', [
            'url' => 'http://169.254.169.254/latest/meta-data/iam/security-credentials/',
            'location_id' => $location->id,
        ]);

        $response->assertStatus(422);
        $response->assertJson(['success' => false, 'data' => null, 'blocked' => true]);
        $this->assertStringContainsString('private or internal address', $response->json('error'));
        Http::assertNothingSent();
    }
}
