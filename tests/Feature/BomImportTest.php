<?php

namespace Tests\Feature;

use App\Models\Item;
use App\Models\Location;
use App\Models\ShoppingListItem;
use App\Models\User;
use App\Models\Vendor;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class BomImportTest extends TestCase
{
    use RefreshDatabase;

    // ========== Authorization Tests ==========

    public function test_member_can_import_bom(): void
    {
        Storage::fake('local');
        
        $user = User::factory()->create();
        $location = Location::factory()->create();
        $location->addUser($user, 'member');

        $csv = UploadedFile::fake()->createWithContent('test.csv', 
            "Part Number,Quantity,Description\nSKU-001,5,Test Widget\nSKU-002,10,Test Gadget"
        );

        $response = $this->actingAs($user)
            ->post(route('locations.shopping-list.import-bom', $location), [
                'file' => $csv,
                'items' => [
                    [
                        'item_name' => 'Test Widget',
                        'quantity' => 5,
                        'bom_sku' => 'SKU-001',
                        'bom_description' => 'Test Widget',
                    ],
                    [
                        'item_name' => 'Test Gadget',
                        'quantity' => 10,
                        'bom_sku' => 'SKU-002',
                        'bom_description' => 'Test Gadget',
                    ],
                ],
            ]);

        $response->assertOk();
        $response->assertJson(['success' => true]);
        
        $this->assertDatabaseHas('shopping_list_items', [
            'location_id' => $location->id,
            'item_name' => 'Test Widget',
            'quantity' => 5,
            'bom_sku' => 'SKU-001',
        ]);
        
        $this->assertDatabaseHas('shopping_list_items', [
            'location_id' => $location->id,
            'item_name' => 'Test Gadget',
            'quantity' => 10,
            'bom_sku' => 'SKU-002',
        ]);
    }

    public function test_non_member_cannot_import_bom(): void
    {
        Storage::fake('local');
        
        $user = User::factory()->create();
        $location = Location::factory()->create();

        $csv = UploadedFile::fake()->createWithContent('test.csv', 
            "Part Number,Quantity,Description\nSKU-001,5,Test Widget"
        );

        $response = $this->actingAs($user)
            ->post(route('locations.shopping-list.import-bom', $location), [
                'file' => $csv,
                'items' => [
                    [
                        'item_name' => 'Test Widget',
                        'quantity' => 5,
                        'bom_sku' => 'SKU-001',
                        'bom_description' => 'Test Widget',
                    ],
                ],
            ]);

        $response->assertForbidden();
        $this->assertDatabaseMissing('shopping_list_items', [
            'bom_sku' => 'SKU-001',
        ]);
    }

    // ========== Import Functionality Tests ==========

    public function test_import_creates_items_with_import_session_id(): void
    {
        Storage::fake('local');
        
        $user = User::factory()->create();
        $location = Location::factory()->create();
        $location->addUser($user, 'member');

        $csv = UploadedFile::fake()->createWithContent('test.csv', 
            "Part Number,Quantity,Description\nSKU-001,5,Test Widget\nSKU-002,10,Test Gadget"
        );

        $response = $this->actingAs($user)
            ->post(route('locations.shopping-list.import-bom', $location), [
                'file' => $csv,
                'items' => [
                    [
                        'item_name' => 'Test Widget',
                        'quantity' => 5,
                        'bom_sku' => 'SKU-001',
                        'bom_description' => 'Test Widget',
                    ],
                    [
                        'item_name' => 'Test Gadget',
                        'quantity' => 10,
                        'bom_sku' => 'SKU-002',
                        'bom_description' => 'Test Gadget',
                    ],
                ],
            ]);

        $response->assertOk();
        
        // Get the session ID from the response
        $sessionId = $response->json('session_id');
        $this->assertNotNull($sessionId);
        
        // Both items should have the same session ID
        $items = ShoppingListItem::where('import_session_id', $sessionId)->get();
        $this->assertCount(2, $items);
    }

    public function test_import_links_to_existing_inventory_item(): void
    {
        Storage::fake('local');

        $user = User::factory()->create();
        $location = Location::factory()->create();
        $location->addUser($user, 'member');

        // Create an existing inventory item
        $item = Item::factory()->create([
            'location_id' => $location->id,
            'sku' => 'SKU-001',
            'name' => 'Existing Widget',
        ]);

        $csv = UploadedFile::fake()->createWithContent('test.csv',
            "Part Number,Quantity,Description\nSKU-001,5,Test Widget"
        );

        $response = $this->actingAs($user)
            ->post(route('locations.shopping-list.import-bom', $location), [
                'file' => $csv,
                'items' => [
                    [
                        'item_id' => $item->id,
                        'item_name' => 'Existing Widget',
                        'quantity' => 5,
                        'bom_sku' => 'SKU-001',
                        'bom_description' => 'Test Widget',
                    ],
                ],
            ]);

        $response->assertOk();

        $this->assertDatabaseHas('shopping_list_items', [
            'location_id' => $location->id,
            'item_id' => $item->id,
            'item_name' => 'Existing Widget',
            'bom_sku' => 'SKU-001',
        ]);
    }

    public function test_import_without_inventory_link(): void
    {
        Storage::fake('local');

        $user = User::factory()->create();
        $location = Location::factory()->create();
        $location->addUser($user, 'member');

        $csv = UploadedFile::fake()->createWithContent('test.csv',
            "Part Number,Quantity,Description\nUNKNOWN-SKU,5,Unknown Item"
        );

        $response = $this->actingAs($user)
            ->post(route('locations.shopping-list.import-bom', $location), [
                'file' => $csv,
                'items' => [
                    [
                        'item_id' => null,
                        'item_name' => 'Unknown Item',
                        'quantity' => 5,
                        'bom_sku' => 'UNKNOWN-SKU',
                        'bom_description' => 'Unknown Item',
                    ],
                ],
            ]);

        $response->assertOk();

        $this->assertDatabaseHas('shopping_list_items', [
            'location_id' => $location->id,
            'item_id' => null,
            'item_name' => 'Unknown Item',
            'bom_sku' => 'UNKNOWN-SKU',
        ]);
    }

    public function test_import_includes_vendor_information(): void
    {
        Storage::fake('local');

        $user = User::factory()->create();
        $location = Location::factory()->create();
        $location->addUser($user, 'member');

        $vendor = Vendor::factory()->create([
            'location_id' => $location->id,
        ]);

        $item = Item::factory()->create([
            'location_id' => $location->id,
            'sku' => 'SKU-001',
            'name' => 'Widget with Vendor',
        ]);

        $item->vendors()->attach($vendor->id, [
            'preference' => 1,
            'vendor_sku' => 'VENDOR-SKU-001',
            'product_link' => 'https://example.com/product',
        ]);

        $csv = UploadedFile::fake()->createWithContent('test.csv',
            "Part Number,Quantity,Description\nSKU-001,5,Test Widget"
        );

        $response = $this->actingAs($user)
            ->post(route('locations.shopping-list.import-bom', $location), [
                'file' => $csv,
                'items' => [
                    [
                        'item_id' => $item->id,
                        'item_name' => 'Widget with Vendor',
                        'quantity' => 5,
                        'vendor_id' => $vendor->id,
                        'product_url' => 'https://example.com/product',
                        'bom_sku' => 'SKU-001',
                        'bom_description' => 'Test Widget',
                    ],
                ],
            ]);

        $response->assertOk();

        $this->assertDatabaseHas('shopping_list_items', [
            'location_id' => $location->id,
            'item_id' => $item->id,
            'vendor_id' => $vendor->id,
            'product_url' => 'https://example.com/product',
        ]);
    }

    // ========== Validation Tests ==========

    public function test_import_requires_file(): void
    {
        $user = User::factory()->create();
        $location = Location::factory()->create();
        $location->addUser($user, 'member');

        $response = $this->actingAs($user)
            ->post(route('locations.shopping-list.import-bom', $location), [
                'items' => [
                    [
                        'item_name' => 'Test Widget',
                        'quantity' => 5,
                    ],
                ],
            ]);

        $response->assertSessionHasErrors('file');
    }

    public function test_import_requires_items_array(): void
    {
        Storage::fake('local');

        $user = User::factory()->create();
        $location = Location::factory()->create();
        $location->addUser($user, 'member');

        $csv = UploadedFile::fake()->createWithContent('test.csv',
            "Part Number,Quantity,Description\nSKU-001,5,Test Widget"
        );

        $response = $this->actingAs($user)
            ->post(route('locations.shopping-list.import-bom', $location), [
                'file' => $csv,
            ]);

        $response->assertSessionHasErrors('items');
    }

    public function test_import_validates_item_name_required(): void
    {
        Storage::fake('local');

        $user = User::factory()->create();
        $location = Location::factory()->create();
        $location->addUser($user, 'member');

        $csv = UploadedFile::fake()->createWithContent('test.csv',
            "Part Number,Quantity,Description\nSKU-001,5,Test Widget"
        );

        $response = $this->actingAs($user)
            ->post(route('locations.shopping-list.import-bom', $location), [
                'file' => $csv,
                'items' => [
                    [
                        'quantity' => 5,
                        'bom_sku' => 'SKU-001',
                    ],
                ],
            ]);

        $response->assertSessionHasErrors('items.0.item_name');
    }

    public function test_import_validates_quantity_required(): void
    {
        Storage::fake('local');

        $user = User::factory()->create();
        $location = Location::factory()->create();
        $location->addUser($user, 'member');

        $csv = UploadedFile::fake()->createWithContent('test.csv',
            "Part Number,Quantity,Description\nSKU-001,5,Test Widget"
        );

        $response = $this->actingAs($user)
            ->post(route('locations.shopping-list.import-bom', $location), [
                'file' => $csv,
                'items' => [
                    [
                        'item_name' => 'Test Widget',
                        'bom_sku' => 'SKU-001',
                    ],
                ],
            ]);

        $response->assertSessionHasErrors('items.0.quantity');
    }

    public function test_import_validates_quantity_minimum(): void
    {
        Storage::fake('local');

        $user = User::factory()->create();
        $location = Location::factory()->create();
        $location->addUser($user, 'member');

        $csv = UploadedFile::fake()->createWithContent('test.csv',
            "Part Number,Quantity,Description\nSKU-001,5,Test Widget"
        );

        $response = $this->actingAs($user)
            ->post(route('locations.shopping-list.import-bom', $location), [
                'file' => $csv,
                'items' => [
                    [
                        'item_name' => 'Test Widget',
                        'quantity' => 0,
                        'bom_sku' => 'SKU-001',
                    ],
                ],
            ]);

        $response->assertSessionHasErrors('items.0.quantity');
    }

    public function test_import_validates_item_id_exists(): void
    {
        Storage::fake('local');

        $user = User::factory()->create();
        $location = Location::factory()->create();
        $location->addUser($user, 'member');

        $csv = UploadedFile::fake()->createWithContent('test.csv',
            "Part Number,Quantity,Description\nSKU-001,5,Test Widget"
        );

        $response = $this->actingAs($user)
            ->post(route('locations.shopping-list.import-bom', $location), [
                'file' => $csv,
                'items' => [
                    [
                        'item_id' => 99999,
                        'item_name' => 'Test Widget',
                        'quantity' => 5,
                        'bom_sku' => 'SKU-001',
                    ],
                ],
            ]);

        $response->assertSessionHasErrors('items.0.item_id');
    }

    public function test_import_validates_vendor_id_exists(): void
    {
        Storage::fake('local');

        $user = User::factory()->create();
        $location = Location::factory()->create();
        $location->addUser($user, 'member');

        $csv = UploadedFile::fake()->createWithContent('test.csv',
            "Part Number,Quantity,Description\nSKU-001,5,Test Widget"
        );

        $response = $this->actingAs($user)
            ->post(route('locations.shopping-list.import-bom', $location), [
                'file' => $csv,
                'items' => [
                    [
                        'item_name' => 'Test Widget',
                        'quantity' => 5,
                        'vendor_id' => 99999,
                        'bom_sku' => 'SKU-001',
                    ],
                ],
            ]);

        $response->assertSessionHasErrors('items.0.vendor_id');
    }

    // ========== File Format & Edge Case Tests ==========

    public function test_import_bom_validates_file_format(): void
    {
        $user = User::factory()->create();
        $location = Location::factory()->create();
        $location->addUser($user, 'member');

        $pdf = UploadedFile::fake()->create('test.pdf', 100, 'application/pdf');

        $response = $this->actingAs($user)
            ->post(route('locations.shopping-list.import-bom', $location), [
                'file' => $pdf,
                'items' => [
                    [
                        'item_name' => 'Test Widget',
                        'quantity' => 5,
                        'bom_sku' => 'SKU-001',
                    ],
                ],
            ]);

        $response->assertSessionHasErrors('file');
    }

    public function test_import_bom_handles_empty_items(): void
    {
        Storage::fake('local');

        $user = User::factory()->create();
        $location = Location::factory()->create();
        $location->addUser($user, 'member');

        $csv = UploadedFile::fake()->createWithContent('test.csv',
            "Part Number,Quantity,Description\nSKU-001,5,Test Widget"
        );

        $response = $this->actingAs($user)
            ->post(route('locations.shopping-list.import-bom', $location), [
                'file' => $csv,
                'items' => [],
            ]);

        $response->assertSessionHasErrors('items');
    }

    public function test_import_bom_rejects_items_missing_required_fields(): void
    {
        Storage::fake('local');

        $user = User::factory()->create();
        $location = Location::factory()->create();
        $location->addUser($user, 'member');

        $csv = UploadedFile::fake()->createWithContent('test.csv',
            "Part Number,Quantity,Description\nSKU-001,5,Test Widget"
        );

        $response = $this->actingAs($user)
            ->post(route('locations.shopping-list.import-bom', $location), [
                'file' => $csv,
                'items' => [
                    [
                        'quantity' => 5,
                        'bom_sku' => 'SKU-001',
                    ],
                ],
            ]);

        $response->assertSessionHasErrors('items.0.item_name');
    }

    public function test_guest_cannot_import_bom(): void
    {
        $location = Location::factory()->create();

        $csv = UploadedFile::fake()->createWithContent('test.csv',
            "Part Number,Quantity,Description\nSKU-001,5,Test Widget"
        );

        $response = $this->post(route('locations.shopping-list.import-bom', $location), [
            'file' => $csv,
            'items' => [
                [
                    'item_name' => 'Test Widget',
                    'quantity' => 5,
                    'bom_sku' => 'SKU-001',
                ],
            ],
        ]);

        $response->assertRedirect(route('login'));
    }
}
