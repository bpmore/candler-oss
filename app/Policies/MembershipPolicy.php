<?php

namespace App\Policies;

use App\Models\Membership;
use App\Models\User;

class MembershipPolicy
{
    public function view(User $user, Membership $membership): bool
    {
        return ! $user->requiresOwnerMfa() && $user->belongsToTeam($membership->team);
    }

    public function update(User $user, Membership $membership): bool
    {
        return $membership->role !== \App\Enums\TeamRole::Owner && $user->can('updateMember', $membership->team);
    }

    public function delete(User $user, Membership $membership): bool
    {
        return $membership->role !== \App\Enums\TeamRole::Owner && $user->can('removeMember', $membership->team);
    }
}
