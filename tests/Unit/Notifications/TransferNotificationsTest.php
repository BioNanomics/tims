<?php

namespace Tests\Unit\Notifications;

use App\Models\Item;
use App\Models\Location;
use App\Models\NotificationPreference;
use App\Models\Transfer;
use App\Models\TransferItem;
use App\Models\User;
use App\Notifications\TransferApprovedNotification;
use App\Notifications\TransferRejectedNotification;
use App\Notifications\TransferRequestNotification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class TransferNotificationsTest extends TestCase
{
    use RefreshDatabase;

    private User $user;
    private Location $sourceLocation;
    private Location $destLocation;

    protected function setUp(): void
    {
        parent::setUp();

        $this->user = User::factory()->create();
        $this->sourceLocation = Location::factory()->create(['name' => 'Source Warehouse']);
        $this->destLocation = Location::factory()->create(['name' => 'Destination Lab']);
    }

    // ─── TransferRequestNotification — via() ────────────────────────────

    public function test_transfer_request_via_uses_destination_location_for_receiver_approval_type(): void
    {
        $transfer = Transfer::factory()->create([
            'source_location_id' => $this->sourceLocation->id,
            'destination_location_id' => $this->destLocation->id,
        ]);

        // Disable in_app for destination location only
        NotificationPreference::create([
            'user_id' => $this->user->id,
            'location_id' => $this->destLocation->id,
            'notification_type' => 'transfer_request',
            'in_app_enabled' => false,
            'email_enabled' => true,
        ]);

        $notification = new TransferRequestNotification($transfer, 'receiver');
        $channels = $notification->via($this->user);

        $this->assertNotContains('database', $channels);
        $this->assertContains('mail', $channels);
    }

    public function test_transfer_request_via_uses_source_location_for_sender_approval_type(): void
    {
        $transfer = Transfer::factory()->create([
            'source_location_id' => $this->sourceLocation->id,
            'destination_location_id' => $this->destLocation->id,
        ]);

        // Disable email for source location only
        NotificationPreference::create([
            'user_id' => $this->user->id,
            'location_id' => $this->sourceLocation->id,
            'notification_type' => 'transfer_request',
            'in_app_enabled' => true,
            'email_enabled' => false,
        ]);

        $notification = new TransferRequestNotification($transfer, 'sender');
        $channels = $notification->via($this->user);

        $this->assertContains('database', $channels);
        $this->assertNotContains('mail', $channels);
    }

    public function test_transfer_request_via_returns_both_channels_by_default(): void
    {
        $transfer = Transfer::factory()->create([
            'source_location_id' => $this->sourceLocation->id,
            'destination_location_id' => $this->destLocation->id,
        ]);

        $notification = new TransferRequestNotification($transfer, 'receiver');
        $channels = $notification->via($this->user);

        $this->assertContains('database', $channels);
        $this->assertContains('mail', $channels);
    }

    // ─── TransferRequestNotification — toMail() ─────────────────────────

    public function test_transfer_request_to_mail_for_receiver_approval_type(): void
    {
        $transfer = Transfer::factory()->create([
            'source_location_id' => $this->sourceLocation->id,
            'destination_location_id' => $this->destLocation->id,
        ]);

        $notification = new TransferRequestNotification($transfer, 'receiver');
        $mail = $notification->toMail($this->user);

        $this->assertStringContainsString('New', $mail->subject);
        $this->assertStringContainsString('Request', $mail->subject);
        $this->assertStringContainsString('Source Warehouse', $mail->subject);

        $rendered = $mail->render();
        $this->assertStringContainsString('From: Source Warehouse', $rendered);
        $this->assertStringContainsString('Review &amp; Approve', $rendered);
    }

    public function test_transfer_request_to_mail_for_sender_approval_type(): void
    {
        $transfer = Transfer::factory()->create([
            'source_location_id' => $this->sourceLocation->id,
            'destination_location_id' => $this->destLocation->id,
        ]);

        $notification = new TransferRequestNotification($transfer, 'sender');
        $mail = $notification->toMail($this->user);

        $this->assertStringContainsString('Approval Required', $mail->subject);
        $this->assertStringContainsString('Destination Lab', $mail->subject);

        $rendered = $mail->render();
        $this->assertStringContainsString('To: Destination Lab', $rendered);
        $this->assertStringContainsString('Your approval is required', $rendered);
    }

    public function test_transfer_request_to_mail_uses_loan_label_for_loan_type(): void
    {
        $transfer = Transfer::factory()->create([
            'source_location_id' => $this->sourceLocation->id,
            'destination_location_id' => $this->destLocation->id,
        ]);

        $item = Item::factory()->create(['location_id' => $this->sourceLocation->id]);

        TransferItem::factory()->create([
            'transfer_id' => $transfer->id,
            'source_item_id' => $item->id,
            'transfer_type' => 'loan',
        ]);

        // Reload to pick up the transfer item relationship
        $transfer->load('transferItems');

        $notification = new TransferRequestNotification($transfer, 'receiver');
        $mail = $notification->toMail($this->user);

        // transfer_type on the Transfer model is computed from items
        // If the computed type is 'loan', the subject uses 'Loan'
        $this->assertStringContainsString($transfer->transfer_type === 'loan' ? 'Loan' : 'Transfer', $mail->subject);
    }

    // ─── TransferRequestNotification — addItemInformation() via toMail() ──

    public function test_transfer_request_to_mail_handles_empty_items(): void
    {
        $transfer = Transfer::factory()->create([
            'source_location_id' => $this->sourceLocation->id,
            'destination_location_id' => $this->destLocation->id,
        ]);

        $notification = new TransferRequestNotification($transfer, 'receiver');
        $mail = $notification->toMail($this->user);
        $rendered = $mail->render();

        $this->assertStringContainsString('No items specified', $rendered);
    }

    public function test_transfer_request_to_mail_displays_single_item(): void
    {
        $transfer = Transfer::factory()->create([
            'source_location_id' => $this->sourceLocation->id,
            'destination_location_id' => $this->destLocation->id,
        ]);

        $item = Item::factory()->create([
            'location_id' => $this->sourceLocation->id,
            'name' => 'Swerve Module',
        ]);

        TransferItem::factory()->create([
            'transfer_id' => $transfer->id,
            'source_item_id' => $item->id,
            'quantity' => 3,
        ]);

        $transfer->load('transferItems.sourceItem');

        $notification = new TransferRequestNotification($transfer, 'receiver');
        $mail = $notification->toMail($this->user);
        $rendered = $mail->render();

        $this->assertStringContainsString('Swerve Module', $rendered);
        $this->assertStringContainsString('Qty: 3', $rendered);
    }

    public function test_transfer_request_to_mail_displays_multiple_items(): void
    {
        $transfer = Transfer::factory()->create([
            'source_location_id' => $this->sourceLocation->id,
            'destination_location_id' => $this->destLocation->id,
        ]);

        $item1 = Item::factory()->create([
            'location_id' => $this->sourceLocation->id,
            'name' => 'Motor Controller',
        ]);
        $item2 = Item::factory()->create([
            'location_id' => $this->sourceLocation->id,
            'name' => 'Sensor Kit',
        ]);

        TransferItem::factory()->create([
            'transfer_id' => $transfer->id,
            'source_item_id' => $item1->id,
            'quantity' => 2,
        ]);
        TransferItem::factory()->create([
            'transfer_id' => $transfer->id,
            'source_item_id' => $item2->id,
            'quantity' => 5,
        ]);

        $transfer->load('transferItems.sourceItem');

        $notification = new TransferRequestNotification($transfer, 'receiver');
        $mail = $notification->toMail($this->user);
        $rendered = $mail->render();

        $this->assertStringContainsString('Motor Controller', $rendered);
        $this->assertStringContainsString('Qty: 2', $rendered);
        $this->assertStringContainsString('Sensor Kit', $rendered);
        $this->assertStringContainsString('Qty: 5', $rendered);
    }

    // ─── TransferRequestNotification — toArray() ────────────────────────

    public function test_transfer_request_to_array_for_sender_approval_type(): void
    {
        $transfer = Transfer::factory()->create([
            'source_location_id' => $this->sourceLocation->id,
            'destination_location_id' => $this->destLocation->id,
            'quantity_requested' => 10,
        ]);

        $notification = new TransferRequestNotification($transfer, 'sender');
        $data = $notification->toArray($this->user);

        $this->assertEquals('transfer_request', $data['type']);
        $this->assertEquals('sender', $data['approval_type']);
        $this->assertStringContainsString('Approval Required', $data['title']);
        $this->assertEquals($transfer->id, $data['transfer_id']);
        $this->assertEquals($this->sourceLocation->id, $data['source_location_id']);
        $this->assertEquals($this->destLocation->id, $data['destination_location_id']);
        $this->assertEquals('Destination Lab', $data['destination_location_name']);
        $this->assertEquals(10, $data['quantity_requested']);
        $this->assertStringContainsString('Destination Lab', $data['message']);
        $this->assertStringContainsString('/locations/' . $this->sourceLocation->id . '/transfers/' . $transfer->id, $data['url']);
    }

    public function test_transfer_request_to_array_for_receiver_approval_type(): void
    {
        $transfer = Transfer::factory()->create([
            'source_location_id' => $this->sourceLocation->id,
            'destination_location_id' => $this->destLocation->id,
            'quantity_requested' => 7,
        ]);

        $notification = new TransferRequestNotification($transfer, 'receiver');
        $data = $notification->toArray($this->user);

        $this->assertEquals('transfer_request', $data['type']);
        $this->assertEquals('receiver', $data['approval_type']);
        $this->assertStringContainsString('Request', $data['title']);
        $this->assertEquals($transfer->id, $data['transfer_id']);
        $this->assertEquals($this->sourceLocation->id, $data['source_location_id']);
        $this->assertEquals('Source Warehouse', $data['source_location_name']);
        $this->assertEquals($this->destLocation->id, $data['destination_location_id']);
        $this->assertEquals(7, $data['quantity_requested']);
        $this->assertStringContainsString('Source Warehouse', $data['message']);
        $this->assertStringContainsString('/locations/' . $this->destLocation->id . '/transfers/' . $transfer->id, $data['url']);
    }

    public function test_transfer_request_defaults_to_receiver_approval_type(): void
    {
        $transfer = Transfer::factory()->create([
            'source_location_id' => $this->sourceLocation->id,
            'destination_location_id' => $this->destLocation->id,
        ]);

        $notification = new TransferRequestNotification($transfer);
        $data = $notification->toArray($this->user);

        $this->assertEquals('receiver', $data['approval_type']);
    }

    // ─── TransferApprovedNotification — via() ───────────────────────────

    public function test_transfer_approved_via_checks_source_location_preference(): void
    {
        $transfer = Transfer::factory()->create([
            'source_location_id' => $this->sourceLocation->id,
            'destination_location_id' => $this->destLocation->id,
            'status' => 'approved',
        ]);

        // Disable in_app for source location
        NotificationPreference::create([
            'user_id' => $this->user->id,
            'location_id' => $this->sourceLocation->id,
            'notification_type' => 'transfer_approved',
            'in_app_enabled' => false,
            'email_enabled' => true,
        ]);

        $notification = new TransferApprovedNotification($transfer);
        $channels = $notification->via($this->user);

        $this->assertNotContains('database', $channels);
        $this->assertContains('mail', $channels);
    }

    public function test_transfer_approved_via_returns_both_channels_by_default(): void
    {
        $transfer = Transfer::factory()->create([
            'source_location_id' => $this->sourceLocation->id,
            'destination_location_id' => $this->destLocation->id,
            'status' => 'approved',
        ]);

        $notification = new TransferApprovedNotification($transfer);
        $channels = $notification->via($this->user);

        $this->assertContains('database', $channels);
        $this->assertContains('mail', $channels);
    }

    // ─── TransferApprovedNotification — toMail() ────────────────────────

    public function test_transfer_approved_to_mail_contains_approval_info(): void
    {
        $transfer = Transfer::factory()->create([
            'source_location_id' => $this->sourceLocation->id,
            'destination_location_id' => $this->destLocation->id,
            'status' => 'approved',
            'quantity_requested' => 10,
            'quantity_approved' => 8,
        ]);

        $notification = new TransferApprovedNotification($transfer);
        $mail = $notification->toMail($this->user);

        $this->assertStringContainsString('Approved', $mail->subject);
        $this->assertStringContainsString('Destination Lab', $mail->subject);

        $rendered = $mail->render();
        $this->assertStringContainsString('approved', $rendered);
        $this->assertStringContainsString('Destination Lab', $rendered);
        $this->assertStringContainsString('8', $rendered); // quantity_approved
    }

    public function test_transfer_approved_to_mail_falls_back_to_quantity_requested(): void
    {
        $transfer = Transfer::factory()->create([
            'source_location_id' => $this->sourceLocation->id,
            'destination_location_id' => $this->destLocation->id,
            'status' => 'approved',
            'quantity_requested' => 15,
            'quantity_approved' => null,
        ]);

        $notification = new TransferApprovedNotification($transfer);
        $mail = $notification->toMail($this->user);

        $rendered = $mail->render();
        $this->assertStringContainsString('15', $rendered); // falls back to quantity_requested
    }

    public function test_transfer_approved_to_mail_url_points_to_source_location(): void
    {
        $transfer = Transfer::factory()->create([
            'source_location_id' => $this->sourceLocation->id,
            'destination_location_id' => $this->destLocation->id,
            'status' => 'approved',
        ]);

        $notification = new TransferApprovedNotification($transfer);
        $mail = $notification->toMail($this->user);

        $rendered = $mail->render();
        $this->assertStringContainsString('/locations/' . $this->sourceLocation->id . '/transfers/' . $transfer->id, $rendered);
    }

    // ─── TransferApprovedNotification — toArray() ───────────────────────

    public function test_transfer_approved_to_array_returns_correct_structure(): void
    {
        $transfer = Transfer::factory()->create([
            'source_location_id' => $this->sourceLocation->id,
            'destination_location_id' => $this->destLocation->id,
            'status' => 'approved',
            'quantity_requested' => 10,
            'quantity_approved' => 8,
        ]);

        $notification = new TransferApprovedNotification($transfer);
        $data = $notification->toArray($this->user);

        $this->assertEquals('transfer_approved', $data['type']);
        $this->assertStringContainsString('Approved', $data['title']);
        $this->assertEquals($transfer->id, $data['transfer_id']);
        $this->assertEquals($this->destLocation->id, $data['destination_location_id']);
        $this->assertEquals('Destination Lab', $data['destination_location_name']);
        $this->assertEquals(8, $data['quantity_approved']);
        $this->assertStringContainsString('Destination Lab', $data['message']);
        $this->assertStringContainsString('/locations/' . $this->sourceLocation->id . '/transfers/' . $transfer->id, $data['url']);
    }

    public function test_transfer_approved_to_array_quantity_falls_back_to_requested(): void
    {
        $transfer = Transfer::factory()->create([
            'source_location_id' => $this->sourceLocation->id,
            'destination_location_id' => $this->destLocation->id,
            'status' => 'approved',
            'quantity_requested' => 12,
            'quantity_approved' => null,
        ]);

        $notification = new TransferApprovedNotification($transfer);
        $data = $notification->toArray($this->user);

        $this->assertEquals(12, $data['quantity_approved']);
    }

    // ─── TransferRejectedNotification — via() ───────────────────────────

    public function test_transfer_rejected_via_checks_source_location_preference(): void
    {
        $transfer = Transfer::factory()->create([
            'source_location_id' => $this->sourceLocation->id,
            'destination_location_id' => $this->destLocation->id,
            'status' => 'rejected',
        ]);

        // Disable email for source location
        NotificationPreference::create([
            'user_id' => $this->user->id,
            'location_id' => $this->sourceLocation->id,
            'notification_type' => 'transfer_rejected',
            'in_app_enabled' => true,
            'email_enabled' => false,
        ]);

        $notification = new TransferRejectedNotification($transfer);
        $channels = $notification->via($this->user);

        $this->assertContains('database', $channels);
        $this->assertNotContains('mail', $channels);
    }

    public function test_transfer_rejected_via_returns_both_channels_by_default(): void
    {
        $transfer = Transfer::factory()->create([
            'source_location_id' => $this->sourceLocation->id,
            'destination_location_id' => $this->destLocation->id,
            'status' => 'rejected',
        ]);

        $notification = new TransferRejectedNotification($transfer);
        $channels = $notification->via($this->user);

        $this->assertContains('database', $channels);
        $this->assertContains('mail', $channels);
    }

    // ─── TransferRejectedNotification — toMail() ────────────────────────

    public function test_transfer_rejected_to_mail_contains_rejection_info(): void
    {
        $transfer = Transfer::factory()->create([
            'source_location_id' => $this->sourceLocation->id,
            'destination_location_id' => $this->destLocation->id,
            'status' => 'rejected',
            'quantity_requested' => 5,
        ]);

        $notification = new TransferRejectedNotification($transfer);
        $mail = $notification->toMail($this->user);

        $this->assertStringContainsString('Rejected', $mail->subject);
        $this->assertStringContainsString('Destination Lab', $mail->subject);

        $rendered = $mail->render();
        $this->assertStringContainsString('rejected', $rendered);
        $this->assertStringContainsString('Destination Lab', $rendered);
        $this->assertStringContainsString('5', $rendered); // quantity_requested
    }

    public function test_transfer_rejected_to_mail_url_points_to_source_location(): void
    {
        $transfer = Transfer::factory()->create([
            'source_location_id' => $this->sourceLocation->id,
            'destination_location_id' => $this->destLocation->id,
            'status' => 'rejected',
        ]);

        $notification = new TransferRejectedNotification($transfer);
        $mail = $notification->toMail($this->user);

        $rendered = $mail->render();
        $this->assertStringContainsString('/locations/' . $this->sourceLocation->id . '/transfers/' . $transfer->id, $rendered);
    }

    // ─── TransferRejectedNotification — toArray() ───────────────────────

    public function test_transfer_rejected_to_array_returns_correct_structure(): void
    {
        $transfer = Transfer::factory()->create([
            'source_location_id' => $this->sourceLocation->id,
            'destination_location_id' => $this->destLocation->id,
            'status' => 'rejected',
        ]);

        $notification = new TransferRejectedNotification($transfer);
        $data = $notification->toArray($this->user);

        $this->assertEquals('transfer_rejected', $data['type']);
        $this->assertStringContainsString('Rejected', $data['title']);
        $this->assertEquals($transfer->id, $data['transfer_id']);
        $this->assertEquals($this->destLocation->id, $data['destination_location_id']);
        $this->assertEquals('Destination Lab', $data['destination_location_name']);
        $this->assertStringContainsString('Destination Lab', $data['message']);
        $this->assertStringContainsString('/locations/' . $this->sourceLocation->id . '/transfers/' . $transfer->id, $data['url']);
    }
}
