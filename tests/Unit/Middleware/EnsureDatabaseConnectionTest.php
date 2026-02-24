<?php

namespace Tests\Unit\Middleware;

use App\Http\Middleware\EnsureDatabaseConnection;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Route;
use PDOException;
use Tests\TestCase;

class EnsureDatabaseConnectionTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Route::middleware(EnsureDatabaseConnection::class)
            ->get('/test/db-check', fn () => response('OK'));
    }

    public function test_request_passes_through_when_db_connection_is_healthy(): void
    {
        $response = $this->get('/test/db-check');

        $response->assertOk();
        $response->assertSee('OK');
    }

    public function test_skip_db_check_for_health_route(): void
    {
        Route::middleware(EnsureDatabaseConnection::class)
            ->get('/up', fn () => response('healthy'));

        $response = $this->get('/up');

        $response->assertOk();
        $response->assertSee('healthy');
    }

    public function test_skip_db_check_for_health_subroute(): void
    {
        Route::middleware(EnsureDatabaseConnection::class)
            ->get('/health/status', fn () => response('healthy'));

        $response = $this->get('/health/status');

        $response->assertOk();
        $response->assertSee('healthy');
    }

    public function test_skip_db_check_for_ignition_route(): void
    {
        Route::middleware(EnsureDatabaseConnection::class)
            ->get('/_ignition/test', fn () => response('ignition'));

        $response = $this->get('/_ignition/test');

        $response->assertOk();
        $response->assertSee('ignition');
    }

    public function test_database_reconnect_on_connection_lost(): void
    {
        $middleware = new EnsureDatabaseConnection();
        $request = Request::create('/test/some-route', 'GET');

        $connection = \Mockery::mock();
        $connection->shouldReceive('getPdo')
            ->once()
            ->andThrow(new PDOException('MySQL server has gone away'));
        $connection->shouldReceive('select')
            ->with('SELECT 1')
            ->once()
            ->andReturn([(object) ['1' => 1]]);

        DB::shouldReceive('connection')
            ->andReturn($connection);
        DB::shouldReceive('reconnect')
            ->once();

        Log::shouldReceive('warning')
            ->once()
            ->withArgs(fn ($message) => str_contains($message, 'Database connection lost'));
        Log::shouldReceive('info')
            ->once()
            ->withArgs(fn ($message) => str_contains($message, 'Database reconnection successful'));

        $next = fn ($request) => new Response('OK');

        $response = $middleware->handle($request, $next);

        $this->assertEquals('OK', $response->getContent());
    }

    public function test_throws_when_reconnect_fails(): void
    {
        $this->expectException(PDOException::class);
        $this->expectExceptionMessage('Connection refused');

        $middleware = new EnsureDatabaseConnection();
        $request = Request::create('/test/some-route', 'GET');

        $connection = \Mockery::mock();
        $connection->shouldReceive('getPdo')
            ->once()
            ->andThrow(new PDOException('MySQL server has gone away'));

        DB::shouldReceive('connection')
            ->andReturn($connection);
        DB::shouldReceive('reconnect')
            ->once()
            ->andThrow(new PDOException('Connection refused'));

        Log::shouldReceive('warning')
            ->once()
            ->withArgs(fn ($message) => str_contains($message, 'Database connection lost'));
        Log::shouldReceive('error')
            ->once()
            ->withArgs(fn ($message) => str_contains($message, 'Database reconnection failed'));

        $next = fn ($request) => new Response('OK');

        $middleware->handle($request, $next);
    }
}
