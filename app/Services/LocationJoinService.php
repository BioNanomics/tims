<?php

namespace App\Services;

use App\Models\LocationJoinToken;
use App\Models\LocationMemberAuditLog;
use App\Models\LocationPendingJoin;
use App\Models\User;
use App\Notifications\LocationJoinRequestNotification;
use Illuminate\Support\Facades\DB;

class LocationJoinService
{
    /**
     * Ask to join a team through its join link: uses up one of the link's uses and tells the
     * team's admins and managers, who approve or reject it. Returns null if the link is no
     * longer valid. Its row is locked, so its last use can't be taken twice.
     */
    public function requestToJoin(LocationJoinToken $joinToken, User $user): ?LocationPendingJoin
    {
        return DB::transaction(function () use ($joinToken, $user) {
            $joinToken = LocationJoinToken::whereKey($joinToken->id)->lockForUpdate()->first();
            if (! $joinToken?->isValid()) {
                return null;
            }

            $location = $joinToken->location;

            $pendingJoin = LocationPendingJoin::create([
                'location_id' => $location->id,
                'join_token_id' => $joinToken->id,
                'type' => 'join_link_request',
                'user_id' => $user->id,
                'email' => $user->email,
                'role' => $joinToken->default_role,
                'status' => 'pending',
                'expires_at' => $joinToken->expires_at, // Use the same expiration as the join token
            ]);

            $joinToken->incrementUses();

            LocationMemberAuditLog::log(
                $location,
                $user,
                'join_request_created',
                $user,
                null,
                ['role' => $joinToken->default_role],
                [
                    'via' => 'join_link',
                    'token_id' => $joinToken->id,
                    'pending_join_id' => $pendingJoin->id,
                ]
            );

            DB::afterCommit(function () use ($location, $pendingJoin) {
                $location->users()
                    ->wherePivotIn('role', ['admin', 'inventory_manager'])
                    ->get()
                    ->each(fn (User $manager) => $manager->notify(new LocationJoinRequestNotification($pendingJoin)));
            });

            return $pendingJoin;
        });
    }
}
