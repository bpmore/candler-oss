<?php
namespace App\Policies;
use App\Enums\TeamPermission;
use App\Models\{DigestRun,Team,User};
class DigestRunPolicy
{
    public function view(User $user, DigestRun $record): bool
    {
        $team=Team::find($record->team_id);
        return $team && $user->hasTeamPermission($team,TeamPermission::ManageAlerts);
    }
}
