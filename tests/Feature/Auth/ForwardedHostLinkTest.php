<?php

namespace Tests\Feature\Auth;

use App\Models\Location;
use App\Models\User;
use App\Notifications\LocationMemberInvitationNotification;
use App\Providers\AppServiceProvider;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Auth\Notifications\VerifyEmail;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\URL;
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

    public function test_links_follow_the_request_when_running_locally(): void
    {
        // Sail can serve on a port APP_URL doesn't include, so local skips the forced root URL.
        config(['app.url' => 'https://tims.test', 'trustedproxy.proxies' => null]);
        $this->app['env'] = 'local';
        URL::forceRootUrl(null);
        URL::forceScheme(null);
        $this->app->getProvider(AppServiceProvider::class)->forceRootUrlFromAppUrl();

        Notification::fake();
        $user = User::factory()->create();

        // Laravel only skips CSRF checks in the testing environment.
        $this->withoutMiddleware(ValidateCsrfToken::class)
            ->post('http://localhost:8080/forgot-password', ['email' => $user->email]);

        Notification::assertSentTo($user, ResetPassword::class, function (ResetPassword $notification) use ($user) {
            $this->assertStringStartsWith('http://localhost:8080/reset-password/', $notification->toMail($user)->actionUrl);

            return true;
        });
    }

    public function test_verification_link_works_over_https_behind_a_trusted_proxy(): void
    {
        // Production shape: APP_URL is https, but the proxy reaches the app over plain HTTP
        // and says so in X-Forwarded-Proto. The signed link is https, so the app has to
        // trust the proxy to see the request as https and accept the signature.
        config(['app.url' => 'https://tims.test', 'trustedproxy.proxies' => '127.0.0.1']);
        $this->app->getProvider(AppServiceProvider::class)->forceRootUrlFromAppUrl();

        $user = User::factory()->unverified()->create();
        $link = URL::temporarySignedRoute('verification.verify', now()->addMinutes(60), [
            'id' => $user->id,
            'hash' => sha1($user->email),
        ]);
        $this->assertStringStartsWith('https://tims.test/verify-email/', $link);
        $overHttp = 'http://'.substr($link, strlen('https://'));

        $this->actingAs($user)
            ->withHeaders(['X-Forwarded-Proto' => 'https'])
            ->get($overHttp)
            ->assertRedirect();

        $this->assertTrue($user->fresh()->hasVerifiedEmail());
    }

    public function test_verification_link_is_refused_when_the_proxy_is_not_trusted(): void
    {
        // The deploy risk: without TRUSTED_PROXIES the app sees http, the https signature
        // doesn't match, and the link answers 403.
        config(['app.url' => 'https://tims.test', 'trustedproxy.proxies' => null]);
        $this->app->getProvider(AppServiceProvider::class)->forceRootUrlFromAppUrl();

        $user = User::factory()->unverified()->create();
        $link = URL::temporarySignedRoute('verification.verify', now()->addMinutes(60), [
            'id' => $user->id,
            'hash' => sha1($user->email),
        ]);
        $overHttp = 'http://'.substr($link, strlen('https://'));

        $this->actingAs($user)
            ->withHeaders(['X-Forwarded-Proto' => 'https'])
            ->get($overHttp)
            ->assertForbidden();

        $this->assertFalse($user->fresh()->hasVerifiedEmail());
    }

    private function assertLinkOnAppUrl(string $url): void
    {
        $this->assertStringStartsWith(rtrim(config('app.url'), '/').'/', $url);
        $this->assertStringNotContainsString('evil.example', $url);
    }
}
