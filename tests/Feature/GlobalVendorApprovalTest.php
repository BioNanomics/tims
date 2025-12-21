<?php

namespace Tests\Feature;

use App\Models\Location;
use App\Models\User;
use App\Models\Vendor;
use App\Notifications\GlobalVendorApprovedNotification;
use App\Notifications\GlobalVendorRejectedNotification;
use App\Notifications\GlobalVendorRequestNotification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

class GlobalVendorApprovalTest extends TestCase
{
    use RefreshDatabase;

    public function test_location_admin_can_request_global_vendor_status(): void
    {
        Notification::fake();

        $systemAdmin = User::factory()->create(['is_admin' => true]);
        $locationAdmin = User::factory()->create(['is_admin' => false]);
        $location = Location::factory()->create();
        $location->addUser($locationAdmin, 'admin');

        $response = $this->actingAs($locationAdmin)->post(route('vendors.store'), [
            'name' => 'New Vendor',
            'website' => 'https://newvendor.com',
            'is_global' => true,
            'location_id' => $location->id,
        ]);

        $response->assertRedirect(route('locations.vendors.index', $location));

        // Vendor is created as local with pending approval
        $vendor = Vendor::where('name', 'New Vendor')->first();
        $this->assertNotNull($vendor);
        $this->assertFalse($vendor->is_global);
        $this->assertEquals($location->id, $vendor->location_id);
        $this->assertEquals('pending', $vendor->global_approval_status);
        $this->assertNotNull($vendor->global_approval_requested_at);

        // System admin should be notified
        Notification::assertSentTo($systemAdmin, GlobalVendorRequestNotification::class);
    }

    public function test_system_admin_can_approve_global_vendor_request(): void
    {
        Notification::fake();

        $systemAdmin = User::factory()->create(['is_admin' => true]);
        $locationAdmin = User::factory()->create(['is_admin' => false]);
        $location = Location::factory()->create();
        $location->addUser($locationAdmin, 'admin');

        $vendor = Vendor::create([
            'name' => 'Pending Vendor',
            'is_global' => false,
            'location_id' => $location->id,
            'global_approval_status' => 'pending',
            'global_approval_requested_at' => now(),
            'created_by_user_id' => $locationAdmin->id,
        ]);

        $response = $this->actingAs($systemAdmin)->post(
            route('admin.global-vendor-requests.approve', $vendor),
            ['notes' => 'Approved - great vendor!']
        );

        $response->assertRedirect(route('admin.global-vendor-requests.index'));

        $vendor->refresh();
        $this->assertTrue($vendor->is_global);
        $this->assertNull($vendor->location_id);
        $this->assertEquals('approved', $vendor->global_approval_status);
        $this->assertEquals($systemAdmin->id, $vendor->global_approval_reviewed_by);
        $this->assertEquals('Approved - great vendor!', $vendor->global_approval_notes);

        // Requester should be notified
        Notification::assertSentTo($locationAdmin, GlobalVendorApprovedNotification::class);
    }

    public function test_system_admin_can_reject_global_vendor_request(): void
    {
        Notification::fake();

        $systemAdmin = User::factory()->create(['is_admin' => true]);
        $locationAdmin = User::factory()->create(['is_admin' => false]);
        $location = Location::factory()->create();
        $location->addUser($locationAdmin, 'admin');

        $vendor = Vendor::create([
            'name' => 'Pending Vendor',
            'is_global' => false,
            'location_id' => $location->id,
            'global_approval_status' => 'pending',
            'global_approval_requested_at' => now(),
            'created_by_user_id' => $locationAdmin->id,
        ]);

        $response = $this->actingAs($systemAdmin)->post(
            route('admin.global-vendor-requests.reject', $vendor),
            ['notes' => 'Duplicate of existing vendor']
        );

        $response->assertRedirect(route('admin.global-vendor-requests.index'));

        $vendor->refresh();
        $this->assertFalse($vendor->is_global);
        $this->assertEquals($location->id, $vendor->location_id);
        $this->assertEquals('rejected', $vendor->global_approval_status);
        $this->assertEquals($systemAdmin->id, $vendor->global_approval_reviewed_by);
        $this->assertEquals('Duplicate of existing vendor', $vendor->global_approval_notes);

        // Requester should be notified
        Notification::assertSentTo($locationAdmin, GlobalVendorRejectedNotification::class);
    }

    public function test_non_admin_cannot_access_approval_page(): void
    {
        $user = User::factory()->create(['is_admin' => false]);
        $location = Location::factory()->create();
        $location->addUser($user, 'admin');

        $response = $this->actingAs($user)->get(route('admin.global-vendor-requests.index'));

        $response->assertForbidden();
    }

    public function test_non_admin_cannot_approve_request(): void
    {
        $user = User::factory()->create(['is_admin' => false]);
        $location = Location::factory()->create();
        $location->addUser($user, 'admin');

        $vendor = Vendor::create([
            'name' => 'Pending Vendor',
            'is_global' => false,
            'location_id' => $location->id,
            'global_approval_status' => 'pending',
            'global_approval_requested_at' => now(),
            'created_by_user_id' => $user->id,
        ]);

        $response = $this->actingAs($user)->post(
            route('admin.global-vendor-requests.approve', $vendor)
        );

        $response->assertForbidden();
    }
}

