<?php

namespace Tests\Feature\Auth;

use App\Models\Location;
use App\Models\User;
use App\Notifications\LocationMemberInvitationNotification;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Auth\Notifications\VerifyEmail;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

/**
 * Links in emails must always point at APP_URL, whatever Host or
 * X-Forwarded-* headers the request that triggered the email carried.
 *
 * @see https://github.com/BioNanomics/tims/issues/230
 */
class ForwardedHostLinkTest extends TestCase
{
    use RefreshDatabase;

    private const SPOOFED_HEADERS = [
        'X-Forwarded-Host' => 'evil.example',
        'X-Forwarded-Proto' => 'https',
        'X-Forwarded-Port' => '443',
    ];

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();

        // Worst case: a deployment that trusts every proxy, so the forged
        // headers reach the request. Links must still come from APP_URL.
        config(['trustedproxy.proxies' => '*']);
    }

    public function test_password_reset_link_ignores_a_spoofed_forwarded_host(): void
    {
        Notification::fake();

        $user = User::factory()->create();

        $this->withHeaders(self::SPOOFED_HEADERS)
            ->post('/forgot-password', ['email' => $user->email]);

        Notification::assertSentTo($user, ResetPassword::class, function (ResetPassword $notification) use ($user) {
            $this->assertLinkOnAppUrl($notification->toMail($user)->actionUrl);

            return true;
        });
    }

    public function test_email_verification_link_ignores_a_spoofed_forwarded_host(): void
    {
        Notification::fake();

        $user = User::factory()->unverified()->create();

        $this->actingAs($user)
            ->withHeaders(self::SPOOFED_HEADERS)
            ->post('/email/verification-notification');

        Notification::assertSentTo($user, VerifyEmail::class, function (VerifyEmail $notification) use ($user) {
            $this->assertLinkOnAppUrl($notification->toMail($user)->actionUrl);

            return true;
        });
    }

    public function test_member_invitation_link_ignores_a_spoofed_forwarded_host(): void
    {
        Notification::fake();

        $admin = User::factory()->create();
        $invitee = User::factory()->create(['email' => 'invitee@example.com']);
        $location = Location::factory()->create();
        $location->addUser($admin, 'admin');

        $this->actingAs($admin)
            ->withHeaders(self::SPOOFED_HEADERS)
            ->post(route('locations.invitations.store', $location), [
                'email' => 'invitee@example.com',
                'role' => 'member',
            ]);

        Notification::assertSentTo($invitee, LocationMemberInvitationNotification::class, function ($notification) use ($invitee) {
            $this->assertLinkOnAppUrl($notification->toMail($invitee)->actionUrl);

            return true;
        });
    }

    public function test_forwarded_headers_are_not_trusted_by_default(): void
    {
        config(['trustedproxy.proxies' => null]);

        $this->withHeaders(self::SPOOFED_HEADERS)->get('/forgot-password');

        $this->assertSame('localhost', request()->getHost());
        $this->assertFalse(request()->isSecure());
    }

    private function assertLinkOnAppUrl(string $url): void
    {
        $this->assertStringStartsWith(rtrim(config('app.url'), '/').'/', $url);
        $this->assertStringNotContainsString('evil.example', $url);
    }
}
