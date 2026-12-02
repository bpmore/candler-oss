<?php
namespace App\Policies;
use App\Models\{Component,Team,User};
class ComponentPolicy
{
    public function view(User $user, Component $record): bool
    {
        $team = Team::find($record->team_id);
        return $team !== null && $user->belongsToTeam($team) && !$user->requiresOwnerMfa();
    }
}
