<?php

namespace App\Http\Middleware;

use App\Models\Location;
use Illuminate\Http\Request;
use Inertia\Middleware;

class HandleInertiaRequests extends Middleware
{
    /**
     * The root template that is loaded on the first page visit.
     *
     * @var string
     */
    protected $rootView = 'app';

    /**
     * Determine the current asset version.
     */
    public function version(Request $request): ?string
    {
        return parent::version($request);
    }

    /**
     * Define the props that are shared by default.
     *
     * @return array<string, mixed>
     */
    public function share(Request $request): array
    {
        return [
            ...parent::share($request),
            'auth' => [
                'user' => $request->user(),
                'isGlobalAdmin' => $request->user()?->isAdmin() ?? false,
            ],
            'locations' => fn () => $this->getUserLocations($request),
            'flash' => [
                'success' => fn () => $request->session()->get('success'),
                'error' => fn () => $request->session()->get('error'),
                'warning' => fn () => $request->session()->get('warning'),
                'info' => fn () => $request->session()->get('info'),
            ],
        ];
    }

    /**
     * Get the locations the current user has access to.
     *
     * @return array<int, array{id: int, name: string}>
     */
    private function getUserLocations(Request $request): array
    {
        $user = $request->user();

        if (!$user) {
            return [];
        }

        // Global admins can see all locations
        if ($user->isAdmin()) {
            return Location::orderBy('name')
                ->get(['id', 'name'])
                ->toArray();
        }

        // Regular users see their associated locations
        return $user->locations()
            ->orderBy('name')
            ->get(['locations.id', 'locations.name'])
            ->map(fn ($location) => [
                'id' => $location->id,
                'name' => $location->name,
            ])
            ->toArray();
    }
}
