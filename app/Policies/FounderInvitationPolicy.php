<?php

namespace App\Policies;

use App\Models\FounderInvitation;
use App\Models\User;

/**
 * Only global admins can invite founders, see the invitations or change them (#256).
 */
class FounderInvitationPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->isAdmin();
    }

    public function create(User $user): bool
    {
        return $user->isAdmin();
    }

    public function update(User $user, FounderInvitation $invitation): bool
    {
        return $user->isAdmin();
    }

    public function delete(User $user, FounderInvitation $invitation): bool
    {
        return $user->isAdmin();
    }
}
