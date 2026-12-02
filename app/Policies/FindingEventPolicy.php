<?php
namespace App\Policies;
use App\Models\{FindingEvent,Team,User};
class FindingEventPolicy
{
    public function view(User $user, FindingEvent $record): bool
    {
        $team = Team::find($record->team_id);
        return $team !== null && $user->belongsToTeam($team) && !$user->requiresOwnerMfa();
    }
}
