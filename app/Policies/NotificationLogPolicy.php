<?php
namespace App\Policies;
use App\Enums\TeamPermission;
use App\Models\{NotificationLog,Team,User};
class NotificationLogPolicy
{
    public function view(User $user, NotificationLog $record): bool
    {
        $team=Team::find($record->team_id);
        return $team && $user->hasTeamPermission($team,TeamPermission::ManageAlerts);
    }
}
