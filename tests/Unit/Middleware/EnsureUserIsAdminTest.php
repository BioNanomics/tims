<?php

namespace Tests\Unit\Middleware;

use App\Http\Middleware\EnsureUserIsAdmin;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

class EnsureUserIsAdminTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Route::middleware(EnsureUserIsAdmin::class)
            ->get('/test/admin-only', fn () => response('OK'));
    }

    public function test_admin_passes_through(): void
    {
        $admin = User::factory()->create(['is_admin' => true]);

        $response = $this->actingAs($admin)->get('/test/admin-only');

        $response->assertOk();
        $response->assertSee('OK');
    }

    public function test_non_admin_gets_403(): void
    {
        $user = User::factory()->create(['is_admin' => false]);

        $response = $this->actingAs($user)->get('/test/admin-only');

        $response->assertForbidden();
    }

    public function test_unauthenticated_user_gets_403(): void
    {
        $response = $this->get('/test/admin-only');

        $response->assertForbidden();
    }
}
