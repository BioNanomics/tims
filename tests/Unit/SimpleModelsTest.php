<?php

namespace Tests\Unit;

use App\Models\Location;
use App\Models\LocationVendorNote;
use App\Models\PurchaseOrder;
use App\Models\PurchaseOrderSubscription;
use App\Models\User;
use App\Models\Vendor;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class SimpleModelsTest extends TestCase
{
    use RefreshDatabase;

    // ========== LocationVendorNote Tests ==========

    public function test_location_vendor_note_fillable_attributes(): void
    {
        $model = new LocationVendorNote();

        $this->assertEquals([
            'location_id',
            'vendor_id',
            'notes',
        ], $model->getFillable());
    }

    public function test_location_vendor_note_location_relationship(): void
    {
        $user = User::factory()->create();
        $location = Location::factory()->create();
        $vendor = Vendor::create([
            'name' => 'Test Vendor',
            'is_global' => false,
            'created_by_user_id' => $user->id,
        ]);

        $note = LocationVendorNote::create([
            'location_id' => $location->id,
            'vendor_id' => $vendor->id,
            'notes' => 'Test notes',
        ]);

        $this->assertInstanceOf(Location::class, $note->location);
        $this->assertEquals($location->id, $note->location->id);
    }

    public function test_location_vendor_note_vendor_relationship(): void
    {
        $user = User::factory()->create();
        $location = Location::factory()->create();
        $vendor = Vendor::create([
            'name' => 'Test Vendor',
            'is_global' => false,
            'created_by_user_id' => $user->id,
        ]);

        $note = LocationVendorNote::create([
            'location_id' => $location->id,
            'vendor_id' => $vendor->id,
            'notes' => 'Test notes',
        ]);

        $this->assertInstanceOf(Vendor::class, $note->vendor);
        $this->assertEquals($vendor->id, $note->vendor->id);
    }

    // ========== PurchaseOrderSubscription Tests ==========

    public function test_purchase_order_subscription_fillable_attributes(): void
    {
        $model = new PurchaseOrderSubscription();

        $this->assertEquals([
            'purchase_order_id',
            'user_id',
        ], $model->getFillable());
    }

    public function test_purchase_order_subscription_purchase_order_relationship(): void
    {
        $order = PurchaseOrder::factory()->create();
        $user = User::factory()->create();

        $subscription = PurchaseOrderSubscription::create([
            'purchase_order_id' => $order->id,
            'user_id' => $user->id,
        ]);

        $this->assertInstanceOf(PurchaseOrder::class, $subscription->purchaseOrder);
        $this->assertEquals($order->id, $subscription->purchaseOrder->id);
    }

    public function test_purchase_order_subscription_user_relationship(): void
    {
        $order = PurchaseOrder::factory()->create();
        $user = User::factory()->create();

        $subscription = PurchaseOrderSubscription::create([
            'purchase_order_id' => $order->id,
            'user_id' => $user->id,
        ]);

        $this->assertInstanceOf(User::class, $subscription->user);
        $this->assertEquals($user->id, $subscription->user->id);
    }
}
