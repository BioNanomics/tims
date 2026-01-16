<?php

namespace App\Http\Middleware;

use App\Models\Location;
use App\Models\TrustRelationship;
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
            'trustedLocations' => fn () => $this->getTrustedLocations($request),
            'unreadNotificationsCount' => fn () => $request->user()?->unreadNotifications()->count() ?? 0,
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
     * @return array<int, array{id: int, name: string, role: string, is_favorite: bool}>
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
                ->map(function ($location) use ($user) {
                    $pivot = $location->users()->where('user_id', $user->id)->first()?->pivot;
                    $isMember = $pivot !== null;
                    return [
                        'id' => $location->id,
                        'name' => $location->name,
                        'role' => $location->getUserRole($user) ?? 'global_admin',
                        'is_favorite' => $pivot?->is_favorite ?? false,
                        'is_member' => $isMember,
                    ];
                })
                ->sortBy([
                    fn ($a, $b) => ($b['is_favorite'] ?? false) <=> ($a['is_favorite'] ?? false), // Favorites first
                    fn ($a, $b) => strcasecmp($a['name'], $b['name']), // Then alphabetically
                ])
                ->values()
                ->toArray();
        }

        // Regular users see their associated locations (non-suspended)
        return $user->locations()
            ->wherePivotNull('suspended_at')
            ->orderByRaw('location_user.is_favorite DESC, locations.name ASC')
            ->get(['locations.id', 'locations.name'])
            ->map(fn ($location) => [
                'id' => $location->id,
                'name' => $location->name,
                'role' => $location->pivot->role,
                'is_favorite' => $location->pivot->is_favorite ?? false,
                'is_member' => true, // Regular users are always members of their locations
            ])
            ->toArray();
    }

    /**
     * Get trusted locations where the user can browse inventory.
     *
     * @return array<int, array{id: int, name: string}>
     */
    private function getTrustedLocations(Request $request): array
    {
        $user = $request->user();

        if (!$user) {
            return [];
        }

        // Global admins can browse all locations (handled separately)
        if ($user->isAdmin()) {
            return [];
        }

        // Get locations where user is at least inventory_manager
        $userLocationIds = $user->locations()
            ->wherePivotIn('role', ['admin', 'inventory_manager'])
            ->pluck('locations.id');

        if ($userLocationIds->isEmpty()) {
            return [];
        }

        // Find trusted locations that have granted inventory browsing
        $trustedLocationIds = collect();

        // Case 1: User's location is the requester, partner granted browsing
        $fromRequester = TrustRelationship::where('status', 'approved')
            ->whereNull('revoked_at')
            ->whereIn('requester_location_id', $userLocationIds)
            ->where('requested_allow_inventory_browsing', true)
            ->pluck('requested_location_id');

        // Case 2: User's location is the requested, partner granted browsing
        $fromRequested = TrustRelationship::where('status', 'approved')
            ->whereNull('revoked_at')
            ->whereIn('requested_location_id', $userLocationIds)
            ->where('requester_allow_inventory_browsing', true)
            ->pluck('requester_location_id');

        $trustedLocationIds = $fromRequester->merge($fromRequested)->unique();

        if ($trustedLocationIds->isEmpty()) {
            return [];
        }

        return Location::whereIn('id', $trustedLocationIds)
            ->orderBy('name')
            ->get(['id', 'name'])
            ->toArray();
    }
}
