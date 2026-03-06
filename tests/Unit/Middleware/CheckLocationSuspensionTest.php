<?php

namespace Tests\Unit\Middleware;

use App\Http\Middleware\CheckLocationSuspension;
use App\Models\Location;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

class CheckLocationSuspensionTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Route::middleware(CheckLocationSuspension::class)
            ->get('/test/locations/{location}', fn () => response('OK'));
    }

    public function test_suspended_user_is_redirected_on_web_request(): void
    {
        $admin = User::factory()->create();
        $user = User::factory()->create();
        $location = Location::factory()->create();
        $location->addUser($user, 'member');
        $location->suspendUser($user, $admin);

        $response = $this->actingAs($user)->get("/test/locations/{$location->id}");

        $response->assertRedirect();
        $response->assertSessionHas('error');
    }

    public function test_suspended_user_gets_403_on_api_request(): void
    {
        $admin = User::factory()->create();
        $user = User::factory()->create();
        $location = Location::factory()->create();
        $location->addUser($user, 'member');
        $location->suspendUser($user, $admin);

        $response = $this->actingAs($user)->getJson("/test/locations/{$location->id}");

        $response->assertStatus(403);
        $response->assertJsonFragment(['message' => 'Your access to this location has been suspended.']);
    }

    public function test_non_suspended_user_passes_through(): void
    {
        $user = User::factory()->create();
        $location = Location::factory()->create();
        $location->addUser($user, 'member');

        $response = $this->actingAs($user)->get("/test/locations/{$location->id}");

        $response->assertOk();
        $response->assertSee('OK');
    }

    public function test_admin_bypasses_suspension_check(): void
    {
        $adminUser = User::factory()->create(['is_admin' => true]);
        $suspender = User::factory()->create();
        $location = Location::factory()->create();
        $location->addUser($adminUser, 'member');
        $location->suspendUser($adminUser, $suspender);

        $response = $this->actingAs($adminUser)->get("/test/locations/{$location->id}");

        $response->assertOk();
        $response->assertSee('OK');
    }

    public function test_route_with_no_location_parameter_passes_through(): void
    {
        Route::middleware(CheckLocationSuspension::class)
            ->get('/test/no-location', fn () => response('OK'));

        $user = User::factory()->create();

        $response = $this->actingAs($user)->get('/test/no-location');

        $response->assertOk();
        $response->assertSee('OK');
    }
}
