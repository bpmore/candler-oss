<?php

namespace App\Policies;

use App\Models\TeamInvitation;
use App\Models\User;

class TeamInvitationPolicy
{
    public function view(User $user, TeamInvitation $invitation): bool
    {
        return $user->can('inviteMember', $invitation->team);
    }

    public function delete(User $user, TeamInvitation $invitation): bool
    {
        return $user->can('cancelInvitation', $invitation->team);
    }
}
