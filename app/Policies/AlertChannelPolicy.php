<?php
namespace App\Policies;
use App\Enums\TeamPermission;
use App\Models\{AlertChannel,Team,User};
class AlertChannelPolicy
{
    public function view(User $user, AlertChannel $record): bool
    {
        $team=Team::find($record->team_id);
        return $team && $user->hasTeamPermission($team,TeamPermission::ManageAlerts);
    }
}
