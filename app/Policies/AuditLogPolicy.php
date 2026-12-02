<?php

namespace App\Policies;

use App\Enums\TeamPermission;
use App\Models\AuditLog;
use App\Models\Team;
use App\Models\User;

class AuditLogPolicy
{
    public function view(User $user, AuditLog $entry): bool
    {
        $team = Team::find($entry->team_id);

        return $team && $user->hasTeamPermission($team, TeamPermission::ViewAuditLog);
    }
}
