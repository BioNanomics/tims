<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Response;

class LogSlowRequests
{
    /**
     * Handle an incoming request.
     *
     * @param  \Closure(\Illuminate\Http\Request): (\Symfony\Component\HttpFoundation\Response)  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $startTime = microtime(true);
        
        $response = $next($request);
        
        $duration = microtime(true) - $startTime;
        
        // Log requests that take longer than 3 seconds
        if ($duration > 3.0) {
            Log::warning('Slow HTTP request detected', [
                'url' => $request->fullUrl(),
                'method' => $request->method(),
                'duration' => round($duration, 2),
                'memory_peak' => round(memory_get_peak_usage(true) / 1024 / 1024, 2) . 'MB',
                'user_id' => $request->user()?->id,
                'ip' => $request->ip(),
            ]);
        }
        
        // Add performance header for debugging (only in non-production)
        if (!app()->environment('production')) {
            $response->headers->set('X-Request-Duration', round($duration, 3));
        }
        
        return $response;
    }
}

