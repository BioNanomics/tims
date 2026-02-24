<?php

namespace Tests\Unit\Middleware;

use App\Http\Middleware\HandleInertiaRequests;
use App\Models\Location;
use App\Models\TrustRelationship;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Tests\TestCase;

class HandleInertiaRequestsTest extends TestCase
{
    use RefreshDatabase;

    private function createRequestForUser(?User $user = null): Request
    {
        $request = Request::create('/test', 'GET');
        $request->setLaravelSession(app('session.store'));
        $request->setUserResolver(fn () => $user);

        return $request;
    }

    public function test_share_includes_auth_data_for_authenticated_user(): void
    {
        $user = User::factory()->create();

        $middleware = new HandleInertiaRequests();
        $shared = $middleware->share($this->createRequestForUser($user));

        $this->assertEquals($user->id, $shared['auth']['user']->id);
        $this->assertFalse($shared['auth']['isGlobalAdmin']);
    }

    public function test_share_includes_auth_data_for_admin_user(): void
    {
        $admin = User::factory()->create(['is_admin' => true]);

        $middleware = new HandleInertiaRequests();
        $shared = $middleware->share($this->createRequestForUser($admin));

        $this->assertEquals($admin->id, $shared['auth']['user']->id);
        $this->assertTrue($shared['auth']['isGlobalAdmin']);
    }

    public function test_share_returns_null_auth_for_guest(): void
    {
        $middleware = new HandleInertiaRequests();
        $shared = $middleware->share($this->createRequestForUser(null));

        $this->assertNull($shared['auth']['user']);
        $this->assertFalse($shared['auth']['isGlobalAdmin']);
    }

    public function test_share_includes_user_locations(): void
    {
        $user = User::factory()->create();
        $location = Location::factory()->create(['name' => 'Test Location']);
        $location->addUser($user, 'admin');

        $middleware = new HandleInertiaRequests();
        $shared = $middleware->share($this->createRequestForUser($user));

        $locations = $shared['locations']();

        $this->assertIsArray($locations);
        $this->assertCount(1, $locations);
        $this->assertEquals($location->id, $locations[0]['id']);
        $this->assertEquals('Test Location', $locations[0]['name']);
        $this->assertEquals('admin', $locations[0]['role']);
        $this->assertTrue($locations[0]['is_member']);
    }

    public function test_share_returns_empty_locations_for_guest(): void
    {
        $middleware = new HandleInertiaRequests();
        $shared = $middleware->share($this->createRequestForUser(null));

        $locations = $shared['locations']();

        $this->assertIsArray($locations);
        $this->assertEmpty($locations);
    }

    public function test_share_admin_sees_all_locations(): void
    {
        $admin = User::factory()->create(['is_admin' => true]);
        Location::factory()->create(['name' => 'Location A']);
        Location::factory()->create(['name' => 'Location B']);

        $middleware = new HandleInertiaRequests();
        $shared = $middleware->share($this->createRequestForUser($admin));

        $locations = $shared['locations']();

        $this->assertIsArray($locations);
        $this->assertCount(2, $locations);
    }

    public function test_share_includes_trusted_locations(): void
    {
        $user = User::factory()->create();
        $userLocation = Location::factory()->create(['name' => 'User Location']);
        $trustedLocation = Location::factory()->create(['name' => 'Trusted Location']);

        $userLocation->addUser($user, 'inventory_manager');

        TrustRelationship::factory()->create([
            'requester_location_id' => $userLocation->id,
            'requested_location_id' => $trustedLocation->id,
            'status' => 'approved',
            'revoked_at' => null,
            'requested_allow_inventory_browsing' => true,
        ]);

        $middleware = new HandleInertiaRequests();
        $shared = $middleware->share($this->createRequestForUser($user));

        $trustedLocations = $shared['trustedLocations']();

        $this->assertIsArray($trustedLocations);
        $this->assertCount(1, $trustedLocations);
        $this->assertEquals($trustedLocation->id, $trustedLocations[0]['id']);
        $this->assertEquals('Trusted Location', $trustedLocations[0]['name']);
    }

    public function test_share_returns_empty_trusted_locations_for_admin(): void
    {
        $admin = User::factory()->create(['is_admin' => true]);

        $middleware = new HandleInertiaRequests();
        $shared = $middleware->share($this->createRequestForUser($admin));

        $trustedLocations = $shared['trustedLocations']();

        $this->assertIsArray($trustedLocations);
        $this->assertEmpty($trustedLocations);
    }

    public function test_share_returns_empty_trusted_locations_for_guest(): void
    {
        $middleware = new HandleInertiaRequests();
        $shared = $middleware->share($this->createRequestForUser(null));

        $trustedLocations = $shared['trustedLocations']();

        $this->assertIsArray($trustedLocations);
        $this->assertEmpty($trustedLocations);
    }

    public function test_share_includes_flash_messages(): void
    {
        $user = User::factory()->create();
        $request = $this->createRequestForUser($user);
        $request->session()->flash('success', 'Item saved!');

        $middleware = new HandleInertiaRequests();
        $shared = $middleware->share($request);

        $this->assertEquals('Item saved!', ($shared['flash']['success'])());
    }

    public function test_share_includes_unread_notifications_count(): void
    {
        $user = User::factory()->create();

        $middleware = new HandleInertiaRequests();
        $shared = $middleware->share($this->createRequestForUser($user));

        $count = $shared['unreadNotificationsCount']();

        $this->assertEquals(0, $count);
    }
}
