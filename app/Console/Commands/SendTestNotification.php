<?php

namespace App\Console\Commands;

use App\Models\AccessRequest;
use App\Models\Item;
use App\Models\ItemCheckout;
use App\Models\Location;
use App\Models\LocationPendingJoin;
use App\Models\Transfer;
use App\Models\TrustBalanceAdjustmentRequest;
use App\Models\TrustRelationship;
use App\Models\User;
use App\Models\Vendor;
use App\Notifications\AccessRequestNotification;
use App\Notifications\CheckoutOverdueNotification;
use App\Notifications\GlobalVendorApprovedNotification;
use App\Notifications\GlobalVendorRejectedNotification;
use App\Notifications\GlobalVendorRequestNotification;
use App\Notifications\LocationMemberInvitationNotification;
use App\Notifications\LowStockNotification;
use App\Notifications\TransferApprovedNotification;
use App\Notifications\TransferRejectedNotification;
use App\Notifications\TransferRequestNotification;
use App\Notifications\TrustBalanceAdjustmentApprovedNotification;
use App\Notifications\TrustBalanceAdjustmentRejectedNotification;
use App\Notifications\TrustBalanceAdjustmentRequestNotification;
use App\Notifications\TrustRequestNotification;
use App\Notifications\WeeklyLowStockSummaryNotification;
use Illuminate\Console\Command;

class SendTestNotification extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'notification:test 
                            {type? : The notification type to send}
                            {--user= : The user ID to send the notification to (defaults to first user)}
                            {--list : List all available notification types}';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Send a test notification to a user';

    /**
     * Available notification types and their handlers.
     */
    protected array $notificationTypes = [
        'low_stock' => 'sendLowStockNotification',
        'transfer_request' => 'sendTransferRequestNotification',
        'transfer_approved' => 'sendTransferApprovedNotification',
        'transfer_rejected' => 'sendTransferRejectedNotification',
        'access_request' => 'sendAccessRequestNotification',
        'checkout_overdue' => 'sendCheckoutOverdueNotification',
        'trust_request' => 'sendTrustRequestNotification',
        'global_vendor_request' => 'sendGlobalVendorRequestNotification',
        'global_vendor_approved' => 'sendGlobalVendorApprovedNotification',
        'global_vendor_rejected' => 'sendGlobalVendorRejectedNotification',
        'member_invitation' => 'sendMemberInvitationNotification',
        'trust_balance_adjustment_request' => 'sendTrustBalanceAdjustmentRequestNotification',
        'trust_balance_adjustment_approved' => 'sendTrustBalanceAdjustmentApprovedNotification',
        'trust_balance_adjustment_rejected' => 'sendTrustBalanceAdjustmentRejectedNotification',
        'weekly_low_stock_summary' => 'sendWeeklyLowStockSummaryNotification',
    ];

    /**
     * Execute the console command.
     */
    public function handle(): int
    {
        if ($this->option('list')) {
            $this->listNotificationTypes();
            return 0;
        }

        $type = $this->argument('type');

        if (!$type) {
            $type = $this->choice(
                'Which notification type would you like to send?',
                array_keys($this->notificationTypes)
            );
        }

        if (!isset($this->notificationTypes[$type])) {
            $this->error("Invalid notification type: {$type}");
            $this->info('Run with --list to see available types');
            return 1;
        }

        $user = $this->getUser();
        if (!$user) {
            $this->error('No users found in the database. Please create a user first.');
            return 1;
        }

        $this->info("Sending {$type} notification to {$user->name} ({$user->email})...");

        try {
            $method = $this->notificationTypes[$type];
            $this->$method($user);

            $this->newLine();
            $this->info('✓ Notification sent successfully!');
            $this->newLine();
            $this->showVerificationInstructions($user);

            return 0;
        } catch (\Exception $e) {
            $this->error('Failed to send notification: ' . $e->getMessage());
            $this->error($e->getTraceAsString());
            return 1;
        }
    }

    /**
     * List all available notification types.
     */
    protected function listNotificationTypes(): void
    {
        $this->info('Available notification types:');
        $this->newLine();

        foreach (array_keys($this->notificationTypes) as $type) {
            $this->line("  • {$type}");
        }

        $this->newLine();
        $this->info('Usage: php artisan notification:test {type} [--user=ID]');
        $this->info('Example: php artisan notification:test low_stock --user=1');
    }

    /**
     * Get the user to send the notification to.
     */
    protected function getUser(): ?User
    {
        $userId = $this->option('user');

        if ($userId) {
            return User::find($userId);
        }

        return User::first();
    }

    /**
     * Show instructions for verifying the notification.
     */
    protected function showVerificationInstructions(User $user): void
    {
        $this->info('To verify the notification was sent:');
        $this->newLine();
        $this->line('  1. Check in the browser (if queue worker is running):');
        $this->line('     - Log in as the user and check the notifications bell icon');
        $this->newLine();
        $this->line('  2. Check via Tinker:');
        $this->line('     php artisan tinker');
        $this->line("     >>> \$user = User::find({$user->id});");
        $this->line('     >>> $user->unreadNotifications;');
        $this->newLine();
        $this->line('  3. Check the database:');
        $this->line('     php artisan tinker');
        $this->line("     >>> DB::table('notifications')->where('notifiable_id', {$user->id})->latest()->first();");
        $this->newLine();
        $this->warn('Note: If using queues, make sure the queue worker is running:');
        $this->line('     php artisan queue:work');
    }

    /**
     * Send a low stock notification.
     */
    protected function sendLowStockNotification(User $user): void
    {
        $item = Item::first();

        if (!$item) {
            $this->warn('No items found. Creating a test item...');
            $location = $this->getOrCreateLocation($user);
            $item = Item::create([
                'location_id' => $location->id,
                'name' => 'Test Item - Low Stock',
                'quantity_on_hand' => 5,
                'restock_threshold' => 10,
            ]);
            $this->info("Created test item: {$item->name}");
        }

        $user->notify(new LowStockNotification($item));
        $this->line("Sent low stock notification for item: {$item->name}");
    }

    /**
     * Send a transfer request notification.
     */
    protected function sendTransferRequestNotification(User $user): void
    {
        $transfer = Transfer::first();

        if (!$transfer) {
            $this->warn('No transfers found. Creating a test transfer...');
            $sourceLocation = $this->getOrCreateLocation($user);
            $destLocation = Location::where('id', '!=', $sourceLocation->id)->first()
                ?? Location::factory()->create(['name' => 'Test Destination Location']);

            $transfer = Transfer::create([
                'source_location_id' => $sourceLocation->id,
                'destination_location_id' => $destLocation->id,
                'status' => 'pending',
                'quantity_requested' => 10,
                'requested_by_user_id' => $user->id,
            ]);
            $this->info("Created test transfer from {$sourceLocation->name} to {$destLocation->name}");
        }

        $user->notify(new TransferRequestNotification($transfer, 'receiver'));
        $this->line("Sent transfer request notification for transfer ID: {$transfer->id}");
    }

    /**
     * Send a transfer approved notification.
     */
    protected function sendTransferApprovedNotification(User $user): void
    {
        $transfer = Transfer::where('status', 'approved')->first() ?? Transfer::first();

        if (!$transfer) {
            $this->warn('No transfers found. Creating a test transfer...');
            $sourceLocation = $this->getOrCreateLocation($user);
            $destLocation = Location::where('id', '!=', $sourceLocation->id)->first()
                ?? Location::factory()->create(['name' => 'Test Destination Location']);

            $transfer = Transfer::create([
                'source_location_id' => $sourceLocation->id,
                'destination_location_id' => $destLocation->id,
                'status' => 'approved',
                'quantity_requested' => 10,
                'quantity_approved' => 10,
                'requested_by_user_id' => $user->id,
                'approved_by_user_id' => $user->id,
            ]);
            $this->info("Created test approved transfer");
        }

        $user->notify(new TransferApprovedNotification($transfer));
        $this->line("Sent transfer approved notification for transfer ID: {$transfer->id}");
    }

    /**
     * Send a transfer rejected notification.
     */
    protected function sendTransferRejectedNotification(User $user): void
    {
        $transfer = Transfer::where('status', 'rejected')->first() ?? Transfer::first();

        if (!$transfer) {
            $this->warn('No transfers found. Creating a test transfer...');
            $sourceLocation = $this->getOrCreateLocation($user);
            $destLocation = Location::where('id', '!=', $sourceLocation->id)->first()
                ?? Location::factory()->create(['name' => 'Test Destination Location']);

            $transfer = Transfer::create([
                'source_location_id' => $sourceLocation->id,
                'destination_location_id' => $destLocation->id,
                'status' => 'rejected',
                'quantity_requested' => 10,
                'requested_by_user_id' => $user->id,
            ]);
            $this->info("Created test rejected transfer");
        }

        $user->notify(new TransferRejectedNotification($transfer));
        $this->line("Sent transfer rejected notification for transfer ID: {$transfer->id}");
    }

    /**
     * Send an access request notification.
     */
    protected function sendAccessRequestNotification(User $user): void
    {
        $accessRequest = AccessRequest::where('status', 'pending')->first();

        if (!$accessRequest) {
            $this->warn('No access requests found. Creating a test access request...');
            $location = $this->getOrCreateLocation($user);
            $requestingUser = User::where('id', '!=', $user->id)->first()
                ?? User::factory()->create(['name' => 'Test Requesting User']);

            $accessRequest = AccessRequest::create([
                'user_id' => $requestingUser->id,
                'location_id' => $location->id,
                'status' => 'pending',
                'message' => 'I would like to access this location for testing purposes.',
            ]);
            $this->info("Created test access request from {$requestingUser->name}");
        }

        $user->notify(new AccessRequestNotification($accessRequest));
        $this->line("Sent access request notification for request ID: {$accessRequest->id}");
    }

    /**
     * Send a checkout overdue notification.
     */
    protected function sendCheckoutOverdueNotification(User $user): void
    {
        $checkout = ItemCheckout::whereNull('returned_at')
            ->where('expected_return_at', '<', now())
            ->first();

        if (!$checkout) {
            $this->warn('No overdue checkouts found. Creating a test checkout...');
            $location = $this->getOrCreateLocation($user);
            $item = Item::where('location_id', $location->id)->first()
                ?? Item::create([
                    'location_id' => $location->id,
                    'name' => 'Test Checkout Item',
                    'quantity_on_hand' => 10,
                ]);

            $checkout = ItemCheckout::create([
                'item_id' => $item->id,
                'user_id' => $user->id,
                'quantity' => 1,
                'checked_out_at' => now()->subDays(10),
                'expected_return_at' => now()->subDays(3),
            ]);
            $this->info("Created test overdue checkout for item: {$item->name}");
        }

        $user->notify(new CheckoutOverdueNotification($checkout));
        $this->line("Sent checkout overdue notification for checkout ID: {$checkout->id}");
    }

    /**
     * Send a trust request notification.
     */
    protected function sendTrustRequestNotification(User $user): void
    {
        $trustRelationship = TrustRelationship::where('status', 'pending')->first();

        if (!$trustRelationship) {
            $this->warn('No trust relationships found. Creating a test trust relationship...');
            $requesterLocation = $this->getOrCreateLocation($user);
            $requestedLocation = Location::where('id', '!=', $requesterLocation->id)->first()
                ?? Location::factory()->create(['name' => 'Test Requested Location']);

            $trustRelationship = TrustRelationship::create([
                'requester_location_id' => $requesterLocation->id,
                'requested_location_id' => $requestedLocation->id,
                'status' => 'pending',
                'requested_at' => now(),
            ]);
            $this->info("Created test trust relationship request");
        }

        $user->notify(new TrustRequestNotification($trustRelationship));
        $this->line("Sent trust request notification for relationship ID: {$trustRelationship->id}");
    }

    /**
     * Send a global vendor request notification.
     */
    protected function sendGlobalVendorRequestNotification(User $user): void
    {
        $vendor = Vendor::where('global_approval_status', 'pending')->first();

        if (!$vendor) {
            $this->warn('No pending global vendor requests found. Creating a test vendor...');
            $vendor = Vendor::create([
                'name' => 'Test Global Vendor',
                'is_global' => false,
                'global_approval_status' => 'pending',
                'global_approval_requested_at' => now(),
                'created_by_user_id' => $user->id,
            ]);
            $this->info("Created test global vendor request: {$vendor->name}");
        }

        $user->notify(new GlobalVendorRequestNotification($vendor));
        $this->line("Sent global vendor request notification for vendor: {$vendor->name}");
    }

    /**
     * Send a global vendor approved notification.
     */
    protected function sendGlobalVendorApprovedNotification(User $user): void
    {
        $vendor = Vendor::where('global_approval_status', 'approved')->first() ?? Vendor::first();

        if (!$vendor) {
            $this->warn('No vendors found. Creating a test vendor...');
            $vendor = Vendor::create([
                'name' => 'Test Approved Vendor',
                'is_global' => true,
                'global_approval_status' => 'approved',
                'global_approval_requested_at' => now()->subDays(1),
                'global_approval_reviewed_at' => now(),
                'global_approval_reviewed_by' => $user->id,
                'created_by_user_id' => $user->id,
            ]);
            $this->info("Created test approved vendor: {$vendor->name}");
        }

        $user->notify(new GlobalVendorApprovedNotification($vendor));
        $this->line("Sent global vendor approved notification for vendor: {$vendor->name}");
    }

    /**
     * Send a global vendor rejected notification.
     */
    protected function sendGlobalVendorRejectedNotification(User $user): void
    {
        $vendor = Vendor::where('global_approval_status', 'rejected')->first() ?? Vendor::first();

        if (!$vendor) {
            $this->warn('No vendors found. Creating a test vendor...');
            $vendor = Vendor::create([
                'name' => 'Test Rejected Vendor',
                'is_global' => false,
                'global_approval_status' => 'rejected',
                'global_approval_requested_at' => now()->subDays(1),
                'global_approval_reviewed_at' => now(),
                'global_approval_reviewed_by' => $user->id,
                'created_by_user_id' => $user->id,
            ]);
            $this->info("Created test rejected vendor: {$vendor->name}");
        }

        $user->notify(new GlobalVendorRejectedNotification($vendor));
        $this->line("Sent global vendor rejected notification for vendor: {$vendor->name}");
    }

    /**
     * Send a member invitation notification.
     */
    protected function sendMemberInvitationNotification(User $user): void
    {
        $invitation = LocationPendingJoin::where('status', 'pending')
            ->where('type', 'invitation')
            ->first();

        if (!$invitation) {
            $this->warn('No pending invitations found. Creating a test invitation...');
            $location = $this->getOrCreateLocation($user);

            $invitation = LocationPendingJoin::create([
                'location_id' => $location->id,
                'type' => 'invitation',
                'email' => $user->email,
                'token' => \Str::random(32),
                'invited_by_user_id' => $user->id,
                'user_id' => $user->id,
                'status' => 'pending',
                'role' => 'member',
                'custom_message' => 'Welcome to our location!',
                'expires_at' => now()->addDays(7),
            ]);
            $this->info("Created test member invitation for {$location->name}");
        }

        $user->notify(new LocationMemberInvitationNotification($invitation));
        $this->line("Sent member invitation notification for invitation ID: {$invitation->id}");
    }

    /**
     * Send a trust balance adjustment request notification.
     */
    protected function sendTrustBalanceAdjustmentRequestNotification(User $user): void
    {
        $adjustmentRequest = TrustBalanceAdjustmentRequest::where('status', 'pending')->first();

        if (!$adjustmentRequest) {
            $this->warn('No trust balance adjustment requests found. Creating a test request...');
            $requesterLocation = $this->getOrCreateLocation($user);
            $requestedLocation = Location::where('id', '!=', $requesterLocation->id)->first()
                ?? Location::factory()->create(['name' => 'Test Requested Location']);

            $trustRelationship = TrustRelationship::firstOrCreate(
                [
                    'requester_location_id' => $requesterLocation->id,
                    'requested_location_id' => $requestedLocation->id,
                ],
                [
                    'status' => 'active',
                    'requested_at' => now(),
                    'responded_at' => now(),
                ]
            );

            $adjustmentRequest = TrustBalanceAdjustmentRequest::create([
                'trust_relationship_id' => $trustRelationship->id,
                'requesting_location_id' => $requesterLocation->id,
                'requested_by_user_id' => $user->id,
                'adjustment_amount' => 100.00,
                'reason' => 'Test balance adjustment request',
                'status' => 'pending',
            ]);
            $this->info("Created test trust balance adjustment request");
        }

        $user->notify(new TrustBalanceAdjustmentRequestNotification($adjustmentRequest));
        $this->line("Sent trust balance adjustment request notification for request ID: {$adjustmentRequest->id}");
    }

    /**
     * Send a trust balance adjustment approved notification.
     */
    protected function sendTrustBalanceAdjustmentApprovedNotification(User $user): void
    {
        $adjustmentRequest = TrustBalanceAdjustmentRequest::where('status', 'approved')->first()
            ?? TrustBalanceAdjustmentRequest::first();

        if (!$adjustmentRequest) {
            $this->warn('No trust balance adjustment requests found. Creating a test request...');
            $requesterLocation = $this->getOrCreateLocation($user);
            $requestedLocation = Location::where('id', '!=', $requesterLocation->id)->first()
                ?? Location::factory()->create(['name' => 'Test Requested Location']);

            $trustRelationship = TrustRelationship::firstOrCreate(
                [
                    'requester_location_id' => $requesterLocation->id,
                    'requested_location_id' => $requestedLocation->id,
                ],
                [
                    'status' => 'active',
                    'requested_at' => now(),
                    'responded_at' => now(),
                ]
            );

            $adjustmentRequest = TrustBalanceAdjustmentRequest::create([
                'trust_relationship_id' => $trustRelationship->id,
                'requesting_location_id' => $requesterLocation->id,
                'requested_by_user_id' => $user->id,
                'adjustment_amount' => 100.00,
                'reason' => 'Test balance adjustment request',
                'status' => 'approved',
                'reviewed_by_user_id' => $user->id,
                'reviewed_at' => now(),
            ]);
            $this->info("Created test approved trust balance adjustment request");
        }

        $user->notify(new TrustBalanceAdjustmentApprovedNotification($adjustmentRequest));
        $this->line("Sent trust balance adjustment approved notification for request ID: {$adjustmentRequest->id}");
    }

    /**
     * Send a trust balance adjustment rejected notification.
     */
    protected function sendTrustBalanceAdjustmentRejectedNotification(User $user): void
    {
        $adjustmentRequest = TrustBalanceAdjustmentRequest::where('status', 'rejected')->first()
            ?? TrustBalanceAdjustmentRequest::first();

        if (!$adjustmentRequest) {
            $this->warn('No trust balance adjustment requests found. Creating a test request...');
            $requesterLocation = $this->getOrCreateLocation($user);
            $requestedLocation = Location::where('id', '!=', $requesterLocation->id)->first()
                ?? Location::factory()->create(['name' => 'Test Requested Location']);

            $trustRelationship = TrustRelationship::firstOrCreate(
                [
                    'requester_location_id' => $requesterLocation->id,
                    'requested_location_id' => $requestedLocation->id,
                ],
                [
                    'status' => 'active',
                    'requested_at' => now(),
                    'responded_at' => now(),
                ]
            );

            $adjustmentRequest = TrustBalanceAdjustmentRequest::create([
                'trust_relationship_id' => $trustRelationship->id,
                'requesting_location_id' => $requesterLocation->id,
                'requested_by_user_id' => $user->id,
                'adjustment_amount' => 100.00,
                'reason' => 'Test balance adjustment request',
                'status' => 'rejected',
                'reviewed_by_user_id' => $user->id,
                'reviewed_at' => now(),
            ]);
            $this->info("Created test rejected trust balance adjustment request");
        }

        $user->notify(new TrustBalanceAdjustmentRejectedNotification($adjustmentRequest));
        $this->line("Sent trust balance adjustment rejected notification for request ID: {$adjustmentRequest->id}");
    }

    /**
     * Send a weekly low stock summary notification.
     */
    protected function sendWeeklyLowStockSummaryNotification(User $user): void
    {
        $location = $this->getOrCreateLocation($user);

        // Ensure there are some low stock items
        $lowStockItems = Item::where('location_id', $location->id)
            ->whereColumn('quantity_on_hand', '<=', 'restock_threshold')
            ->get();

        if ($lowStockItems->isEmpty()) {
            $this->warn('No low stock items found. Creating test low stock items...');
            for ($i = 1; $i <= 3; $i++) {
                Item::create([
                    'location_id' => $location->id,
                    'name' => "Test Low Stock Item {$i}",
                    'quantity_on_hand' => $i,
                    'restock_threshold' => 10,
                ]);
            }
            $this->info("Created 3 test low stock items");
        }

        $user->notify(new WeeklyLowStockSummaryNotification($location->id));
        $this->line("Sent weekly low stock summary notification for location: {$location->name}");
    }

    /**
     * Get or create a location for the user.
     */
    protected function getOrCreateLocation(User $user): Location
    {
        $location = $user->locations()->first();

        if (!$location) {
            $location = Location::factory()->create(['name' => 'Test Location']);
            $location->addUser($user, 'admin');
            $this->info("Created test location: {$location->name}");
        }

        return $location;
    }
}
