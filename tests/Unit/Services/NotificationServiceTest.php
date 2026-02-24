<?php

namespace Tests\Unit\Services;

use App\Models\Location;
use App\Models\User;
use App\Services\NotificationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Notification as NotificationFacade;
use Tests\TestCase;

class NotificationServiceTest extends TestCase
{
    use RefreshDatabase;

    public function test_notifies_admin_users_at_location(): void
    {
        NotificationFacade::fake();

        $location = Location::factory()->create();
        $admin = User::factory()->create();
        $location->addUser($admin, 'admin');

        $notification = new class extends Notification
        {
            public function via($notifiable): array
            {
                return ['database'];
            }

            public function toArray($notifiable): array
            {
                return ['test' => true];
            }
        };

        NotificationService::notifyLocationManagers($location, $notification);

        NotificationFacade::assertSentTo($admin, get_class($notification));
    }

    public function test_notifies_inventory_manager_users_at_location(): void
    {
        NotificationFacade::fake();

        $location = Location::factory()->create();
        $manager = User::factory()->create();
        $location->addUser($manager, 'inventory_manager');

        $notification = new class extends Notification
        {
            public function via($notifiable): array
            {
                return ['database'];
            }

            public function toArray($notifiable): array
            {
                return ['test' => true];
            }
        };

        NotificationService::notifyLocationManagers($location, $notification);

        NotificationFacade::assertSentTo($manager, get_class($notification));
    }

    public function test_does_not_notify_regular_member_users(): void
    {
        NotificationFacade::fake();

        $location = Location::factory()->create();
        $member = User::factory()->create();
        $location->addUser($member, 'member');

        $notification = new class extends Notification
        {
            public function via($notifiable): array
            {
                return ['database'];
            }

            public function toArray($notifiable): array
            {
                return ['test' => true];
            }
        };

        NotificationService::notifyLocationManagers($location, $notification);

        NotificationFacade::assertNothingSent();
    }

    public function test_continues_sending_after_failure_and_logs_error(): void
    {
        $location = Location::factory()->create();
        $user1 = User::factory()->create();
        $user2 = User::factory()->create();
        $location->addUser($user1, 'admin');
        $location->addUser($user2, 'admin');

        Log::shouldReceive('channel')
            ->with('notifications')
            ->andReturnSelf();

        Log::shouldReceive('error')
            ->once()
            ->withArgs(function ($message, $context) use ($user1) {
                return $message === 'Failed to send notification'
                    && $context['user_id'] === $user1->id
                    && isset($context['notification'])
                    && isset($context['error']);
            });

        $callCount = 0;
        $failingNotification = new class extends Notification
        {
            public static int $callCount = 0;

            public function via($notifiable): array
            {
                static::$callCount++;
                if (static::$callCount === 1) {
                    throw new \RuntimeException('Test failure');
                }

                return ['database'];
            }

            public function toArray($notifiable): array
            {
                return ['test' => true];
            }
        };

        // Reset static counter
        $failingNotification::$callCount = 0;

        NotificationService::notifyLocationManagers($location, $failingNotification);

        // Both users were attempted (first failed, second succeeded)
        $this->assertEquals(2, $failingNotification::$callCount);
    }

    public function test_handles_location_with_no_managers(): void
    {
        NotificationFacade::fake();

        $location = Location::factory()->create();

        $notification = new class extends Notification
        {
            public function via($notifiable): array
            {
                return ['database'];
            }

            public function toArray($notifiable): array
            {
                return ['test' => true];
            }
        };

        // Should not throw any exceptions
        NotificationService::notifyLocationManagers($location, $notification);

        NotificationFacade::assertNothingSent();
    }
}
