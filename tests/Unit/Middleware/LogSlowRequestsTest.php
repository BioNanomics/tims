<?php

namespace App\Http\Middleware {
    // Override microtime in the middleware namespace to allow controlled timing in tests
    function microtime(bool $as_float = false)
    {
        if (isset($GLOBALS['__mock_microtime']) && !empty($GLOBALS['__mock_microtime'])) {
            return array_shift($GLOBALS['__mock_microtime']);
        }

        return \microtime($as_float);
    }
}

namespace Tests\Unit\Middleware {

    use App\Http\Middleware\LogSlowRequests;
    use Illuminate\Foundation\Testing\RefreshDatabase;
    use Illuminate\Http\Request;
    use Illuminate\Http\Response;
    use Illuminate\Support\Facades\Log;
    use Tests\TestCase;

    class LogSlowRequestsTest extends TestCase
    {
        use RefreshDatabase;

        protected function tearDown(): void
        {
            unset($GLOBALS['__mock_microtime']);
            parent::tearDown();
        }

        public function test_no_log_for_fast_request(): void
        {
            Log::spy();

            // Simulate a fast request (0.5 seconds)
            $GLOBALS['__mock_microtime'] = [1000.0, 1000.5];

            $middleware = new LogSlowRequests();
            $request = Request::create('http://localhost/test', 'GET');
            $next = fn ($request) => new Response('OK');

            $response = $middleware->handle($request, $next);

            $this->assertEquals('OK', $response->getContent());
            Log::shouldNotHaveReceived('warning');
        }

        public function test_log_slow_request_above_threshold(): void
        {
            // Simulate a slow request (4.5 seconds, exceeding the 3-second threshold)
            $GLOBALS['__mock_microtime'] = [1000.0, 1004.5];

            Log::shouldReceive('warning')
                ->once()
                ->withArgs(function ($message, $context) {
                    return str_contains($message, 'Slow HTTP request detected')
                        && $context['method'] === 'POST'
                        && str_contains($context['url'], '/test/slow-page')
                        && $context['duration'] > 3.0;
                });

            $middleware = new LogSlowRequests();
            $request = Request::create('http://localhost/test/slow-page', 'POST');
            $next = fn ($request) => new Response('OK');

            $response = $middleware->handle($request, $next);

            $this->assertEquals('OK', $response->getContent());
        }

        public function test_adds_duration_header_in_non_production(): void
        {
            // App environment is 'testing' by default (non-production)
            $GLOBALS['__mock_microtime'] = [1000.0, 1000.25];

            $middleware = new LogSlowRequests();
            $request = Request::create('http://localhost/test', 'GET');
            $next = fn ($request) => new Response('OK');

            $response = $middleware->handle($request, $next);

            $this->assertTrue($response->headers->has('X-Request-Duration'));
        }

        public function test_does_not_add_duration_header_in_production(): void
        {
            $this->app->detectEnvironment(fn () => 'production');

            $GLOBALS['__mock_microtime'] = [1000.0, 1000.25];

            $middleware = new LogSlowRequests();
            $request = Request::create('http://localhost/test', 'GET');
            $next = fn ($request) => new Response('OK');

            $response = $middleware->handle($request, $next);

            $this->assertFalse($response->headers->has('X-Request-Duration'));
        }

        public function test_slow_request_log_includes_user_id(): void
        {
            $user = \App\Models\User::factory()->create();
            $GLOBALS['__mock_microtime'] = [1000.0, 1005.0];

            Log::shouldReceive('warning')
                ->once()
                ->withArgs(function ($message, $context) use ($user) {
                    return str_contains($message, 'Slow HTTP request detected')
                        && $context['user_id'] === $user->id;
                });

            $middleware = new LogSlowRequests();
            $request = Request::create('http://localhost/test', 'GET');
            $request->setUserResolver(fn () => $user);
            $next = fn ($request) => new Response('OK');

            $response = $middleware->handle($request, $next);
        }
    }
}
