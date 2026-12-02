<?php
namespace App\Policies;
use App\Models\{Finding,Team,User};
class FindingPolicy
{
    public function update(User $user, Finding $record): bool
    {
        $team = Team::find($record->team_id);
        return $team !== null && $user->hasTeamPermission($team, \App\Enums\TeamPermission::ManageFindings);
    }
    public function view(User $user, Finding $record): bool
    {
        $team = Team::find($record->team_id);
        return $team !== null && $user->belongsToTeam($team) && !$user->requiresOwnerMfa();
    }
}
