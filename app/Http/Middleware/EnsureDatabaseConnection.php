<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use PDOException;
use Symfony\Component\HttpFoundation\Response;

/**
 * Middleware to ensure database connection is alive before processing requests.
 * 
 * This middleware helps prevent "MySQL server has gone away" errors by:
 * 1. Checking if the connection is alive before each request
 * 2. Reconnecting if the connection has been lost
 * 3. Logging connection issues for monitoring
 */
class EnsureDatabaseConnection
{
    /**
     * Handle an incoming request.
     *
     * @param  \Closure(\Illuminate\Http\Request): (\Symfony\Component\HttpFoundation\Response)  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        // Skip database check for certain routes (like health checks)
        if ($this->shouldSkipCheck($request)) {
            return $next($request);
        }

        try {
            // Attempt to ping the database connection
            DB::connection()->getPdo();
            
            // Try a simple query to verify the connection is actually working
            DB::connection()->select('SELECT 1');
        } catch (PDOException $e) {
            // Log the connection issue
            Log::warning('Database connection lost, attempting to reconnect', [
                'error' => $e->getMessage(),
                'code' => $e->getCode(),
                'route' => $request->path(),
            ]);

            try {
                // Attempt to reconnect
                DB::reconnect();
                
                // Verify the reconnection worked
                DB::connection()->select('SELECT 1');
                
                Log::info('Database reconnection successful', [
                    'route' => $request->path(),
                ]);
            } catch (PDOException $reconnectException) {
                // If reconnection fails, log the error and let it propagate
                Log::error('Database reconnection failed', [
                    'error' => $reconnectException->getMessage(),
                    'code' => $reconnectException->getCode(),
                    'route' => $request->path(),
                ]);
                
                throw $reconnectException;
            }
        }

        return $next($request);
    }

    /**
     * Determine if the database check should be skipped for this request.
     *
     * @param  \Illuminate\Http\Request  $request
     * @return bool
     */
    protected function shouldSkipCheck(Request $request): bool
    {
        // Skip for health check endpoints
        $skipRoutes = [
            'up',
            'health',
            '_ignition',
        ];

        foreach ($skipRoutes as $route) {
            if ($request->is($route) || $request->is($route . '/*')) {
                return true;
            }
        }

        return false;
    }
}

