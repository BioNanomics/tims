<?php

namespace Tests\Unit\Notifications;

use App\Models\Location;
use App\Models\NotificationPreference;
use App\Models\User;
use App\Models\Vendor;
use App\Notifications\GlobalVendorApprovedNotification;
use App\Notifications\GlobalVendorRejectedNotification;
use App\Notifications\GlobalVendorRequestNotification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class GlobalVendorNotificationsTest extends TestCase
{
    use RefreshDatabase;

    // ─── GlobalVendorRequestNotification ────────────────────────────────

    public function test_request_via_defaults_to_database_and_mail(): void
    {
        $user = User::factory()->create();
        $vendor = Vendor::factory()->pendingApproval()->create();

        $notification = new GlobalVendorRequestNotification($vendor);
        $channels = $notification->via($user);

        $this->assertContains('database', $channels);
        $this->assertContains('mail', $channels);
    }

    public function test_request_via_respects_disabled_global_preferences(): void
    {
        $user = User::factory()->create();
        $vendor = Vendor::factory()->pendingApproval()->create();

        NotificationPreference::create([
            'user_id' => $user->id,
            'location_id' => null,
            'notification_type' => 'global_vendor_approval',
            'email_enabled' => false,
            'in_app_enabled' => false,
        ]);

        $notification = new GlobalVendorRequestNotification($vendor);
        $channels = $notification->via($user);

        $this->assertEmpty($channels);
    }

    public function test_request_to_mail_includes_requesting_user_and_location(): void
    {
        $requestingUser = User::factory()->create(['name' => 'Jane Requester']);
        $location = Location::factory()->create(['name' => 'Main Lab']);
        $vendor = Vendor::factory()->pendingApproval()->create([
            'name' => 'Acme Supplies',
            'created_by_user_id' => $requestingUser->id,
            'location_id' => $location->id,
        ]);

        $notification = new GlobalVendorRequestNotification($vendor);
        $mailMessage = $notification->toMail($requestingUser);

        $this->assertStringContainsString('Acme Supplies', $mailMessage->subject);
        // Intro lines contain requesting user and location
        $body = implode(' ', $mailMessage->introLines);
        $this->assertStringContainsString('Jane Requester', $body);
        $this->assertStringContainsString('Main Lab', $body);
        $this->assertStringContainsString('/admin/global-vendor-requests', $mailMessage->actionUrl);
    }

    public function test_request_to_array_contains_required_fields(): void
    {
        $requestingUser = User::factory()->create(['name' => 'Jane Requester']);
        $location = Location::factory()->create(['name' => 'Main Lab']);
        $vendor = Vendor::factory()->pendingApproval()->create([
            'name' => 'Acme Supplies',
            'created_by_user_id' => $requestingUser->id,
            'location_id' => $location->id,
        ]);

        $notification = new GlobalVendorRequestNotification($vendor);
        $array = $notification->toArray($requestingUser);

        $this->assertEquals('global_vendor_request', $array['type']);
        $this->assertEquals($vendor->id, $array['vendor_id']);
        $this->assertEquals('Acme Supplies', $array['vendor_name']);
        $this->assertEquals($requestingUser->id, $array['requesting_user_id']);
        $this->assertEquals('Jane Requester', $array['requesting_user_name']);
        $this->assertEquals($location->id, $array['requesting_location_id']);
        $this->assertEquals('Main Lab', $array['requesting_location_name']);
        $this->assertStringContainsString('/admin/global-vendor-requests', $array['url']);
        $this->assertStringContainsString('Acme Supplies', $array['message']);
    }

    // ─── GlobalVendorApprovedNotification ───────────────────────────────

    public function test_approved_via_defaults_to_database_and_mail(): void
    {
        $user = User::factory()->create();
        $reviewer = User::factory()->create();
        $vendor = Vendor::factory()->create([
            'global_approval_status' => 'approved',
            'global_approval_reviewed_by' => $reviewer->id,
        ]);

        $notification = new GlobalVendorApprovedNotification($vendor);
        $channels = $notification->via($user);

        $this->assertContains('database', $channels);
        $this->assertContains('mail', $channels);
    }

    public function test_approved_via_respects_disabled_global_preferences(): void
    {
        $user = User::factory()->create();
        $vendor = Vendor::factory()->create([
            'global_approval_status' => 'approved',
        ]);

        NotificationPreference::create([
            'user_id' => $user->id,
            'location_id' => null,
            'notification_type' => 'global_vendor_approval',
            'email_enabled' => false,
            'in_app_enabled' => false,
        ]);

        $notification = new GlobalVendorApprovedNotification($vendor);
        $channels = $notification->via($user);

        $this->assertEmpty($channels);
    }

    public function test_approved_to_mail_includes_reviewer_notes(): void
    {
        $reviewer = User::factory()->create();
        $vendor = Vendor::factory()->create([
            'name' => 'Acme Supplies',
            'global_approval_status' => 'approved',
            'global_approval_reviewed_by' => $reviewer->id,
            'global_approval_notes' => 'Looks good, approved!',
        ]);

        $notification = new GlobalVendorApprovedNotification($vendor);
        $mailMessage = $notification->toMail($vendor->createdBy);

        $this->assertStringContainsString('Acme Supplies', $mailMessage->subject);
        $body = implode(' ', $mailMessage->introLines);
        $this->assertStringContainsString('approved', $body);
        $this->assertStringContainsString('Looks good, approved!', $body);
        $this->assertStringContainsString('/vendors/' . $vendor->id, $mailMessage->actionUrl);
    }

    public function test_approved_to_mail_without_notes(): void
    {
        $reviewer = User::factory()->create();
        $vendor = Vendor::factory()->create([
            'name' => 'Acme Supplies',
            'global_approval_status' => 'approved',
            'global_approval_reviewed_by' => $reviewer->id,
            'global_approval_notes' => null,
        ]);

        $notification = new GlobalVendorApprovedNotification($vendor);
        $mailMessage = $notification->toMail($vendor->createdBy);

        $body = implode(' ', $mailMessage->introLines);
        $this->assertStringNotContainsString('Reviewer notes:', $body);
    }

    public function test_approved_to_array_contains_required_fields(): void
    {
        $reviewer = User::factory()->create(['name' => 'Admin Bob']);
        $vendor = Vendor::factory()->create([
            'name' => 'Acme Supplies',
            'global_approval_status' => 'approved',
            'global_approval_reviewed_by' => $reviewer->id,
            'global_approval_notes' => 'All good',
        ]);

        $notification = new GlobalVendorApprovedNotification($vendor);
        $array = $notification->toArray($vendor->createdBy);

        $this->assertEquals('global_vendor_approved', $array['type']);
        $this->assertEquals($vendor->id, $array['vendor_id']);
        $this->assertEquals('Acme Supplies', $array['vendor_name']);
        $this->assertEquals($reviewer->id, $array['reviewed_by_id']);
        $this->assertEquals('Admin Bob', $array['reviewed_by_name']);
        $this->assertEquals('All good', $array['notes']);
        $this->assertStringContainsString('/vendors/' . $vendor->id, $array['url']);
        $this->assertStringContainsString('approved', $array['message']);
    }

    // ─── GlobalVendorRejectedNotification ───────────────────────────────

    public function test_rejected_via_defaults_to_database_and_mail(): void
    {
        $user = User::factory()->create();
        $reviewer = User::factory()->create();
        $vendor = Vendor::factory()->create([
            'global_approval_status' => 'rejected',
            'global_approval_reviewed_by' => $reviewer->id,
        ]);

        $notification = new GlobalVendorRejectedNotification($vendor);
        $channels = $notification->via($user);

        $this->assertContains('database', $channels);
        $this->assertContains('mail', $channels);
    }

    public function test_rejected_via_respects_disabled_global_preferences(): void
    {
        $user = User::factory()->create();
        $vendor = Vendor::factory()->create([
            'global_approval_status' => 'rejected',
        ]);

        NotificationPreference::create([
            'user_id' => $user->id,
            'location_id' => null,
            'notification_type' => 'global_vendor_approval',
            'email_enabled' => false,
            'in_app_enabled' => false,
        ]);

        $notification = new GlobalVendorRejectedNotification($vendor);
        $channels = $notification->via($user);

        $this->assertEmpty($channels);
    }

    public function test_rejected_to_mail_includes_rejection_reason(): void
    {
        $reviewer = User::factory()->create();
        $vendor = Vendor::factory()->create([
            'name' => 'Acme Supplies',
            'global_approval_status' => 'rejected',
            'global_approval_reviewed_by' => $reviewer->id,
            'global_approval_notes' => 'Duplicate vendor exists',
        ]);

        $notification = new GlobalVendorRejectedNotification($vendor);
        $mailMessage = $notification->toMail($vendor->createdBy);

        $this->assertStringContainsString('Rejected', $mailMessage->subject);
        $body = implode(' ', $mailMessage->introLines);
        $this->assertStringContainsString('rejected', $body);
        $this->assertStringContainsString('Duplicate vendor exists', $body);
        $this->assertStringContainsString('remain as a local vendor', $body);
        $this->assertStringContainsString('/vendors/' . $vendor->id, $mailMessage->actionUrl);
    }

    public function test_rejected_to_mail_without_notes(): void
    {
        $reviewer = User::factory()->create();
        $vendor = Vendor::factory()->create([
            'name' => 'Acme Supplies',
            'global_approval_status' => 'rejected',
            'global_approval_reviewed_by' => $reviewer->id,
            'global_approval_notes' => null,
        ]);

        $notification = new GlobalVendorRejectedNotification($vendor);
        $mailMessage = $notification->toMail($vendor->createdBy);

        $body = implode(' ', $mailMessage->introLines);
        $this->assertStringNotContainsString('Reason:', $body);
    }

    public function test_rejected_to_array_contains_required_fields(): void
    {
        $reviewer = User::factory()->create(['name' => 'Admin Bob']);
        $vendor = Vendor::factory()->create([
            'name' => 'Acme Supplies',
            'global_approval_status' => 'rejected',
            'global_approval_reviewed_by' => $reviewer->id,
            'global_approval_notes' => 'Not needed',
        ]);

        $notification = new GlobalVendorRejectedNotification($vendor);
        $array = $notification->toArray($vendor->createdBy);

        $this->assertEquals('global_vendor_rejected', $array['type']);
        $this->assertEquals($vendor->id, $array['vendor_id']);
        $this->assertEquals('Acme Supplies', $array['vendor_name']);
        $this->assertEquals($reviewer->id, $array['reviewed_by_id']);
        $this->assertEquals('Admin Bob', $array['reviewed_by_name']);
        $this->assertEquals('Not needed', $array['notes']);
        $this->assertStringContainsString('/vendors/' . $vendor->id, $array['url']);
        $this->assertStringContainsString('rejected', $array['message']);
    }

    public function test_approved_via_uses_global_preference_not_location(): void
    {
        $user = User::factory()->create();
        $location = Location::factory()->create();
        $vendor = Vendor::factory()->create([
            'global_approval_status' => 'approved',
            'location_id' => $location->id,
        ]);

        // Disable at location level
        NotificationPreference::create([
            'user_id' => $user->id,
            'location_id' => $location->id,
            'notification_type' => 'global_vendor_approval',
            'email_enabled' => false,
            'in_app_enabled' => false,
        ]);

        // Enable at global level (null location)
        NotificationPreference::create([
            'user_id' => $user->id,
            'location_id' => null,
            'notification_type' => 'global_vendor_approval',
            'email_enabled' => true,
            'in_app_enabled' => true,
        ]);

        // The notification passes null for location, so only global prefs apply
        $notification = new GlobalVendorApprovedNotification($vendor);
        $channels = $notification->via($user);

        $this->assertContains('database', $channels);
        $this->assertContains('mail', $channels);
    }
}
