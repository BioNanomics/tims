<?php

namespace App\Http\Middleware;

use App\Models\Location;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class CheckLocationSuspension
{
    /**
     * Handle an incoming request.
     *
     * Check if the authenticated user is suspended at the location being accessed.
     * If suspended, redirect them with an error message.
     */
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if (!$user) {
            return $next($request);
        }

        // Get the location from the route parameter
        $location = $request->route('location');

        if (!$location instanceof Location) {
            // Try to resolve from ID
            $locationId = $request->route('location');
            if ($locationId) {
                $location = Location::find($locationId);
            }
        }

        if (!$location) {
            return $next($request);
        }

        // Global admins bypass suspension check
        if ($user->isAdmin()) {
            return $next($request);
        }

        // Check if user is suspended at this location
        if ($location->isUserSuspended($user)) {
            // Allow viewing the location but with limited access
            // For API requests, return 403
            if ($request->expectsJson()) {
                return response()->json([
                    'message' => 'Your access to this location has been suspended.',
                ], 403);
            }

            // For web requests, redirect to dashboard with error
            return redirect()->route('dashboard')
                ->with('error', 'Your access to ' . $location->name . ' has been suspended. Please contact a location administrator.');
        }

        return $next($request);
    }
}

